<?php

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use Mapit\Routes\RouteAction;
use Mapit\Routes\RouteDefinition;
use Mapit\Routes\RouteOrigins;
use Mapit\Routes\RuntimeRouteReader;

/*
 * Layer 2 of route origins (ADR 0042): `dynamic` marks a booted route the static reader did not find, and
 * `route_sites` groups those routes by the line that registered them.
 */

beforeEach(function () {
    $this->base = sys_get_temp_dir().'/mapit-dynamic-'.bin2hex(random_bytes(6));
    mkdir("{$this->base}/app", 0755, true);
    mkdir("{$this->base}/vendor/acme/kit", 0755, true);
    $this->base = realpath($this->base); // reflection resolves the symlinked temp folder
});

afterEach(function () {
    foreach (['app/handlers.php', 'vendor/acme/kit/handlers.php'] as $file) {
        @unlink("{$this->base}/{$file}");
    }
    foreach (['app', 'vendor/acme/kit', 'vendor/acme', 'vendor', ''] as $directory) {
        @rmdir("{$this->base}/{$directory}");
    }
});

/** A closure written in `$file` of the temporary app, so that it has an action location. */
function handlerIn(string $base, string $file): Closure
{
    file_put_contents("{$base}/{$file}", "<?php\n\nreturn fn () => 'ok';\n");

    return require "{$base}/{$file}";
}

/** @param  array<string, mixed>|null  $origin */
function sitedRoute(string $uri, ?array $origin, bool $dynamic = true): RouteDefinition
{
    return new RouteDefinition(['GET'], $uri, null, null, RouteAction::view('home'), [], null, null, '', origin: $origin, dynamic: $dynamic);
}

/** @return array{registered_at: array{file: string, line: int}} */
function siteAt(string $file, int $line): array
{
    return ['registered_at' => ['file' => $file, 'line' => $line], 'registered_in_vendor' => false];
}

it('marks an untraced app route the static reader did not find, and counts it in no site', function () {
    $container = new Container;
    $router = new Router(new Dispatcher($container), $container);
    $router->get('found', handlerIn($this->base, 'app/handlers.php'))->name('found');
    $router->get('missed', handlerIn($this->base, 'app/handlers.php'));
    $router->get('kit', handlerIn($this->base, 'vendor/acme/kit/handlers.php'));
    $static = [new RouteDefinition(['GET'], 'found', null, 'found', RouteAction::closure('app/handlers.php', 3), [], 'routes/web.php', 3, '')];

    $reader = new RuntimeRouteReader($router, $this->base);
    $routes = [];
    foreach ($reader->read($static) as $route) {
        $routes[$route->uri] = $route;
    }

    expect($routes['/found']->dynamic)->toBeFalse()
        ->and($routes['/missed']->dynamic)->toBeTrue()
        ->and($routes['/kit']->dynamic)->toBeFalse()
        ->and(RouteOrigins::sites(array_values($routes)))->toBe([]);
});

it('orders sites by their routes, then file, then line', function () {
    $routes = [
        sitedRoute('a', siteAt('routes/web.php', 9)),
        sitedRoute('b', siteAt('routes/web.php', 30)),
        sitedRoute('c', siteAt('routes/web.php', 4)),
        sitedRoute('d', siteAt('routes/menu.php', 12)),
        sitedRoute('e', siteAt('routes/web.php', 50)),
        sitedRoute('f', siteAt('routes/web.php', 50)),
    ];

    expect(RouteOrigins::sites($routes))->toBe([
        ['file' => 'routes/web.php', 'line' => 50, 'routes' => 2],
        ['file' => 'routes/menu.php', 'line' => 12, 'routes' => 1],
        ['file' => 'routes/web.php', 'line' => 4, 'routes' => 1],
        ['file' => 'routes/web.php', 'line' => 9, 'routes' => 1],
        ['file' => 'routes/web.php', 'line' => 30, 'routes' => 1],
    ]);
});

it('counts a route once and only when it is dynamic and has a site', function () {
    $routes = [
        sitedRoute('a', siteAt('routes/web.php', 9)),
        sitedRoute('a', siteAt('routes/web.php', 9)),
        sitedRoute('b', siteAt('routes/web.php', 9), dynamic: false),
        sitedRoute('c', null),
        sitedRoute('d', ['registered_by' => 'framework']),
    ];

    expect(RouteOrigins::sites($routes))->toBe([['file' => 'routes/web.php', 'line' => 9, 'routes' => 1]]);
});
