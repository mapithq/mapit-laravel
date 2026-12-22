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

        // Per route file: guarded by a condition outside it in every place it is read.
        $guarded = [];
        $plain = [];
        foreach ($definitions as $route) {
            if ($route->file === null) {
                continue;
            }
            if ($route->condition === null || ($route->conditionSite['file'] ?? null) === $route->file) {
                $plain[$route->file] = true;

                continue;
            }
            $guarded[$route->file] ??= $route;
        }

        $registered = [];
        foreach ($index->nodes(NodeType::Route) as $node) {
            if ($node->file !== null) {
                $registered[$node->file] = true;
            }
        }

        foreach ($guarded as $file => $route) {
            if (isset($plain[$file]) || isset($registered[$file]) || ! in_array($route->conditionKind, [ConditionKind::REQUEST_HOST, ConditionKind::CONSOLE], true)) {
                continue;
            }
            $site = "{$route->conditionSite['file']}:{$route->conditionSite['line']}";

            yield new Problem(
                self::CODE, Severity::Medium,
                $route->conditionKind === ConditionKind::CONSOLE
                    ? "{$file} is loaded only for web requests ({$route->condition}, {$site}). A runtime scan runs from the command line and does not load it, so this file's routes are missing from the map."
                    : "{$file} is loaded only when {$route->condition} ({$site}). A runtime scan from the command line has no request host, so this file's routes are missing from the map.",
                $route->conditionSite['file'], $route->conditionSite['line'],
                'Scan with a host: php artisan mapit:scan --host=<host>, where <host> is the one the condition checks. The static scan reads every branch, so it reads this file too.',
            );
        }
    }
}
