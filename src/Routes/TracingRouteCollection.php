<?php

namespace Mapit\Routes;

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;

/**
 * Laravel's route collection, noting where each route was added (ADR 0042). Every registration in Laravel 11,
 * 12 and 13 ends in `add()`; matching, names and order are the parent's.
 */
final class TracingRouteCollection extends RouteCollection
{
    /** @param  array<int, Route>  $existing  routes registered before; copied, with no origin */
    public function __construct(private readonly RouteOrigins $origins, array $existing = [])
    {
        foreach ($existing as $route) {
            parent::add($route);
        }
    }

    public function add(Route $route)
    {
        $this->origins->record($route);

        return parent::add($route);
    }
}
