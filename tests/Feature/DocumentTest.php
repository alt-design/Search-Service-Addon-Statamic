<?php

use AltDesign\SearchService\Document;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\Taxonomy;
use Statamic\Facades\Term;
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
it('indexes an entries field by the names it points at rather than by id', function () {
    Collection::make('categories')->title('Categories')->save();

    tap(Entry::make()->collection('categories')->id('cat-1')->slug('banqueting-chairs')->published(true)
        ->data(['title' => 'Banqueting Chairs']))->save();

    Blueprint::make('products')->setNamespace('collections.products')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'categories', 'field' => ['type' => 'entries']],
    ]])->save();

    $product = product(['title' => 'Folding chair', 'categories' => ['cat-1']]);

    $document = Document::fromEntry($product, attributeFields: ['products.categories']);

    // An id is not a word anybody searches for and not an option anybody can be offered.
    expect($document['fields']['products.categories'])->toBe('Banqueting Chairs')
        ->and($document['attributes']['categories'])->toBe(['Banqueting Chairs']);
});

it('puts an entry in every category above the ones it was filed under', function () {
    $categories = tap(Collection::make('categories')->title('Categories')->structureContents(['max_depth' => 3]))->save();

    foreach (['seating' => 'Seating Hire', 'bench' => 'Bench Hire', 'picnic' => 'Picnic Bench Hire'] as $id => $title) {
        tap(Entry::make()->collection('categories')->id($id)->slug($id)->published(true)->data(['title' => $title]))->save();
    }

    $categories->structure()->in(Site::default()->handle())->tree([
        ['entry' => 'seating', 'children' => [['entry' => 'bench', 'children' => [['entry' => 'picnic']]]]],
    ])->save();

    Blueprint::make('products')->setNamespace('collections.products')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'categories', 'field' => ['type' => 'entries']],
    ]])->save();

    $product = product(['title' => 'Picnic bench', 'categories' => ['picnic', 'bench']]);

    $document = Document::fromEntry($product, attributeFields: ['products.categories']);

    expect($document['attributes']['categories'])->toBe(['Picnic Bench Hire', 'Bench Hire', 'Seating Hire']);
});

it('does not count the root of a tree that has one as a category above every other', function () {
    $categories = tap(Collection::make('categories')->title('Categories')->structureContents(['root' => true, 'max_depth' => 3]))->save();

    foreach (['home' => 'Home', 'seating' => 'Seating Hire', 'bench' => 'Bench Hire'] as $id => $title) {
        tap(Entry::make()->collection('categories')->id($id)->slug($id)->published(true)->data(['title' => $title]))->save();
    }

    $categories->structure()->in(Site::default()->handle())->tree([
        ['entry' => 'home'],
        ['entry' => 'seating', 'children' => [['entry' => 'bench']]],
    ])->save();

    Blueprint::make('products')->setNamespace('collections.products')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'categories', 'field' => ['type' => 'entries']],
    ]])->save();

    $product = product(['title' => 'Picnic bench', 'categories' => ['bench']]);

    $document = Document::fromEntry($product, attributeFields: ['products.categories']);

    expect($document['attributes']['categories'])->toBe(['Bench Hire', 'Seating Hire']);
});

it('leaves out a category above it that is not published, but not the ones above that', function () {
    $categories = tap(Collection::make('categories')->title('Categories')->structureContents(['max_depth' => 3]))->save();

    foreach (['seating' => true, 'draft' => false, 'bench' => true] as $id => $published) {
        tap(Entry::make()->collection('categories')->id($id)->slug($id)->published($published)->data(['title' => ucfirst($id)]))->save();
    }

    $categories->structure()->in(Site::default()->handle())->tree([
        ['entry' => 'seating', 'children' => [['entry' => 'draft', 'children' => [['entry' => 'bench']]]]],
    ])->save();

    Blueprint::make('products')->setNamespace('collections.products')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'categories', 'field' => ['type' => 'entries']],
    ]])->save();

    $document = Document::fromEntry(product(['title' => 'Bench', 'categories' => ['bench']]), attributeFields: ['products.categories']);

    expect($document['attributes']['categories'])->toBe(['Bench', 'Seating']);
});

it('indexes a terms field by title rather than by slug', function () {
    Taxonomy::make('manufacturers')->title('Manufacturers')->save();

    tap(Term::make('alba')->taxonomy('manufacturers')->data(['title' => 'Alba Contract Furniture']))->save();

    Blueprint::make('products')->setNamespace('collections.products')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'manufacturers', 'field' => ['type' => 'terms', 'taxonomies' => ['manufacturers']]],
    ]])->save();

    $product = product(['title' => 'Oak table', 'manufacturers' => 'alba']);

    $document = Document::fromEntry($product, attributeFields: ['products.manufacturers']);

    expect($document['attributes']['manufacturers'])->toBe(['Alba Contract Furniture']);
});

it('leaves a value that is already readable exactly as it was stored', function () {
    Blueprint::make('products')->setNamespace('collections.products')->setContents(['fields' => [
        ['handle' => 'title', 'field' => ['type' => 'text']],
        ['handle' => 'condition', 'field' => ['type' => 'select', 'options' => ['ex_hire' => 'Ex-hire']]],
        ['handle' => 'price', 'field' => ['type' => 'float']],
    ]])->save();

    $product = product(['title' => 'Oak table', 'condition' => 'ex_hire', 'price' => 499.99]);

    $document = Document::fromEntry($product, attributeFields: ['products.condition', 'products.price']);

    // A select already stores something readable, and changing it would change every
    // filter URL a site has already published.
    expect($document['attributes']['condition'])->toBe('ex_hire')
        ->and($document['attributes']['price'])->toBe(499.99);
});
