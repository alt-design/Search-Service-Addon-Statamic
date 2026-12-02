<?php

use AltDesign\SearchService\Setup;
use Illuminate\Support\Facades\File;
use Illuminate\Foundation\Console\QueuedCommand;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Statamic\Facades\User;
use Statamic\Testing\Concerns\FakesRoles;

uses(FakesRoles::class);

beforeEach(function () {
    config([
        'search-service.url' => 'https://search.test',
        'search-service.key' => '1|secret',
        'search-service.setup_path' => 'storage/framework/testing/search-setup-page',
    ]);

    File::deleteDirectory(Setup::directory());
});

afterEach(fn () => File::deleteDirectory(Setup::directory()));

function fakeSetupPageService(): void
{
    Http::fake(fn ($request) => match (true) {
        str_contains($request->url(), '/api/fields') => Http::response(['fields' => [['field' => 'products.title', 'weight' => 10]]]),
        str_contains($request->url(), '/api/pipeline') => Http::response(['steps' => []]),
        str_contains($request->url(), '/api/journeys') => Http::response(['journeys' => [['key' => 'hire', 'nodes' => []]]]),
        str_contains($request->url(), '/api/site') => Http::response(['context' => 'Furniture.', 'agentic_search' => true]),
        default => Http::response([], 200),
    });
}

function asSuper()
{
    return test()->actingAs(User::make()->id('admin')->email('admin@alt.test')->makeSuper());
}

it('lists the exported setups with when each was taken', function () {
    fakeSetupPageService();
    Setup::dump();

    asSuper()->get(cp_route('search-service.setup'))
        ->assertOk()
        ->assertSee('Exported setups')
        ->assertSee(basename((string) Setup::latest()));
});

it('says nothing has been exported yet rather than showing an empty table', function () {
    fakeSetupPageService();

    asSuper()->get(cp_route('search-service.setup'))
        ->assertOk()
        ->assertSee('Nothing exported yet');
});

it('asks for the URL and key before offering to export', function () {
    config(['search-service.url' => null, 'search-service.key' => null]);

    asSuper()->get(cp_route('search-service.setup'))
        ->assertOk()
        ->assertSee('Set the service URL and API key')
        ->assertDontSee('Export current setup');
});

it('writes a new file when the export button is used', function () {
    fakeSetupPageService();

    asSuper()->post(cp_route('search-service.setup.export'))
        ->assertRedirect(cp_route('search-service.setup'))
        ->assertSessionHas('success');

    expect(Setup::files())->toHaveCount(1);
});

it('sends the chosen file to the service when imported', function () {
    fakeSetupPageService();
    $path = Setup::dump();

    asSuper()->post(cp_route('search-service.setup.import'), ['file' => basename($path)])
        ->assertRedirect(cp_route('search-service.setup'))
        ->assertSessionHas('success');

    Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/api/journeys'));
});

it('refuses a file name that is not one of ours', function () {
    fakeSetupPageService();

    asSuper()->post(cp_route('search-service.setup.import'), ['file' => '../../../.env'])
        ->assertSessionHasErrors('file');

    Http::assertNotSent(fn ($request): bool => $request->method() === 'PUT');
});

it('hides the page from users without permission', function () {
    Http::fake();
    $this->setTestRoles(['editor' => ['access cp']]);

    $this->actingAs(User::make()->id('editor')->email('editor@alt.test')->assignRole('editor'))
        ->get(cp_route('search-service.setup'))
        ->assertRedirect()
        ->assertSessionHas('error', 'This action is unauthorized.');

    Http::assertNothingSent();
});

it('lets somebody view the page without letting them overwrite a service', function () {
    fakeSetupPageService();
    $path = Setup::dump();
    $this->setTestRoles(['viewer' => ['access cp', 'view search-service']]);

    $this->actingAs(User::make()->id('viewer')->email('viewer@alt.test')->assignRole('viewer'))
        ->post(cp_route('search-service.setup.import'), ['file' => basename($path)])
        ->assertRedirect()
        ->assertSessionHas('error', 'This action is unauthorized.');

    Http::assertNotSent(fn ($request): bool => $request->method() === 'PUT');
});

it('queues a reindex only when asked for one', function () {
    fakeSetupPageService();
    Queue::fake();
    config(['queue.default' => 'database']);
    $path = Setup::dump();

    asSuper()->post(cp_route('search-service.setup.import'), ['file' => basename($path)])
        ->assertSessionHas('success');

    Queue::assertNothingPushed();

    asSuper()->post(cp_route('search-service.setup.import'), ['file' => basename($path), 'reindex' => '1'])
        ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Reindexing has been queued'));

    Queue::assertPushed(QueuedCommand::class);
});

it('uses real submit buttons, since a CP button component may not forward the type', function () {
    fakeSetupPageService();
    Setup::dump();

    $page = asSuper()->get(cp_route('search-service.setup'))->assertOk();

    expect($page->content())->toContain('<button type="submit"')
        ->and(substr_count($page->content(), '<button type="submit"'))->toBeGreaterThanOrEqual(2);
});

it('does not offer a control panel reindex where there is no worker to run it', function () {
    fakeSetupPageService();
    Queue::fake();
    config(['queue.default' => 'sync']);
    $path = Setup::dump();

    asSuper()->get(cp_route('search-service.setup'))
        ->assertOk()
        ->assertDontSee('Reindex after')
        ->assertSee('search-service:sync');

    // Asked for anyway, it is still not run inside the request.
    asSuper()->post(cp_route('search-service.setup.import'), ['file' => basename($path), 'reindex' => '1'])
        ->assertSessionHas('success', fn (string $message): bool => ! str_contains($message, 'queued'));

    Queue::assertNothingPushed();
});
