<?php

use AltDesign\SearchService\Document;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

uses(PreventsSavingStacheItemsToDisk::class);

beforeEach(function () {
    Collection::make('products')->title('Products')->save();
});

function product(array $data = ['title' => 'Oak dining table', 'price' => 499.99])
{
    return tap(Entry::make()->collection('products')->id('1')->slug('oak-table')->published(true)->data($data))->save();
}

it('carries the entry site, so one installation serving two brands can tell them apart', function () {
    $document = Document::fromEntry(product());

    $handle = Site::default()->handle();

    // The handle rather than the URL, because it is what a visitor's filter carries in a
    // query string and what the service stores as an attribute value.
    expect($document['attributes'][Document::SITE] ?? null)->toBe($handle)
        ->and($document['fields']['products.'.Document::SITE] ?? null)->toBe($handle);
});

it('carries the site without being configured as an attribute field', function () {
    // Every other attribute needs its field marking on the Fields screen. This one cannot
    // be marked there, because it is a property of the entry and no blueprint offers it,
    // so it goes on unasked or it never arrives.
    $document = Document::fromEntry(product(), attributeFields: []);

    expect($document['attributes'])->toHaveKey(Document::SITE);
});

it('does not let the site alone make a document out of an empty entry', function () {
    $empty = tap(Entry::make()->collection('products')->id('2')->slug('nothing')->published(true))->save();

    // Index::push() skips a document with no fields, which is how a blank entry stays out
    // of the index. A site handle on every document would fill that on its own.
    expect(Document::fromEntry($empty)['fields'])->toBe([])
        ->and(Document::fromEntry($empty)['attributes'])->toBe([]);
});

it('still carries the fields and attributes it was asked for', function () {
    $document = Document::fromEntry(product(), attributeFields: ['products.price']);

    expect($document['reference'])->toBe('1')
        ->and($document['fields']['products.title'])->toBe('Oak dining table')
        ->and($document['attributes']['price'])->toBe(499.99);
});