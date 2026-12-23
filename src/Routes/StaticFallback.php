<?php

namespace Mapit\Routes;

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
     * @param  list<RouteDefinition>  $static  what the static reader read
     * @param  list<RouteDefinition>  $runtime  what the router holds, host runs merged
     * @return list<RouteDefinition> `$runtime`, then the routes of the files it did not register
     */
    public function add(array $static, array $runtime): array
    {
        $this->report = ['files' => 0, 'routes' => 0];
        if (! $this->enabled) {
            return $runtime;
        }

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
