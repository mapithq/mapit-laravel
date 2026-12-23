<?php

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use Mapit\Routes\RouteOrigins;

/*
 * Real backtraces of routes made through macros. A route written in the macro's body is registered where the
 * macro is called; one written in a closure the caller passes in keeps its own line (ADR 0042).
 */

beforeEach(function () {
    Router::flushMacros();
    $this->base = sys_get_temp_dir().'/mapit-macros-'.bin2hex(random_bytes(6));
    mkdir($this->base); // before `RouteOrigins` resolves its symlinks
    $container = new Container;
    $this->router = new Router(new Dispatcher($container), $container);
    $this->origins = new RouteOrigins($this->base);
    $this->origins->install($this->router);
});

afterEach(function () {
    Router::flushMacros();
    foreach (['app', 'routes', 'vendor/acme/kit', 'vendor/acme', 'vendor', ''] as $directory) {
        foreach (glob("{$this->base}/{$directory}/*.php") ?: [] as $file) {
            unlink($file);
        }
        @rmdir("{$this->base}/{$directory}");
    }
});

/** Writes the files and loads them in order; every one sees `$router`. */
function loadMacroFiles(string $base, Router $router, array $files): void
{
    foreach ($files as $path => $lines) {
        is_dir(dirname("{$base}/{$path}")) || mkdir(dirname("{$base}/{$path}"), 0755, true);
        file_put_contents("{$base}/{$path}", "<?php\n".implode("\n", $lines)."\n");
    }
    foreach (array_keys($files) as $path) {
        require "{$base}/{$path}";
    }
}

/** @return array<string, array{0: string, 1: list<string>}> uri => site and `registered_via`, as `file:line` */
function macroSites(Router $router, RouteOrigins $origins): array
{
    $at = static fn (array $place): string => "{$place['file']}:{$place['line']}";
    $sites = [];
    foreach ($router->getRoutes()->getRoutes() as $route) {
        $origin = $origins->of($route);
        $sites[$route->uri()] = [$at($origin['registered_at']), array_map($at, $origin['registered_via'] ?? [])];
    }

    return $sites;
}

it('gives a route in the macro body the line that calls the macro', function () {
    loadMacroFiles($this->base, $this->router, [
        'app/macros.php' => [
            '$router->macro(\'shop\', function () {',            // 2
            '    $this->get(\'plain\', \'C@a\');',                 // 3
            '    $this->group([\'prefix\' => \'in\'], function () {', // 4
            '        $this->get(\'grouped\', \'C@b\');',           // 5
            '    });',
            '});',
        ],
        'routes/web.php' => ['$router->shop();'],                 // 2
    ]);

    $sites = macroSites($this->router, $this->origins);

    expect($sites['plain'])->toBe(['routes/web.php:2', ['app/macros.php:3']])
        ->and($sites['in/grouped'])->toBe(['routes/web.php:2', ['app/macros.php:5', 'app/macros.php:4']]);
});

it('gives each route in a closure passed to a macro its own line', function (string $macros, string $routes) {
    loadMacroFiles($this->base, $this->router, array_merge_recursive(
        [$macros => [
            '$router->macro(\'localized\', function (Closure $routes) {',  // 2
            '    $this->group([\'prefix\' => \'ar\'], $routes);',           // 3
            '});',                                                         // 4
        ]],
        [$routes => [
            '$router->localized(function () use ($router) {',
            '    $router->get(\'a\', \'C@a\');',
            '    $router->get(\'b\', \'C@b\');',
            '});',
        ]],
    ));
    $first = $macros === $routes ? 5 : 2;

    $sites = macroSites($this->router, $this->origins);
    $call = "{$routes}:{$first}";
    $body = str_starts_with($macros, 'vendor/') ? [] : ["{$macros}:3"];

    expect($sites['ar/a'])->toBe(["{$routes}:".($first + 1), [...$body, $call]])
        ->and($sites['ar/b'])->toBe(["{$routes}:".($first + 2), [...$body, $call]]);
})->with([
    'an app macro' => ['app/macros.php', 'routes/web.php'],
    'a package macro' => ['vendor/acme/kit/macros.php', 'routes/web.php'],
    'defined and used in one file' => ['routes/web.php', 'routes/web.php'],
]);

it('passes over the bodies of nested macros', function () {
    loadMacroFiles($this->base, $this->router, [
        'app/macros.php' => [
            '$router->macro(\'inner\', function () {',           // 2
            '    $this->get(\'deep\', \'C@a\');',                  // 3
            '});',
            '$router->macro(\'outer\', function (Closure $more) {', // 5
            '    $this->inner();',                               // 6
            '    $more();',                                      // 7
            '});',
        ],
        'routes/web.php' => [
            '$router->outer(function () use ($router) {',        // 2
            '    $router->get(\'own\', \'C@b\');',                 // 3
            '});',
        ],
    ]);

    $sites = macroSites($this->router, $this->origins);

    expect($sites['deep'])->toBe(['routes/web.php:2', ['app/macros.php:3', 'app/macros.php:6']])
        ->and($sites['own'])->toBe(['routes/web.php:3', ['app/macros.php:7', 'routes/web.php:2']]);
});
