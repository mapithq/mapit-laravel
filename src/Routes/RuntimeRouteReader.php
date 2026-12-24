<?php

namespace Mapit\Routes;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Mapit\Inertia\PropReader;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use Throwable;

/**
 * Reads the booted Router (ADR 0006): exact methods, URIs, names, middleware and
 * actions as Laravel resolved them. Read-only: it never calls `getController()` or
 * `gatherMiddleware()` (both can instantiate classes) and never dispatches a request.
 *
 * The Router does not know where a route was declared, so definition lines come
 * from the static reader when it found the same route id.
 */
final class RuntimeRouteReader
{
    /** @var array{mode: string, untraced: int}|null */
    private ?array $originsReport = null;

    /** @var list<array{file: string, line: int, routes: int}> */
    private array $sitesReport = [];

    public function __construct(
        private readonly Router $router,
        private readonly string $basePath,
        /** Routes the `--host` runs read, merged after the router's own (ADR 0042). */
        private readonly ?HostRoutes $hosts = null,
        /** The static fallback (ADR 0042); on unless the caller passes `StaticFallback::off()`. */
        private readonly StaticFallback $fallback = new StaticFallback,
        /** Where each route was registered; null, or not installed, when nothing traced (ADR 0042). */
        private readonly ?RouteOrigins $origins = null,
        private readonly bool $routesCached = false,
    ) {}

    /** @return array{mode: string, untraced: int}|null `metadata.route_origins` of the last `read()`; null when nothing traced */
    public function originsReport(): ?array
    {
        return $this->originsReport;
    }

    /** @return list<array{file: string, line: int, routes: int}> `metadata.route_sites` of the last `read()` */
    public function sitesReport(): array
    {
        return $this->sitesReport;
    }

    /** @return array{files: int, routes: int} what the last `read()` added from route files the router did not register */
    public function fallbackReport(): array
    {
        return $this->fallback->report();
    }

    /** The verbs this Laravel registers for `Route::any()` / `Route::redirect()`. */
    public function anyVerbs(): array
    {
        return array_values(Router::$verbs);
    }

    /**
     * @param  list<RouteDefinition>  $static
     * @return list<RouteDefinition>
     */
    public function read(array $static): array
    {
        $byId = [];
        foreach ($static as $definition) {
            $byId[$definition->id()][] = $definition;
        }

        $groups = array_keys($this->router->getMiddlewareGroups());
        $routes = array_values($this->router->getRoutes()->getRoutes());
        $actions = array_map(fn (Route $route): RouteAction => $this->action($route), $routes);
        $matches = $this->matches($routes, $actions, $byId, $static);
        $definitions = [];
        $untraced = 0;

        foreach ($routes as $i => $route) {
            $origin = $this->origins?->of($route);
            $untraced += $origin === null ? 1 : 0;
            $definition = $this->definition($route, $groups, $actions[$i], $matches[$i]['match'], $matches[$i]['exact'], $origin);
            if ($definition !== null) {
                $definitions[] = $definition;
            }
        }

        $this->originsReport = $this->routesCached || $this->origins?->installed()
            ? ['mode' => $this->routesCached ? 'cached' : 'traced', 'untraced' => $untraced]
            : null;

        $definitions = $this->fallback->add($static, $this->hosts?->merge($definitions) ?? $definitions);
        $this->sitesReport = RouteOrigins::sites($definitions);

        return $definitions;
    }

    /**
     * The static route each booted route is, by id first and then by the fallback. The fallback is one to
     * one: when two booted routes (`/fr/x` and `/en/x`) fit the same static route, neither gets it and
     * both keep what the router reports.
     *
     * @param  list<Route>  $routes
     * @param  list<RouteAction>  $actions
     * @param  array<string, list<RouteDefinition>>  $byId
     * @param  list<RouteDefinition>  $static
     * @return array<int, array{match: ?RouteDefinition, exact: bool}>
     */
    private function matches(array $routes, array $actions, array $byId, array $static): array
    {
        $result = [];
        $picks = [];
        foreach ($routes as $i => $route) {
            $uri = RouteDefinition::normalizeUri($route->uri());
            $methods = RouteDefinition::normalizeMethods($route->methods());
            $name = $route->getName();
            $probe = new RouteDefinition($methods, $uri, $route->getDomain(), $name, RouteAction::unresolved(), [], null, null, '');

            // Two files may define the same id (`/` in the `if` file and in the `else` file): the booted route is the
            // one whose action is the same, else the first.
            $hits = $byId[$probe->id()] ?? [];
            $hit = $hits === [] ? null : ($this->withSameAction($hits, $actions[$i]) ?? $hits[0]);
            // The same id with two different names is two routes (a plain `/login` and another one the
            // static reader could not tell apart): do not give one the file and line of the other.
            if ($hit !== null && $hit->name !== null && $name !== null && $hit->name !== $name) {
                $hit = null;
            }
            if ($hit !== null) {
                $result[$i] = ['match' => $hit, 'exact' => true];

                continue;
            }

            $result[$i] = ['match' => null, 'exact' => false];
            $pick = $this->fallback($methods, $uri, $route->getDomain(), $name, $actions[$i], $static);
            if ($pick !== null) {
                $picks[$i] = $pick;
            }
        }

        $claims = array_count_values(array_map(static fn (RouteDefinition $d): string => $d->id(), $picks));
        foreach ($picks as $i => $pick) {
            if ($claims[$pick->id()] === 1) {
                $result[$i]['match'] = $pick;
            }
        }

        return $result;
    }

    /** @param  list<RouteDefinition>  $candidates */
    private function withSameAction(array $candidates, RouteAction $booted): ?RouteDefinition
    {
        foreach ($candidates as $candidate) {
            if ($this->sameAction($candidate->action, $booted)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $groups
     * @param  bool  $exact  the static route has this route's id (else it came from the fallback, or there is none)
     * @param  array<string, mixed>|null  $origin  where the route was registered
     */
    private function definition(Route $route, array $groups, RouteAction $action, ?RouteDefinition $match, bool $exact, ?array $origin): ?RouteDefinition
    {
        $uri = RouteDefinition::normalizeUri($route->uri());
        $methods = RouteDefinition::normalizeMethods($route->methods());
        $domain = $route->getDomain();

        if (! $action->isResolved() && $match !== null) {
            $action = $match->action;
        }

        // A route nobody in the app parsed: a package or framework route, or an app route the
        // static reader could not read. Without an action location there is nothing to cite.
        // Only a match by id says the app defines it; the fallback never clears the vendor flag.
        // A registration site in the app is a location too.
        $site = ($origin['registered_in_vendor'] ?? null) === false ? $origin['registered_at'] : null;
        $vendor = null;
        if (! $exact) {
            if ($match === null && $action->file === null && $site === null) {
                return null;
            }
            $vendor = $action->file === null ? null : $this->vendorOf($action->file);
        }
        // A node's `file` means the app's own code, so a route a package handles keeps none.
        $site = $match === null && $vendor === null ? $site : null;

        $file = $match?->file ?? $site['file'] ?? $action->file;
        $line = $match?->line ?? $site['line'] ?? $action->line;
        if ($file === null || $line === null) {
            return null; // no location to cite as evidence
        }

        $staticUses = [];
        foreach ($match?->middleware ?? [] as $use) {
            $staticUses[$use->id] = $use;
        }
        $snippet = $match->snippet ?? "{$route->uri()} -> ".($route->getActionName());

        $excluded = array_map(fn (string $m): string => $this->id($m, $groups), $route->excludedMiddleware());
        $middleware = [];
        foreach ($route->middleware() as $name) {
            if (! is_string($name)) {
                continue; // closure middleware has no name
            }
            $use = MiddlewareUse::fromName($name, $file, $line, $snippet);
            $id = $this->id($name, $groups);
            if (in_array($id, $excluded, true) || isset($middleware[$id])) {
                continue;
            }
            $known = $staticUses[$id] ?? null;
            $middleware[$id] = new MiddlewareUse(
                $id, $use->parameters,
                $known->file ?? $file, $known->line ?? $line, $known->snippet ?? $snippet,
            );
        }

        // A route the static reader found keeps its own spelling of the domain and of an unreadable
        // prefix: the booted value depends on the machine (.env, locale), and the id must not (ADR 0034).
        return new RouteDefinition(
            $methods, $match?->uriUnreadable ? $match->uri : $uri, $match !== null ? $match->domain : $domain,
            $route->getName(), $action, array_values($middleware),
            $match?->file ?? $site['file'] ?? null, $match?->line ?? $site['line'] ?? null, $snippet,
            $vendor !== null, $vendor['package'] ?? null,
            $match?->domainSource, $match?->prefixSource, $match?->uriUnreadable ?? false,
            // The condition a route was read under is the static reader's; only a match by id says it is this route.
            condition: $exact ? $match?->condition : null, branch: $exact ? $match?->branch : null,
            conditionSite: $exact ? $match?->conditionSite : null, conditionKind: $exact ? $match?->conditionKind : null,
            definedAt: $match?->definedAt,
            origin: $origin,
            atRegistration: $site !== null,
            dynamic: $match === null && $this->registeredByApp($origin, $vendor),
        );
    }

    /**
     * A package's and the framework's routes are never `dynamic`. A route with no origin (untraced, or cached
     * routes) has only its handler to tell by.
     *
     * @param  array<string, mixed>|null  $origin
     * @param  array{package: ?string}|null  $vendor
     */
    private function registeredByApp(?array $origin, ?array $vendor): bool
    {
        return $origin === null ? $vendor === null : ($origin['registered_in_vendor'] ?? null) === false;
    }

    /**
     * The id lookup misses when the static id spells the route differently from the booted router:
     * a domain read from `env()` / `config()`, or a prefix the static reader could not read. Then
     * the static route with the same methods, name and action whose domain and URI fit is the one, if
     * only one is. An unreadable prefix matches any segments, so it is also required to be named: a route
     * with no name and a closure at another line is a different route.
     *
     * @param  list<string>  $methods
     * @param  list<RouteDefinition>  $static
     */
    private function fallback(array $methods, string $uri, ?string $domain, ?string $name, RouteAction $action, array $static): ?RouteDefinition
    {
        $found = [];
        foreach ($static as $candidate) {
            if ($candidate->methods !== $methods || $candidate->name !== $name
                || ($candidate->uriUnreadable && $name === null)
                || ! $this->sameAction($candidate->action, $action)
                || ! $this->sameDomain($candidate, $domain) || ! $this->sameUri($candidate, $uri)) {
                continue;
            }
            $found[$candidate->id()] ??= $candidate;
        }

        return count($found) === 1 ? array_values($found)[0] : null;
    }

    private function sameAction(RouteAction $static, RouteAction $booted): bool
    {
        return $static->sameAs($booted);
    }

    /** A domain that is not a literal fits any booted value, an empty one included. */
    private function sameDomain(RouteDefinition $static, ?string $domain): bool
    {
        if ($static->domain === null) {
            return $domain === null;
        }

        return $static->domainSource === 'literal' ? $static->domain === $domain : true;
    }

    /** An unreadable segment (`{?}`, `{config(key)}`) stands for any number of segments, none included. */
    private function sameUri(RouteDefinition $static, string $uri): bool
    {
        if (! $static->uriUnreadable) {
            return $static->uri === $uri;
        }

        $pattern = '';
        foreach (explode('/', trim($static->uri, '/')) as $segment) {
            $pattern .= RouteDefinition::isUnreadableSegment($segment) ? '(?:/[^/]+)*' : '/'.preg_quote($segment, '#');
        }

        return preg_match('#^'.$pattern.'$#', $uri) === 1;
    }

    /** @param  list<string>  $groups */
    private function id(string $name, array $groups): string
    {
        $base = explode(':', ltrim($name, '\\'), 2)[0];

        return MiddlewareUse::idFor($base, in_array($base, $groups, true));
    }

    private function action(Route $route): RouteAction
    {
        $uses = $route->getAction('uses');

        // Route::view(), Route::inertia() and Route::redirect() register a framework controller and keep their arguments in the defaults.
        $framework = is_string($uses) ? ltrim($uses, '\\') : null;
        if ($framework === 'Illuminate\\Routing\\ViewController@__invoke' && is_string($route->defaults['view'] ?? null)) {
            return RouteAction::view($route->defaults['view']);
        }
        if ($framework === 'Inertia\\Controller@__invoke' && is_string($route->defaults['component'] ?? null)) {
            return RouteAction::inertia($route->defaults['component'], PropReader::fromArray((array) ($route->defaults['props'] ?? [])));
        }
        if ($framework === 'Illuminate\\Routing\\RedirectController@__invoke' && is_string($route->defaults['destination'] ?? null)) {
            return RouteAction::redirect($route->defaults['destination'], (int) ($route->defaults['status'] ?? 302));
        }

        try {
            if ($uses instanceof \Closure) {
                $reflection = new ReflectionFunction($uses);
                $file = $this->relative($reflection->getFileName());

                return $file === null ? RouteAction::unresolved() : RouteAction::closure($file, $reflection->getStartLine());
            }

            if (is_string($uses) && str_contains($uses, '@')) {
                [$class, $method] = explode('@', $uses, 2);
                if ($method === '__invoke') {
                    return $this->classOnly($class);
                }
                $reflection = new ReflectionMethod($class, $method);

                return RouteAction::controller($class, $method, $this->relative($reflection->getFileName()), $reflection->getStartLine() ?: null);
            }
        } catch (Throwable) {
            // not loadable (e.g. a cached, serialized closure): the caller falls back to the static action
        }

        return RouteAction::unresolved();
    }

    /**
     * A route given only a class. `__invoke` may come from a package (Livewire's page
     * components): the route is still the class's, so it is located there.
     */
    private function classOnly(string $class): RouteAction
    {
        $method = new ReflectionMethod($class, '__invoke');
        $declaring = new ReflectionClass($class);

        if (is_subclass_of($class, 'Livewire\\Component')) {
            return RouteAction::component($class, $this->relative($declaring->getFileName()), $declaring->getStartLine() ?: null);
        }

        $at = $method->getFileName() === $declaring->getFileName() ? $method : $declaring;

        return RouteAction::controller($class, '__invoke', $this->relative($at->getFileName()), $at->getStartLine() ?: null);
    }

    private function relative(string|false $file): ?string
    {
        if ($file === false) {
            return null;
        }
        $base = rtrim(str_replace('\\', '/', $this->basePath), '/').'/';
        $file = str_replace('\\', '/', $file);

        return str_starts_with($file, $base) ? substr($file, strlen($base)) : $file;
    }

    /**
     * `null` for a file inside the app; otherwise the package that owns it, resolved from
     * `vendor/<vendor>/<package>/` (relative to the app, or absolute for a path outside it).
     * The package is `null` when the file is outside the app but not under a `vendor/` folder.
     *
     * @return array{package: ?string}|null
     */
    private function vendorOf(string $file): ?array
    {
        $file = str_replace('\\', '/', $file);
        $absolute = preg_match('#^(?:[A-Za-z]:)?/#', $file) === 1; // `/srv/app/...` or `D:/a/app/...`
        if (preg_match($absolute ? '#/vendor/([^/]+)/([^/]+)/#' : '#^vendor/([^/]+)/([^/]+)/#', $file, $m)) {
            return ['package' => "{$m[1]}/{$m[2]}"];
        }

        return $absolute ? ['package' => null] : null;
    }
}
