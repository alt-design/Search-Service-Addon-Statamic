<?php

use AltDesign\SearchService\Setup;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Statamic\Facades\YAML;

beforeEach(function () {
    config([
        'search-service.url' => 'https://search.test',
        'search-service.key' => '1|secret',
        'search-service.setup_path' => 'storage/framework/testing/search-setup',
    ]);

    File::deleteDirectory(Setup::directory());
});

afterEach(fn () => File::deleteDirectory(Setup::directory()));

/**
 * @param  list<array<string, mixed>>  $journeys
 */
function fakeSetupService(array $journeys = []): void
{
    $journeys = $journeys ?: [[
        'key' => 'hire-enquiry',
        'name' => 'Hire enquiry',
        'opening' => 'What are you hiring for?',
        'off_path_url' => '/contact',
        'off_path_message' => 'The team can help.',
        'enabled' => true,
        'nodes' => [
            ['key' => 'start', 'parent' => null, 'label' => 'Start', 'kind' => 'path', 'position' => 0, 'topics' => [], 'config' => [], 'x' => 0, 'y' => 0],
        ],
    ]];

    Http::fake(fn ($request) => match (true) {
        str_contains($request->url(), '/api/fields') => Http::response(['fields' => [
            ['field' => 'products.title', 'weight' => 10, 'enabled' => true, 'attribute' => false, 'identifies' => true],
        ]]),
        str_contains($request->url(), '/api/pipeline') => Http::response(['steps' => [['type' => 'lowercase']]]),
        str_contains($request->url(), '/api/journeys') => Http::response(['journeys' => $journeys]),
        str_contains($request->url(), '/api/site') => Http::response([
            'name' => 'BE Furniture', 'base_url' => 'https://example.test',
            'context' => 'Furniture for hire and sale.', 'agentic_search' => true,
        ]),
        default => Http::response([], 200),
    });
}

test('an export writes the four parts that travel between environments', function () {
    fakeSetupService();

    $this->artisan('statamic:search-service:export')->assertSuccessful();

    $setup = YAML::parse(File::get(Setup::latest()));

    expect($setup)->toHaveKeys(['taken_at', 'fields', 'pipeline', 'site', 'journeys'])
        ->and($setup['fields'][0]['field'])->toBe('products.title')
        ->and($setup['pipeline'])->toBe([['type' => 'lowercase']])
        ->and($setup['journeys'][0]['key'])->toBe('hire-enquiry');
});

test('an export never writes the key, the site name or the base url', function () {
    fakeSetupService();

    $this->artisan('statamic:search-service:export')->assertSuccessful();

    $written = File::get(Setup::latest());

    expect($written)->not->toContain('secret')
        ->and($written)->not->toContain('BE Furniture')
        ->and($written)->not->toContain('https://example.test');

    expect(YAML::parse($written)['site'])->toBe(['context' => 'Furniture for hire and sale.', 'agentic_search' => true]);
});

test('each export is kept rather than overwriting the one before', function () {
    fakeSetupService();

    $first = Setup::dump();
    $this->travel(1)->seconds();
    $second = Setup::dump();

    expect($first)->not->toBe($second)
        ->and(Setup::files())->toHaveCount(2)
        ->and(Setup::latest())->toBe($second);
});

test('an import sends every part to the service', function () {
    fakeSetupService();
    Setup::dump();

    $this->artisan('statamic:search-service:import --force')->assertSuccessful();

    foreach (['fields', 'pipeline', 'site', 'journeys'] as $part) {
        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_ends_with($request->url(), "/api/{$part}"));
    }
});

/**
 * Http::fake() merges callbacks rather than replacing them, so a test that needs the
 * service to answer differently the second time has to change the answer, not re-fake.
 *
 * @param  list<array<string, mixed>>  $journeys
 */
function fakeSetupServiceReturning(array &$journeys): void
{
    // A full closure, not an arrow function: an arrow function captures by value, so the
    // answer would be fixed at the moment the fake was registered.
    Http::fake(function ($request) use (&$journeys) {
        return match (true) {
            str_contains($request->url(), '/api/fields') => Http::response(['fields' => []]),
            str_contains($request->url(), '/api/pipeline') => Http::response(['steps' => []]),
            str_contains($request->url(), '/api/journeys') => Http::response(['journeys' => $journeys]),
            str_contains($request->url(), '/api/site') => Http::response(['context' => null, 'agentic_search' => false]),
            default => Http::response([], 200),
        };
    });
}

function namedJourney(string $key): array
{
    return [
        'key' => $key, 'name' => ucfirst($key), 'opening' => 'Hello', 'off_path_url' => null,
        'off_path_message' => null, 'enabled' => true, 'nodes' => [],
    ];
}

test('an import with no file named takes the most recent', function () {
    $journeys = [namedJourney('older')];
    fakeSetupServiceReturning($journeys);
    Setup::dump();

    $this->travel(1)->seconds();
    $journeys = [namedJourney('newer')];
    Setup::dump();

    $this->artisan('statamic:search-service:import --force')->assertSuccessful();

    Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/api/journeys')
        && $request->data()['journeys'][0]['key'] === 'newer');
});

test('an import can be pointed at an earlier file by name', function () {
    $journeys = [namedJourney('older')];
    fakeSetupServiceReturning($journeys);
    $older = Setup::dump();

    $this->travel(1)->seconds();
    $journeys = [namedJourney('newer')];
    Setup::dump();

    $this->artisan('statamic:search-service:import', ['file' => basename($older), '--force' => true])
        ->assertSuccessful();

    Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/api/journeys')
        && $request->data()['journeys'][0]['key'] === 'older');
});

test('an import reindexes only when asked', function () {
    fakeSetupService();
    Setup::dump();

    $this->artisan('statamic:search-service:import --force')->assertSuccessful();

    Http::assertNotSent(fn ($request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/api/index'));
});

test('an import says what it is about to replace and where', function () {
    fakeSetupService();
    Setup::dump();

    $this->artisan('statamic:search-service:import --force')
        ->expectsOutputToContain('https://search.test')
        ->assertSuccessful();
});

test('an export without a url or key says so rather than failing obscurely', function () {
    config(['search-service.url' => null, 'search-service.key' => null]);

    $this->artisan('statamic:search-service:export')
        ->expectsOutputToContain('Set the service URL and API key')
        ->assertFailed();
});

test('an import with no files to import says so', function () {
    fakeSetupService();

    $this->artisan('statamic:search-service:import --force')
        ->expectsOutputToContain('No setup files found')
        ->assertFailed();
});

test('an export says plainly when the service cannot be reached', function () {
    Http::fake(fn () => Http::response('', 500));

    $this->artisan('statamic:search-service:export')
        ->expectsOutputToContain('500')
        ->assertFailed();

    expect(Setup::files())->toBe([]);
});

test('each part is sent under the key the service takes it by', function () {
    fakeSetupService();
    Setup::dump();

    $this->artisan('statamic:search-service:import --force')->assertSuccessful();

    $sent = fn (string $part): array => Http::recorded()
        ->first(fn ($pair): bool => $pair[0]->method() === 'PUT' && str_ends_with($pair[0]->url(), "/api/{$part}"))[0]
        ->data();

    expect($sent('fields'))->toHaveKey('fields')
        // The pipeline is read and written as "steps". Sent as "pipeline" the service
        // refuses the whole import with "The steps field must be present".
        ->and($sent('pipeline'))->toHaveKey('steps')
        ->and($sent('journeys'))->toHaveKey('journeys')
        ->and($sent('site'))->toHaveKey('context');
});

test('an import never tries to set agentic search, which is the service administrator to set', function () {
    fakeSetupService();
    $path = Setup::dump();

    expect(Setup::load($path)['site'])->toHaveKey('agentic_search');

    $this->artisan('statamic:search-service:import --force')->assertSuccessful();

    Http::assertSent(fn ($request): bool => $request->method() !== 'PUT'
        || ! str_ends_with($request->url(), '/api/site')
        || ! array_key_exists('agentic_search', $request->data()));
});

test('a part the service refuses is named, not just its status', function () {
    // One registration, because Http::fake() merges: a second fake added after the dump
    // would never be reached and the import would quietly succeed.
    Http::fake(fn ($request) => match (true) {
        $request->method() === 'PUT' && str_ends_with($request->url(), '/api/pipeline')
            => Http::response(['message' => 'The steps field must be present.'], 422),
        str_contains($request->url(), '/api/fields') => Http::response(['fields' => []]),
        str_contains($request->url(), '/api/pipeline') => Http::response(['steps' => []]),
        str_contains($request->url(), '/api/journeys') => Http::response(['journeys' => []]),
        str_contains($request->url(), '/api/site') => Http::response(['context' => null, 'agentic_search' => false]),
        default => Http::response([], 200),
    });

    $setup = Setup::load(Setup::dump());

    // Asserted on the exception rather than the console, which wraps a long error across
    // lines and would make the match depend on terminal width.
    expect(fn () => Setup::apply($setup))
        ->toThrow(RuntimeException::class, 'Importing pipeline failed. The search service returned HTTP 422. The steps field must be present.');

    $this->artisan('statamic:search-service:import --force')
        ->expectsOutputToContain('Importing pipeline failed')
        ->assertFailed();
});

test('an import with --sync reindexes once the setup is in', function () {
    Http::fake(fn ($request) => match (true) {
        str_contains($request->url(), '/api/fields') => Http::response(['fields' => [['field' => 'articles.title', 'weight' => 10]]]),
        str_contains($request->url(), '/api/pipeline') => Http::response(['steps' => []]),
        str_contains($request->url(), '/api/journeys') => Http::response(['journeys' => []]),
        str_contains($request->url(), '/api/site') => Http::response(['context' => null, 'agentic_search' => false]),
        str_contains($request->url(), '/api/index') => Http::response(['references' => [], 'next' => null]),
        default => Http::response([], 200),
    });

    Setup::dump();

    $this->artisan('statamic:search-service:import --force --sync')->assertSuccessful();

    // The sync reads the index to work out what to prune, which nothing else here does.
    Http::assertSent(fn ($request): bool => $request->method() === 'GET'
        && str_contains($request->url(), '/api/index'));
});

test('the whole value flag goes out in an export and comes back in an import', function () {
    Http::fake(fn ($request) => match (true) {
        $request->method() === 'GET' && str_contains($request->url(), '/api/fields') => Http::response(['fields' => [
            ['field' => 'products.sku', 'weight' => 1, 'enabled' => true, 'attribute' => false, 'identifies' => true, 'whole_value' => true],
        ]]),
        $request->method() === 'GET' && str_contains($request->url(), '/api/pipeline') => Http::response(['steps' => []]),
        $request->method() === 'GET' && str_contains($request->url(), '/api/journeys') => Http::response(['journeys' => []]),
        default => Http::response([], 200),
    });

    Setup::apply(Setup::load(Setup::dump()));

    $sent = Http::recorded()->map(fn (array $pair) => $pair[0])
        ->first(fn ($request) => $request->method() === 'PUT' && str_contains($request->url(), '/api/fields'));

    expect($sent->data()['fields'][0]['whole_value'])->toBeTrue();
});
