<?php

use Illuminate\Filesystem\Filesystem;
use Mapit\Routes\RouteDefinition;
use Mapit\Routes\RouteSiteFinder;
use Mapit\Routes\StaticRouteReader;
use Mapit\Support\ProjectFiles;

/*
 * Which classes the route reader and the site finder take for the router: the resolved name, never the short one.
 */

const ROUTING_MODEL = "<?php\nnamespace App\\Models;\nclass Route extends \\Illuminate\\Database\\Eloquent\\Model {}\n";

const ROUTING_FACADE = "<?php\nnamespace App\\Facades;\nclass Route extends \\Illuminate\\Support\\Facades\\Route {}\n";

/** @param  array<string, string>  $files  relative path => contents */
function routingFixture(array $files): string
{
    $root = sys_get_temp_dir().'/mapit-routing-'.bin2hex(random_bytes(6));
    $files += ['composer.json' => '{"autoload":{"psr-4":{"App\\\\":"app/"}}}'];
    foreach ($files as $path => $contents) {
        is_dir(dirname("{$root}/{$path}")) || mkdir(dirname("{$root}/{$path}"), 0755, true);
        file_put_contents("{$root}/{$path}", $contents);
    }

    return $root;
}

/**
 * The URIs the reader finds in an app, sorted.
 *
 * @param  array<string, string>  $files
 * @return list<string>
 */
function routedUris(array $files): array
{
    test()->app_root = routingFixture($files);
    $uris = array_map(static fn (RouteDefinition $route): string => $route->uri, (new StaticRouteReader)->read(ProjectFiles::for(test()->app_root)));
    sort($uris);

    return $uris;
}

afterEach(function () {
    if (isset($this->app_root)) {
        (new Filesystem)->deleteDirectory($this->app_root);
    }
});

it('reads the routes of every spelling of the router', function (string $head, string $call, array $files = []) {
    expect(routedUris($files + ['routes/web.php' => "<?php\n{$head}\n{$call}('a', 'X@y');\n"]))->toBe(['/a']);
})->with([
    'the facade import' => ['use Illuminate\Support\Facades\Route;', 'Route::get'],
    'the facade in full' => ['', '\Illuminate\Support\Facades\Route::get'],
    'the global alias' => ['', '\Route::get'],
    'no import' => ['', 'Route::get'],
    'an imported alias' => ['use Route;', 'Route::get'],
    'the facade under another name' => ['use Illuminate\Support\Facades\Route as Web;', 'Web::get'],
    'the router variable' => ['', '$router->get'],
    'the router class' => ['use Illuminate\Routing\Router;', 'Router::get'],
    'a facade of the app that extends it' => ['use App\Facades\Route;', 'Route::get', ['app/Facades/Route.php' => ROUTING_FACADE]],
]);

it('does not read a call on another class called Route or Router', function (string $head, string $call, array $files = []) {
    expect(routedUris($files + ['routes/web.php' => "<?php\n{$head}\n{$call}('a', 'X@y');\n"]))->toBe([]);
})->with([
    'an app model' => ['use App\Models\Route;', 'Route::get', ['app/Models/Route.php' => ROUTING_MODEL]],
    'an app model in full' => ['', '\App\Models\Route::get', ['app/Models/Route.php' => ROUTING_MODEL]],
    'a class of a package' => ['use Acme\Maps\Route;', 'Route::get'],
    'a router of a package' => ['use Acme\Maps\Router;', 'Router::get'],
    'an unimported name in a namespace' => ['namespace App\Http;', 'Route::get'],
]);

it('takes a global class Route of the app over the alias', function () {
    expect(routedUris([
        'composer.json' => '{"autoload":{"psr-4":{"":"lib/"}}}',
        'lib/Route.php' => "<?php\nclass Route {}\n",
        'routes/web.php' => "<?php\nRoute::get('a', 'X@y');\n",
    ]))->toBe([]);
});

it('keeps the sites and the routes of a facade of the app together', function () {
    test()->app_root = routingFixture([
        'app/Facades/Route.php' => ROUTING_FACADE,
        'routes/web.php' => "<?php\nuse App\\Facades\\Route;\nforeach (config('shop.pages') as \$page) {\n    Route::get(\$page, 'X@y');\n}\n",
    ]);
    $project = ProjectFiles::for(test()->app_root);
    $finder = new RouteSiteFinder($project);
    (new StaticRouteReader(sites: $finder))->read($project);

    expect(array_column($finder->found(), 'kind'))->toBe(['config']);
});
