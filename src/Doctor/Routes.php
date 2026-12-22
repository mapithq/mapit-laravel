<?php

namespace Mapit\Doctor;

use Mapit\Graph\EdgeType;
use Mapit\Graph\Node;

/** Small readings of `route` nodes shared by the checks. */
final class Routes
{
    /** Defined by the app: not a package route and not an unresolved placeholder. */
    public static function ownedByApp(Node $route): bool
    {
        return $route->file !== null && ($route->meta['vendor'] ?? false) !== true && ($route->meta['unresolved'] ?? false) !== true;
    }

    public static function uri(Node $route): string
    {
        $uri = $route->meta['uri'] ?? null;

        return is_string($uri) ? '/'.ltrim($uri, '/') : $route->label;
    }

    /** The domain the route answers on, as the source says it (`admin.example.test`, `env(KEY)`), or null for any host. */
    public static function domain(Node $route): ?string
    {
        $domain = $route->meta['domain'] ?? null;

        return is_string($domain) && $domain !== '' ? $domain : null;
    }

    /** `GET /posts (posts.index)`; a route with a domain says it: `GET admin.example.test/login (admin.login)` */
    public static function describe(Node $route): string
    {
        $methods = array_diff($route->meta['methods'] ?? [], ['HEAD']);
        $name = $route->meta['name'] ?? null;
        $domain = self::domain($route);
        $uri = self::uri($route);

        return trim(implode('|', $methods).' '.($domain !== null ? $domain.($uri === '/' ? '' : $uri) : $uri)).(is_string($name) ? " ({$name})" : '');
    }

    /** Called by machines, not people: under `/api`, in `routes/api.php` or behind the `api` group. */
    public static function isApi(Node $route, GraphIndex $index): bool
    {
        $uri = self::uri($route);
        if ($uri === '/api' || str_starts_with($uri, '/api/') || str_starts_with((string) $route->file, 'routes/api')) {
            return true;
        }
        foreach ($index->outgoing($route->id, EdgeType::ProtectedBy) as $edge) {
            if ($edge->to === 'middleware:api') {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the `mode` of each access rule (`auth`, `guest`, `can`, `role`, …) */
    public static function accessModes(Node $route): array
    {
        $rules = is_array($route->meta['access'] ?? null) ? $route->meta['access'] : [];

        return array_values(array_unique(array_filter(array_map(static fn ($r): ?string => is_array($r) ? ($r['mode'] ?? null) : null, $rules))));
    }
}
