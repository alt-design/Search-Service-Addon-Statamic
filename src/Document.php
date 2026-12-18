<?php

namespace AltDesign\SearchService;

use Illuminate\Support\Collection;
use Statamic\Contracts\Entries\Entry;
use Statamic\Contracts\Query\Builder;
use Statamic\Contracts\Taxonomies\Term;

class Document
{
    /**
     * The handle every document carries its site under.
     *
     * Reserved, and it wins over a blueprint field of the same name. One installation can
     * serve several sites, and which one an entry belongs to is a property of the entry
     * rather than a field on it, so there is nothing for the Fields screen to offer and no
     * other way for a search to tell two brands apart.
     */
    public const SITE = 'site';

    /**
     * Fieldtypes that store a reference to something rather than something to read.
     *
     * An entries field holds ids and a terms field holds slugs. Neither is a word anybody
     * searches for, and neither is an option a visitor can be offered: a question built
     * from an entries field asks "which category?" and lists UUIDs.
     *
     * A users field is left out. Statamic titles a user by their email address, so
     * resolving one would put addresses in the index and offer them to a visitor as the
     * answers to a question. An author worth indexing can go in a field of its own.
     */
    private const REFERENCES = ['entries', 'terms', 'taxonomy'];

    /**
     * The document sent to the search service for an entry. Field names carry the entry's
     * collection, so two collections sharing a field handle get their own weight.
     *
     * A field configured as an attribute goes in "attributes" as well, under its bare
     * handle: an attribute is what a visitor filters and sorts by, so "price" is the name
     * worth having in a URL, and the service treats the names as one flat set per site
     * rather than per collection.
     *
     * As well, not instead. Tags are the case that settles it: the words belong in the
     * index so a search for velvet finds a velvet article, and the same values belong in
     * the attributes so a visitor can narrow to them. Whether the text is searched is the
     * field's enabled flag, which is a separate question answered on the service.
     *
     * Attribute values keep the type they were stored with, because that is what the
     * service reads them as: a toggle has to stay true rather than becoming "1", and a
     * price has to stay a number or it sorts as a word.
     *
     * A reference field is the exception, because what it stores is an id or a slug rather
     * than a value anybody reads: those are resolved to the names they point at, in the
     * index and in the attributes both.
     *
     * The site goes on every document whether or not anybody asked for it, because the
     * service drops a value with no field configuration row behind it. So it costs a
     * single-site installation nothing and is there the moment a multisite one configures
     * it, rather than needing a reindex to appear.
     *
     * @param  list<string>  $attributeFields  configured as "collection.handle"
     * @return array{reference: string, fields: array<string, string>, attributes: array<string, mixed>}
     */
    public static function fromEntry(Entry $entry, array $attributeFields = []): array
    {
        $collection = $entry->collectionHandle();
        $blueprint = $entry->blueprint();

        $isReference = fn (string $handle): bool => in_array($blueprint?->field($handle)?->type(), self::REFERENCES, true);

        $values = collect($entry->values())
            ->reject(fn ($value) => $value === null)
            ->map(fn ($value, string $handle) => $isReference($handle) ? self::names($entry, $handle) : $value)
            ->reject(fn ($value) => $value === null || $value === []);

        $isAttribute = fn (string $handle): bool => in_array("{$collection}.{$handle}", $attributeFields, true);

        $fields = $values
            // Structured values (Bard, replicator) go as JSON for decode_field to unpack. The
            // service casts an undecoded value with (string), which turns a raw array into "Array".
            ->mapWithKeys(fn ($value, string $handle) => [
                "{$collection}.{$handle}" => match (true) {
                    $isReference($handle) => implode(', ', $value),
                    is_scalar($value) => (string) $value,
                    default => json_encode($value),
                },
            ])
            ->all();

        // An entry with nothing in it is not a document, and Index::push() reads empty
        // fields as the thing to skip. The site would otherwise fill them on its own and
        // every blank entry on the site would be sent as a document with no content.
        if ($fields === []) {
            return ['reference' => $entry->id(), 'fields' => [], 'attributes' => []];
        }

        $site = $entry->site()->handle();

        return [
            'reference' => $entry->id(),
            'fields' => [...$fields, "{$collection}.".self::SITE => $site],
            'attributes' => [
                ...$values
                    ->filter(fn ($value, string $handle): bool => $isAttribute($handle))
                    ->map(fn ($value) => self::attributeValue($value))
                    ->reject(fn ($value) => $value === null)
                    ->all(),
                self::SITE => $site,
            ],
        ];
    }

    /**
     * What a reference field points at, by the names a visitor would recognise.
     *
     * Augmentation resolves the reference, which costs a query per field, so it is only
     * reached for the few fieldtypes that need it rather than for every value on an entry.
     *
     * The names go in the index as well as in the attributes: a product in "Banqueting
     * Chairs" ought to be found by searching for banqueting, and an id never matched it.
     *
     * An entry in a structured collection brings the entries above it in the tree, so a
     * product filed under Bench Hire is in Seating Hire too, where the site's tree puts
     * one inside the other, whether or not anybody ticked both.
     *
     * @return list<string>|null
     */
    private static function names(Entry $entry, string $handle): ?array
    {
        $value = $entry->augmentedValue($handle)->value();

        if ($value instanceof Builder) {
            $value = $value->get();
        }

        $names = collect($value instanceof Collection ? $value : [$value])
            ->flatMap(fn ($item) => $item instanceof Entry ? [$item, ...self::ancestors($item)] : [$item])
            ->map(fn ($item) => match (true) {
                $item instanceof Entry => $item->get('title'),
                $item instanceof Term => $item->title(),
                is_string($item) => $item,
                default => null,
            })
            ->filter(fn ($name) => is_string($name) && $name !== '')
            ->unique()
            ->values()
            ->all();

        return $names === [] ? null : $names;
    }

    /**
     * The published entries above this one in its collection's tree, nearest first.
     * None for an entry in a collection with no tree.
     *
     * A draft is skipped for the reason augmentation leaves one out of the field itself,
     * since its title would otherwise be offered to visitors, but the walk carries on
     * past it: a bench is still in Seating Hire if the category between them is a draft.
     *
     * A tree with a root stops below it. The root is the home page of the collection,
     * above everything in it, so counting it would file every entry under it.
     *
     * @return list<Entry>
     */
    private static function ancestors(Entry $entry): array
    {
        $ancestors = [];
        $page = $entry->parent();

        while ($page !== null && ! $page->isRoot() && ($above = $page->entry()) !== null) {
            if ($above->status() === 'published') {
                $ancestors[] = $above;
            }

            $page = $page->parent();
        }

        return $ancestors;
    }

    /**
     * A value the service can read as something typed, or null when it cannot.
     *
     * A list is kept as one, since that is how a document carries two colours, but only
     * its scalar members: an array of arrays has no single value to filter by.
     */
    private static function attributeValue(mixed $value): string|int|float|bool|array|null
    {
        if (is_array($value)) {
            $scalars = array_values(array_filter($value, 'is_scalar'));

            return $scalars === [] ? null : $scalars;
        }

        return is_scalar($value) ? $value : null;
    }
}
