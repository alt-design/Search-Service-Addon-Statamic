<?php

namespace AltDesign\SearchService\Http\Controllers;

use AltDesign\SearchService\Connection;
use AltDesign\SearchService\Console\Commands\Sync;
use AltDesign\SearchService\Setup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Http\Request;
use RuntimeException;
use Statamic\Http\Controllers\CP\CpController;

class SetupController extends CpController
{
    public function index()
    {
        $this->authorize('view search-service');

        return view('search-service::setup', [
            'url' => Connection::url(),
            'connected' => (bool) (Connection::url() && Connection::key()),
            'files' => collect(Setup::files())
                ->map(fn (string $taken, string $path): array => [
                    'name' => basename($path),
                    'taken' => $taken,
                    'summary' => $this->summary($path),
                ])
                ->values()
                ->all(),
            'directory' => Setup::directory(),
            'canQueue' => $this->canQueue(),
        ]);
    }

    public function export(): RedirectResponse
    {
        $this->authorize('manage search-service setup');

        try {
            $path = Setup::dump();
        } catch (RuntimeException $e) {
            return $this->back()->withErrors($e->getMessage());
        }

        return $this->back()->with('success', 'Setup written to '.basename($path));
    }

    public function import(Request $request): RedirectResponse
    {
        $this->authorize('manage search-service setup');

        $validated = $request->validate([
            'file' => ['required', 'string', 'regex:/^'.preg_quote(Setup::PREFIX, '/').'[0-9-]+\.yaml$/'],
            'reindex' => ['sometimes', 'boolean'],
        ]);

        $path = Setup::directory().'/'.$validated['file'];

        try {
            $written = Setup::apply(Setup::load($path));
        } catch (RuntimeException $e) {
            return $this->back()->withErrors($e->getMessage());
        }

        $message = 'Imported '.implode(', ', $written).' from '.$validated['file'];

        if ($request->boolean('reindex') && $this->canQueue()) {
            // Queued rather than run here: a full sync of a real site outlasts an HTTP
            // request, so it needs a worker.
            Artisan::queue(Sync::class);

            $message .= '. Reindexing has been queued.';
        }

        return $this->back()->with('success', $message);
    }

    /**
     * Whether a reindex can be handed off rather than run in this request.
     *
     * On the sync driver there is no worker, so queueing runs the whole sync inside the
     * HTTP request and the control panel hangs until it times out. Better to say so and
     * let somebody run the command.
     */
    private function canQueue(): bool
    {
        return config('queue.default') !== 'sync';
    }

    /**
     * @return array<string, int>
     */
    private function summary(string $path): array
    {
        try {
            return Setup::summarise(Setup::load($path));
        } catch (RuntimeException) {
            return [];
        }
    }

    private function back(): RedirectResponse
    {
        return redirect(cp_route('search-service.setup'));
    }
}
