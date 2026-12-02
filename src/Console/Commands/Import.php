<?php

namespace AltDesign\SearchService\Console\Commands;

use AltDesign\SearchService\Connection;
use AltDesign\SearchService\Setup;
use Illuminate\Console\Command;
use RuntimeException;
use Statamic\Console\RunsInPlease;

class Import extends Command
{
    use RunsInPlease;

    protected $signature = 'statamic:search-service:import
        {file? : The dump to import. Defaults to the most recent}
        {--sync : Reindex every published entry once the setup is in}
        {--force : Do not ask before overwriting}';

    protected $description = 'Send a dumped search service setup to whatever site this environment\'s key points at';

    public function handle(): int
    {
        if (! Connection::url() || ! Connection::key()) {
            $this->components->error('Set the service URL and API key in the addon settings or .env');

            return self::FAILURE;
        }

        $path = $this->path();

        if ($path === null) {
            $this->components->error('No setup files found in '.Setup::directory());

            return self::FAILURE;
        }

        try {
            $setup = Setup::load($path);
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $this->confirmed($path, $setup)) {
            $this->components->warn('Nothing was changed.');

            return self::SUCCESS;
        }

        try {
            $written = Setup::apply($setup);
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Imported '.implode(', ', $written).'.');

        return $this->option('sync') ? $this->call(Sync::class) : self::SUCCESS;
    }

    private function path(): ?string
    {
        $named = $this->argument('file');

        if ($named === null) {
            return Setup::latest();
        }

        return is_string($named) && str_contains($named, '/')
            ? $named
            : Setup::directory().'/'.$named;
    }

    /**
     * Importing replaces what the target site holds, so an import pointed at the wrong
     * environment overwrites a working setup. The service URL is shown because that,
     * rather than the file, is the thing somebody gets wrong.
     *
     * @param  array<string, mixed>  $setup
     */
    private function confirmed(string $path, array $setup): bool
    {
        $this->components->twoColumnDetail('From', basename($path));
        $this->components->twoColumnDetail('To', (string) Connection::url());

        foreach (Setup::summarise($setup) as $part => $count) {
            $this->components->twoColumnDetail($part, (string) $count);
        }

        return $this->option('force')
            || ! $this->input->isInteractive()
            || $this->components->confirm('Replace the setup on that service?', false);
    }
}
