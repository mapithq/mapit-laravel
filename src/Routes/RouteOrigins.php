<?php

namespace Mapit\Routes;

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Routing\RouteRegistrar;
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
        $origin = $this->site($frames, count($frames) >= self::DEPTH);
        if ($origin !== null) {
            $this->origins[$route] = $origin;
        }
    }

    /** @return array<string, mixed>|null the route node's origin keys (graph schema, "Route origins") */
    public function of(Route $route): ?array
    {
        return $this->origins->offsetExists($route) ? $this->origins[$route] : null;
    }

    /**
     * The first frame outside the framework and Mapit, before the entry script. A macro's route is registered
     * where the macro is called: the frames up to the router's `macroCall()` are passed over, and the macro's
     * own lines go to `registered_via`.
     *
     * @param  list<array<string, mixed>>  $frames  as `debug_backtrace()` gives them
     * @param  bool  $truncated  the backtrace was cut, so a missing site proves nothing
     * @return array<string, mixed>|null null when there is no origin to tell
     */
    public function site(array $frames, bool $truncated = false): ?array
    {
        $own = [];
        $macroAt = 0; // how many of `$own` are inside the outermost macro call
        foreach ($frames as $frame) {
            if (($frame['function'] ?? null) === 'macroCall' && in_array($frame['class'] ?? null, [Router::class, RouteRegistrar::class], true)) {
                $macroAt = count($own);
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

        // Nothing but the body: the framework called the macro, so the body is the only line to show.
        $at = isset($own[$macroAt]) ? $macroAt : 0;
        if ($own === []) {
            return $truncated ? null : ['registered_by' => 'framework'];
        }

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
