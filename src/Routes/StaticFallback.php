<?php

namespace Mapit\Routes;

use Mapit\Support\ConditionKind;

/**
 * The hybrid fallback of a runtime scan (ADR 0042): a route file the static reader sees loaded, none of whose routes
 * the booted router holds, is read from the code and its routes are added, marked. The usual cause is a condition
 * that is false under the command line (`if (request()->getHost() === ...)`, ADR 0034).
 *
 * Rules: a route id the runtime has is never replaced; a file with a runtime route is never touched; the added routes
 * are `inferred` and say they were not registered. Without a route trace (layer 1 of the route origins plan) a file
 * counts as registered when a runtime route names it as its file, or when a runtime route the reader could not match
 * by id (an unreadable prefix) has the name, or the methods and the action, of one of its routes.
 */
final class StaticFallback
{
    /** `--no-static-fallback` turns it off. */
    public bool $enabled = true;

    /** @var array{files: int, routes: int} what the last `add()` added */
    private array $report = ['files' => 0, 'routes' => 0];

    /** @var list<array{file: string, names: list<string>, condition: string|null, site: array{file: string, line: int, kind: string}|null}> */
    private array $unregistered = [];

    public static function off(): self
    {
        $self = new self;
        $self->enabled = false;

        return $self;
    }

    /** @return array{files: int, routes: int} */
    public function report(): array
    {
        return $this->report;
    }

    /**
     * The route files the last `add()` found nothing registered from, with the names read from them and the condition
     * that guards the file (both null when there is none to say). Listed also when the fallback is off.
     *
     * @return list<array{file: string, names: list<string>, condition: string|null, site: array{file: string, line: int, kind: string}|null}>
     */
    public function unregistered(): array
    {
        return $this->unregistered;
    }

    /**
     * @param  list<RouteDefinition>  $static  what the static reader read
     * @param  list<RouteDefinition>  $runtime  what the router holds, host runs merged
     * @return list<RouteDefinition> `$runtime`, then the routes of the files it did not register
     */
    public function add(array $static, array $runtime): array
    {
        $this->report = ['files' => 0, 'routes' => 0];
        $this->unregistered = [];

        $ids = $files = [];
        foreach ($runtime as $route) {
            $ids[$route->id()] = true;
            if ($route->file !== null && ! $route->vendor) {
                $files[$route->file] = true;
            }
            if (isset($route->origin['registered_at'])) {
                $files[$route->origin['registered_at']['file']] = true;
            }
        }

        $byFile = [];
        foreach ($static as $route) {
            if ($route->file !== null) {
                $byFile[$route->file][] = $route;
            }
        }

        // A booted route read from a route file is already credited to it. Only one the reader could not match by id
        // (it has the file of its action, or none) may stand for a static route of another file.
        $unmatched = array_values(array_filter($runtime, static fn (RouteDefinition $r): bool => $r->file === null || ! isset($byFile[$r->file])));

        foreach ($byFile as $file => $routes) {
            if (isset($files[$file]) || array_filter($routes, fn (RouteDefinition $r): bool => $this->heldAtRuntime($r, $unmatched)) !== []) {
                continue;
            }
            $this->unregistered[] = $this->describe((string) $file, $routes);
            if (! $this->enabled) {
                continue;
            }
            $added = 0;
            foreach ($routes as $route) {
                if (isset($ids[$route->id()])) {
                    continue;
                }
                $ids[$route->id()] = true;
                $runtime[] = $route->asNotRegistered();
                $added++;
            }
            if ($added > 0) {
                $this->report['files']++;
                $this->report['routes'] += $added;
            }
        }

        return $runtime;
    }

    /**
     * The condition is the one written outside the file that guards its load, as the doctor reads it for
     * `route_file_not_loaded_at_runtime`; else one `if` inside it that holds every route. With none, with several
     * different ones, or with a read that has none, nothing is said.
     *
     * @param  list<RouteDefinition>  $routes  the routes read from the file
     * @return array{file: string, names: list<string>, condition: string|null, site: array{file: string, line: int, kind: string}|null}
     */
    private function describe(string $file, array $routes): array
    {
        $names = $found = [];
        foreach ($routes as $route) {
            if ($route->name !== null) {
                $names[$route->name] = true;
            }
            // A loop header is not a condition.
            $load = array_values(array_filter($route->conditions, static fn (array $c): bool => $c['file'] !== $file && ! in_array($c['branch'], ['loop', 'after-loop'], true)));
            $guard = match (true) {
                $load !== [] => [
                    implode(' && ', array_column($load, 'text')),
                    ['file' => $load[0]['file'], 'line' => $load[0]['line'], 'kind' => ConditionKind::strongest(...array_column($load, 'kind'))],
                ],
                $route->condition !== null && $route->conditionSite !== null && $route->branch !== 'loop' => [
                    $route->condition,
                    ['file' => $route->conditionSite['file'], 'line' => $route->conditionSite['line'], 'kind' => $route->conditionKind ?? ConditionKind::OTHER],
                ],
                default => [null, null],
            };
            $found[serialize($guard)] = $guard;
        }
        [$condition, $site] = count($found) === 1 ? reset($found) : [null, null];

        return ['file' => $file, 'names' => array_map('strval', array_keys($names)), 'condition' => $condition, 'site' => $site];
    }

    /**
     * Whether a booted route is this static route under an id the reader could not match: the same name, or the same
     * methods and the same action.
     *
     * @param  list<RouteDefinition>  $unmatched
     */
    private function heldAtRuntime(RouteDefinition $route, array $unmatched): bool
    {
        foreach ($unmatched as $booted) {
            if (($route->name !== null && $route->name === $booted->name)
                || ($route->methods === $booted->methods && $route->action->sameAs($booted->action))) {
                return true;
            }
        }

        return false;
    }
}
