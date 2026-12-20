<?php

namespace Mapit\Resolve;

/** What `RouteMatcher` found for one link: the routes to link, or why none was chosen. */
final readonly class RouteMatch
{
    /**
     * @param  array<string, string|null>  $targets  route id => `meta.via` of its edge; empty when no route was chosen
     * @param  bool  $inferred  the host is unknown, or registration order decides which route answers
     * @param  list<string>  $several  routes that all fit and that nothing but their order tells apart
     * @param  array<string, string>  $bases  route id => the route a relative link was resolved against to reach it
     */
    public function __construct(
        public array $targets = [],
        public bool $inferred = false,
        public array $several = [],
        public array $bases = [],
    ) {}
}
