<?php

namespace AltDesign\SearchService;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Statamic\Facades\YAML;

/**
 * A site's configuration on the search service, as a file that can be committed and
 * replayed somewhere else.
 *
 * What a site holds on the service is set up by hand through the control panel, against
 * one site. Every environment is a separate site with its own key and its own index, so
 * without this, standing up dev or production means doing the whole thing again from
 * memory.
 */
class Setup
{
    /**
     * The parts that are the same on every environment.
     *
     * The site's name and base URL are deliberately absent: they differ per environment,
     * and an import that carried them would rename the target site. So is the key, which
     * never leaves the environment it belongs to, and the index, which is rebuilt rather
     * than copied.
     */
    private const PARTS = [
        'fields' => 'fields',
        'pipeline' => 'steps',
        'site' => null,
        'journeys' => 'journeys',
    ];

    public const PREFIX = 'search-service-';

    /**
     * Read the current setup from the service and write it to a new file.
     *
     * Dumps are kept rather than overwritten, so a setup can be rolled back to an earlier
     * one. The name carries the moment it was taken, which is what the import lists.
     *
     * @return string the path written
     */
    public static function dump(): string
    {
        $taken = CarbonImmutable::now();

        $setup = ['taken_at' => $taken->toIso8601String()];

        foreach (array_keys(self::PARTS) as $part) {
            $setup[$part] = self::read($part);
        }

        $path = self::directory().'/'.self::PREFIX.$taken->format('Y-m-d-His').'.yaml';

        File::ensureDirectoryExists(self::directory());
        File::put($path, YAML::dump($setup));

        return $path;
    }

    /**
     * Send a setup to whatever site this environment's key points at.
     *
     * @param  array<string, mixed>  $setup
     * @return list<string> the parts written
     */
    public static function apply(array $setup): array
    {
        $written = [];

        foreach (array_keys(self::PARTS) as $part) {
            if (! array_key_exists($part, $setup)) {
                continue;
            }

            try {
                self::send(fn (): Response => Http::searchService()->put($part, self::payload($part, $setup[$part])));
            } catch (RuntimeException $e) {
                throw new RuntimeException("Importing {$part} failed. {$e->getMessage()}", previous: $e);
            }

            $written[] = $part;
        }

        return $written;
    }

    /**
     * The dumps on disk, newest first, as path => the moment it was taken.
     *
     * @return array<string, string>
     */
    public static function files(): array
    {
        if (! File::isDirectory(self::directory())) {
            return [];
        }

        $files = collect(File::files(self::directory()))
            ->filter(fn ($file): bool => $file->getExtension() === 'yaml' && str_starts_with($file->getFilename(), self::PREFIX))
            ->sortByDesc(fn ($file): string => $file->getFilename());

        return $files
            ->mapWithKeys(fn ($file): array => [$file->getPathname() => self::takenAt($file->getPathname())])
            ->all();
    }

    public static function latest(): ?string
    {
        return array_key_first(self::files());
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RuntimeException
     */
    public static function load(string $path): array
    {
        if (! File::exists($path)) {
            throw new RuntimeException("No setup file at {$path}.");
        }

        $setup = YAML::parse(File::get($path));

        if (! is_array($setup)) {
            throw new RuntimeException("The setup file at {$path} could not be read.");
        }

        return $setup;
    }

    /**
     * What a setup covers, for saying what is about to be overwritten.
     *
     * @param  array<string, mixed>  $setup
     * @return array<string, int>
     */
    public static function summarise(array $setup): array
    {
        return [
            'fields' => count($setup['fields'] ?? []),
            'journeys' => count($setup['journeys'] ?? []),
            'pipeline steps' => count($setup['pipeline'] ?? []),
        ];
    }

    public static function directory(): string
    {
        return base_path((string) config('search-service.setup_path', 'resources/search-service'));
    }

    /**
     * The service answers each part under its own key, and takes it back the same way.
     *
     * @return array<string, mixed>
     */
    private static function read(string $part): mixed
    {
        $response = self::send(fn (): Response => Http::searchService()->get($part));

        $key = self::PARTS[$part];

        return $key === null
            ? array_intersect_key($response->json() ?? [], array_flip(['context', 'agentic_search']))
            : $response->json($key) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(string $part, mixed $value): array
    {
        // Only the context travels. Agentic search is what starts inference spend, so the
        // service keeps it to an administrator rather than letting a site key flip it;
        // the dump records what the source had so the difference is at least visible.
        return self::PARTS[$part] === null
            ? ['context' => ((array) $value)['context'] ?? null]
            : [self::PARTS[$part] => $value];
    }

    private static function takenAt(string $path): string
    {
        $stamp = str_replace([self::PREFIX, '.yaml'], '', basename($path));

        $taken = CarbonImmutable::canBeCreatedFromFormat($stamp, 'Y-m-d-His')
            ? CarbonImmutable::createFromFormat('Y-m-d-His', $stamp)
            : null;

        return $taken?->format('j M Y, H:i') ?? $stamp;
    }

    /**
     * What the service objected to, where it said. A status on its own leaves somebody
     * guessing which part of a setup it would not take.
     */
    private static function why(Response $response): string
    {
        $messages = collect((array) $response->json('errors'))
            ->flatten()
            ->filter(fn ($message): bool => is_string($message))
            ->take(3);

        return $messages->isEmpty() ? (string) $response->json('message') : $messages->implode(' ');
    }

    /**
     * @throws RuntimeException
     */
    private static function send(callable $request): Response
    {
        $response = rescue($request, report: false);

        if (! $response?->successful()) {
            throw new RuntimeException($response
                ? trim("The search service returned HTTP {$response->status()}. ".self::why($response))
                : 'Could not reach the search service.');
        }

        return $response;
    }
}
