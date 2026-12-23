<?php

namespace Mapit\Doctor\Checks;

use Mapit\Doctor\GraphIndex;
use Mapit\Doctor\Problem;
use Mapit\Doctor\Severity;
use Mapit\Graph\NodeType;
use Mapit\Routes\StaticRouteReader;
use Mapit\Support\ConditionKind;
use Throwable;

/**
 * A route file that loads only for a web request, when the scan ran from the command line (ADR 0034, amendment;
 * ADR 0042). Runtime mode only: a static scan reads every branch, so nothing is missing there.
 *
 * The condition that guards the file is read from the source and never evaluated. It matters when it asks about
 * the request host (`request_host`) or about the console (`console`), and the runtime scan registered no route
 * from the file. A file guarded by `env()` / `config()` or anything else can load under the CLI too, so it is
 * not reported; a file that registered at least one route is not reported either.
 */
final class ConditionalRouteFiles implements Check
{
    public const CODE = 'route_file_not_loaded_at_runtime';

    public function run(GraphIndex $index): iterable
    {
        if ($index->scanMode !== 'runtime' || $index->files === null) {
            return;
        }

        try {
            $definitions = (new StaticRouteReader)->read($index->files);
        } catch (Throwable) {
            return;
        }

        // Per route file, every way it is read: the conditions that decide whether it loads (those written outside
        // the file; the ones inside it, and loops, only decide which of its routes register).
        $reads = [];
        $plain = [];
        foreach ($definitions as $route) {
            if ($route->file === null) {
                continue;
            }
            $load = array_values(array_filter($route->conditions, static fn (array $c): bool => $c['file'] !== $route->file));
            if ($load === []) {
                $plain[$route->file] = true;

                continue;
            }
            $reads[$route->file][] = array_slice($load, 0, self::MAX_CONDITIONS);
        }

        $registered = [];
        foreach ($index->nodes(NodeType::Route) as $node) {
            if ($node->file !== null && ($node->meta['not_registered_at_runtime'] ?? false) !== true) {
                $registered[$node->file] = true;
            }
            if (isset($node->meta['registered_at'])) {
                $registered[$node->meta['registered_at']['file']] = true;
            }
        }

        foreach ($reads as $file => $guards) {
            if (isset($plain[$file]) || isset($registered[$file])) {
                continue;
            }
            // Report only when every guarded read asks about the request host or the console: another kind may
            // be satisfied by the command line, and then the file loads.
            $kinds = array_map(static fn (array $load): string => ConditionKind::strongest(...array_column($load, 'kind')), $guards);
            if (array_diff($kinds, [ConditionKind::REQUEST_HOST, ConditionKind::CONSOLE]) !== []) {
                continue;
            }

            $first = $guards[0];
            $condition = implode(' && ', array_column($first, 'text'));
            $site = "{$first[0]['file']}:{$first[0]['line']}";

            yield new Problem(
                self::CODE, Severity::Medium,
                $kinds[0] === ConditionKind::REQUEST_HOST
                    ? "{$file} is loaded only when {$condition} ({$site}). A runtime scan runs from the command line, where \$_SERVER['HTTP_HOST'] is not set and request() is built from the app URL, so this file's routes are not registered in the scan (the map has them only if the scan read them from the code, marked inferred)."
                    : "{$file} is loaded only when {$condition} ({$site}). A runtime scan runs from the command line, so this file's routes are not registered in the scan (the map has them only if the scan read them from the code, marked inferred).",
                $first[0]['file'], $first[0]['line'],
                'mapit:doctor reads the scan it is given and has no --host. Scan with php artisan mapit:scan --host=<host>, where <host> is the one the condition checks: the routes of this file then reach the map and the viewer, and this problem goes away.',
            );
        }
    }

    /** Conditions joined in the text, as `meta.condition` does. */
    private const MAX_CONDITIONS = 3;
}
