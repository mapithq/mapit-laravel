<?php

namespace Mapit\Routes;

use Closure;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Routing\RouteRegistrar;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;
use SplObjectStorage;

/**
 * Where each booted route was registered (ADR 0042, layer 1). `TracingRouteCollection` records a backtrace
 * for every route added; `site()` is the rule that reads one. No absolute path leaves this class.
 */
final class RouteOrigins
{
    /** Frames read per route. A site beyond it is not guessed. */
    private const DEPTH = 40;

    private const COMMANDS = ['mapit:scan', 'mapit:doctor', 'mapit:impact'];

    /** @var list<string> the app root as given and with symlinks resolved, `/`-separated */
    private readonly array $roots;

    private readonly ?string $entry;

    private readonly string $mapit;

    /** @var SplObjectStorage<Route, array<string, mixed>> keyed by the object: a name is set after `add()` */
    private SplObjectStorage $origins;

    private bool $installed = false;

    /**
     * @param  string|null  $entry  the script PHP was started with (`artisan`); it is never a site
     * @param  string|null  $mapit  Mapit's own source folder
     */
    public function __construct(string $basePath, ?string $entry = null, ?string $mapit = null)
    {
        $roots = [$basePath, realpath($basePath) ?: $basePath];
        $this->roots = array_values(array_unique(array_map(fn (string $root): string => rtrim($this->slashes($root), '/').'/', $roots)));
        $this->entry = $entry === null ? null : $this->slashes($entry);
        $this->mapit = rtrim($this->slashes($mapit ?? dirname(__DIR__)), '/').'/';
        $this->origins = new SplObjectStorage;
    }

    /**
     * Whether the command line runs one of the commands that read the router. Only those trace (ADR 0042).
     *
     * @param  array<int, string>  $argv
     */
    public static function isMapitCommand(array $argv): bool
    {
        $arguments = array_slice(array_values($argv), 1);
        for ($i = 0; $i < count($arguments); $i++) {
            if ($arguments[$i] === '--env') {
                $i++; // its value is the next argument
            } elseif (! str_starts_with($arguments[$i], '-')) {
                return in_array($arguments[$i], self::COMMANDS, true);
            }
        }

        return false;
    }

    /**
     * Puts a tracing collection in the router. Only Laravel's own collection is replaced: an app or a package with
     * a collection of its own, and a compiled one (cached routes), keep theirs, so the app behaves the same.
     */
    public function install(Router $router): void
    {
        $routes = $router->getRoutes();
        if ($routes::class !== RouteCollection::class) {
            return;
        }

        $router->setRoutes(new TracingRouteCollection($this, $routes->getRoutes()));
        $this->installed = true;
    }

    public function installed(): bool
    {
        return $this->installed;
    }

    public function record(Route $route): void
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::DEPTH);
        foreach ($frames as $frame) {
            if ($this->isMacroCall($frame)) {
                $frames = debug_backtrace(0, self::DEPTH); // with arguments: they name the macro
                break;
            }
        }
        $origin = $this->site($frames, count($frames) >= self::DEPTH);
        if ($origin !== null) {
            $this->origins[$route] = $origin;
        }
    }

    /**
     * The `dynamic` routes by the site they count at: the classified site their `registered_at` or, failing that,
     * their `registered_via` names, else their `registered_at`. A route with no `registered_at` is in no site.
     *
     * @param  list<RouteDefinition>  $routes
     * @param  list<array<string, mixed>>  $classified  the sites the static reader found
     * @return array<string, list<string>> route ids by `file:line`
     */
    public static function assign(array $routes, array $classified = []): array
    {
        $known = [];
        foreach ($classified as $site) {
            $known["{$site['file']}:{$site['line']}"] = true;
        }

        $assigned = $counted = [];
        foreach ($routes as $route) {
            $at = $route->origin['registered_at'] ?? null;
            if (! $route->dynamic || $at === null || isset($counted[$route->id()])) {
                continue;
            }
            $counted[$route->id()] = true;
            $key = "{$at['file']}:{$at['line']}";
            foreach ([$at, ...($route->origin['registered_via'] ?? [])] as $frame) {
                if (isset($known["{$frame['file']}:{$frame['line']}"])) {
                    $key = "{$frame['file']}:{$frame['line']}";
                    break;
                }
            }
            $assigned[$key][] = $route->id();
        }

        return $assigned;
    }

    /**
     * `metadata.route_sites`: the classified sites and the other lines that registered `dynamic` routes, the one
     * with the most first, then by file and line.
     *
     * @param  list<RouteDefinition>  $routes
     * @param  list<array<string, mixed>>  $classified
     * @param  bool  $counts  false when nothing was traced: no site then says how many routes it gave
     * @return list<array<string, mixed>>
     */
    public static function sites(array $routes, array $classified = [], bool $counts = true): array
    {
        $assigned = $counts ? self::assign($routes, $classified) : [];

        $sites = [];
        foreach ($classified as $site) {
            $key = "{$site['file']}:{$site['line']}";
            $count = $counts ? ['routes' => count($assigned[$key] ?? [])] : [];
            $sites[$key] = ['file' => $site['file'], 'line' => $site['line'], ...$count, ...array_diff_key($site, ['file' => 1, 'line' => 1])];
        }
        foreach ($assigned as $key => $ids) {
            if (! isset($sites[$key])) {
                $colon = strrpos($key, ':');
                $sites[$key] = ['file' => substr($key, 0, $colon), 'line' => (int) substr($key, $colon + 1), 'routes' => count($ids)];
            }
        }

        $sites = array_values($sites);
        usort($sites, static fn (array $a, array $b): int => ($b['routes'] ?? 0) <=> ($a['routes'] ?? 0)
            ?: strcmp($a['file'], $b['file']) ?: $a['line'] <=> $b['line']);

        return $sites;
    }

    /** @return array<string, mixed>|null the route node's origin keys (graph schema, "Route origins") */
    public function of(Route $route): ?array
    {
        return $this->origins->offsetExists($route) ? $this->origins[$route] : null;
    }

    /**
     * The first frame outside the framework and Mapit, before the entry script. A route written in a macro's body
     * is registered where the macro is called, so the body's lines are passed over and go to `registered_via`. A
     * closure the caller passes to a macro is outside that body and keeps its own line. A body that cannot be
     * located takes every line up to the router's `macroCall()`.
     *
     * @param  list<array<string, mixed>>  $frames  as `debug_backtrace()` gives them
     * @param  bool  $truncated  the backtrace was cut, so a missing site proves nothing
     * @return array<string, mixed>|null null when there is no origin to tell
     */
    public function site(array $frames, bool $truncated = false): ?array
    {
        $own = [];
        $inBody = []; // indexes of `$own` that belong to a macro's body
        foreach ($frames as $frame) {
            if ($this->isMacroCall($frame)) {
                $body = $this->body($frame);
                foreach ($own as $i => [$file, $line]) {
                    if ($body === null || ($file === $body[0] && $line >= $body[1] && $line <= $body[2])) {
                        $inBody[$i] = true;
                    }
                }
            }
            $file = isset($frame['file']) ? $this->slashes($frame['file']) : null;
            if ($file === null || str_contains($file, "eval()'d code")) {
                continue;
            }
            if ($file === $this->entry) {
                break;
            }
            if (str_contains($file, '/vendor/laravel/framework/') || str_starts_with($file, $this->mapit)) {
                continue;
            }
            $own[] = [$file, (int) $frame['line']];
        }

        if ($own === []) {
            return $truncated ? null : ['registered_by' => 'framework'];
        }
        // Nothing but macro bodies: the framework called the macro, so a body line is the only one to show.
        $at = 0;
        while (isset($inBody[$at])) {
            $at++;
        }
        $at = isset($own[$at]) ? $at : 0;

        [$file, $line] = $own[$at];
        $path = $this->path($file);
        if ($path === null) {
            return null;
        }
        $package = $this->package($path);

        $via = [];
        foreach ([...array_slice($own, 0, $at), ...array_slice($own, $at + 1)] as [$other, $otherLine]) {
            $relative = $this->path($other);
            if (count($via) < 3 && $relative !== null && $this->package($relative) === null) {
                $via[] = ['file' => $relative, 'line' => $otherLine];
            }
        }

        return array_filter([
            'registered_at' => ['file' => $path, 'line' => $line],
            'registered_via' => $via,
            'registered_in_vendor' => $package !== null,
            'registered_package' => $package,
        ], static fn ($value): bool => $value !== null && $value !== []);
    }

    /** @param  array<string, mixed>  $frame */
    private function isMacroCall(array $frame): bool
    {
        return ($frame['function'] ?? null) === 'macroCall' && in_array($frame['class'] ?? null, [Router::class, RouteRegistrar::class], true);
    }

    /**
     * Where the called macro is written.
     *
     * @param  array<string, mixed>  $frame  a `macroCall()` frame, with its arguments
     * @return array{0: string, 1: int, 2: int}|null file, first line, last line
     */
    private function body(array $frame): ?array
    {
        $name = $frame['args'][0] ?? null;
        if (! is_string($name)) {
            return null;
        }

        try {
            $macro = (new ReflectionProperty($frame['class'], 'macros'))->getValue()[$name] ?? null;
            $function = match (true) {
                $macro instanceof Closure => new ReflectionFunction($macro),
                is_array($macro) => new ReflectionMethod(...$macro),
                is_object($macro) => new ReflectionMethod($macro, '__invoke'),
                default => null,
            };
        } catch (ReflectionException) {
            return null;
        }
        $file = $function?->getFileName();

        return is_string($file) ? [$this->slashes($file), (int) $function->getStartLine(), (int) $function->getEndLine()] : null;
    }

    /** Relative to the app; outside it, from the `vendor/<vendor>/<package>/` folder, else nothing. */
    private function path(string $file): ?string
    {
        foreach ($this->roots as $root) {
            if (str_starts_with($file, $root)) {
                return substr($file, strlen($root));
            }
        }

        return preg_match('#.*/(vendor/[^/]+/[^/]+/.+)$#', $file, $m) === 1 ? $m[1] : null;
    }

    private function package(string $path): ?string
    {
        return preg_match('#(?:^|/)vendor/([^/]+/[^/]+)/#', $path, $m) === 1 ? $m[1] : null;
    }

    private function slashes(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
