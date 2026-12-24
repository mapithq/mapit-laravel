<?php

namespace Mapit\Doctor;

use Mapit\Routes\RouteSiteReport;

/**
 * What the doctor adds for a route name with no route when the routes are cached, or when the app registers
 * routes at places a reader of the code cannot list (ADR 0042, "Names that may be generated"). It never says
 * that the name exists or that a place makes it.
 */
final class GeneratedNames
{
    /** Sites whose routes come from data, which may differ between environments. */
    private const DATA = ['database', 'config', 'data_file'];

    public const CACHED = 'Routes are cached (php artisan route:cache), so the cache may be older than the code.';

    public const CACHED_FIX = 'Run php artisan route:clear and scan again.';

    /**
     * The sentences that follow "route('x') has no route", and the fix.
     *
     * @param  list<array<string, mixed>>  $sites  `metadata.route_sites`, with at least one that has a kind
     * @param  bool  $booted  the routes came from the booted router, which already holds the generated ones
     * @return array{message: string, fix: string}
     */
    public static function describe(array $sites, bool $booted, string $name): array
    {
        $classified = array_values(array_filter($sites, static fn (array $site): bool => isset($site['kind'])));
        $named = RouteSiteReport::generating($sites) ?? $classified[0];
        $at = self::at($named);
        $others = count($classified) - 1;
        $more = $others > 0 ? " and has {$others} other ".($others === 1 ? 'place' : 'places').' that '.($others === 1 ? 'generates' : 'generate').' routes' : '';
        $source = self::source($named);
        $isData = in_array($named['kind'], self::DATA, true);

        if ($source === null) {
            $message = "Routes are generated at {$at}".($others > 0 ? " and at {$others} other ".($others === 1 ? 'place' : 'places') : '')
                .($booted ? '.' : ', which Mapit cannot check from the code.');
        } else {
            $message = "This app registers routes {$source} ({$at}){$more}; ".match (true) {
                ! $booted => 'the name may be one of them, and Mapit cannot check it from the code.',
                $named['kind'] === 'database' => 'the name may come from a row that is missing in this environment.',
                $isData => 'the name may come from an entry that is missing in this environment.',
                default => 'the name may be registered there.',
            };
        }

        if (! $booted) {
            $fix = $source === null
                ? 'Check the name against php artisan route:list, or fix it.'
                : 'Check that the source has this entry in your environment, or fix the name. A scan with the app booted checks it.';

            return ['message' => $message, 'fix' => $fix];
        }

        if ($isData) {
            $what = match (true) {
                isset($named['table']) => " (the `{$named['table']}` table)",
                isset($named['key']) => " (config key {$named['key']})",
                isset($named['path']) => " ({$named['path']})",
                default => '',
            };

            return ['message' => $message, 'fix' => "Check that the data exists in this environment{$what}, or fix the name."];
        }

        // The place named reads no data, but another one does.
        foreach ($classified as $other) {
            if (in_array($other['kind'], self::DATA, true)) {
                $message .= ' Some routes come from data ('.self::at($other).'): check that it exists in this environment.';
                break;
            }
        }

        return ['message' => $message, 'fix' => "Fix the name, or check what {$at} registers."];
    }

    /** @param  array<string, mixed>  $site */
    private static function at(array $site): string
    {
        return "{$site['file']}:{$site['line']}";
    }

    /**
     * "from …" or "with …" for the site's kind; null for a kind nothing can be said about.
     *
     * @param  array<string, mixed>  $site
     */
    private static function source(array $site): ?string
    {
        return match ($site['kind']) {
            'database' => isset($site['table']) ? "from the `{$site['table']}` table" : 'from the database',
            'config' => isset($site['key']) ? "from config key {$site['key']}" : 'from configuration',
            'data_file' => isset($site['path']) ? "from the data file {$site['path']}" : 'from a data file',
            'array' => 'from an array in the code',
            'files' => isset($site['pattern']) ? "from route files matched by {$site['pattern']}" : 'from files it finds at run time',
            'macro' => isset($site['macro']) ? "with the route macro `{$site['macro']}`" : 'with a route macro',
            'package' => isset($site['provider']) ? "from route files that {$site['provider']} loads" : 'from route files that a provider loads',
            'attributes' => 'from route attributes',
            'folio' => 'from Folio pages',
            default => null,
        };
    }
}
