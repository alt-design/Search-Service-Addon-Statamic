<?php

namespace AltDesign\SearchService\Console\Commands;

use AltDesign\SearchService\Connection;
use AltDesign\SearchService\Setup;
use Illuminate\Console\Command;
use RuntimeException;
use Statamic\Console\RunsInPlease;

class Export extends Command
{
    use RunsInPlease;

    protected $signature = 'statamic:search-service:export';

    protected $description = 'Write this site\'s search service setup to a file that another environment can import';

    public function handle(): int
    {
        if (! Connection::url() || ! Connection::key()) {
            $this->components->error('Set the service URL and API key in the addon settings or .env');

            return self::FAILURE;
        }

        try {
            $path = Setup::dump();
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach (Setup::summarise(Setup::load($path)) as $part => $count) {
            $this->components->twoColumnDetail($part, (string) $count);
        }

        $this->components->info('Written to '.$this->relative($path));

        return self::SUCCESS;
    }

    private function relative(string $path): string
    {
        return str_starts_with($path, base_path()) ? ltrim(substr($path, strlen(base_path())), '/') : $path;
    }
}
