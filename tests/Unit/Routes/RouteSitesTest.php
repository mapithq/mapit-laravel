<?php

use Mapit\Routes\RouteSiteFinder;
use Mapit\Routes\StaticRouteReader;
use Mapit\Support\ProjectFiles;

/*
 * Layer 3 of route origins (ADR 0042): the places that generate routes, found by reading the code only.
 */

/** @param  array<string, string>  $files  relative path => contents */
function siteFixture(array $files): string
{
    $root = sys_get_temp_dir().'/mapit-sites-'.bin2hex(random_bytes(6));
    $files += ['composer.json' => '{"autoload":{"psr-4":{"App\\\\":"app/"}}}'];
    foreach ($files as $path => $contents) {
        is_dir(dirname("{$root}/{$path}")) || mkdir(dirname("{$root}/{$path}"), 0755, true);
        file_put_contents("{$root}/{$path}", $contents);
    }

    return $root;
}

/**
 * The sites of an app, each as `file:line` => everything else.
 *
 * @param  array<string, string>  $files
 * @return array<string, array<string, mixed>>
 */
function sitesOf(array $files): array
{
    test()->app_root = siteFixture($files);
    $project = ProjectFiles::for(test()->app_root);
    $finder = new RouteSiteFinder($project);
    (new StaticRouteReader(sites: $finder))->read($project);

    $found = [];
    foreach ($finder->found() as $site) {
        $found["{$site['file']}:{$site['line']}"] = array_diff_key($site, ['file' => 1, 'line' => 1]);
    }

    return $found;
}

/** `routes/web.php` with the given body; line 1 is `<?php`, so the body starts at line 2. */
function webSites(string $body, array $files = []): array
{
    return sitesOf($files + ['routes/web.php' => "<?php\n{$body}\n"]);
}

const SITES_MODEL = "<?php\nnamespace App\\Models;\nclass MenuItem extends \\Illuminate\\Database\\Eloquent\\Model {}\n";

afterEach(function () {
    if (isset($this->app_root)) {
        $remove = function (string $directory) use (&$remove): void {
            foreach (array_diff(scandir($directory), ['.', '..']) as $entry) {
                is_dir("{$directory}/{$entry}") ? $remove("{$directory}/{$entry}") : unlink("{$directory}/{$entry}");
            }
            rmdir($directory);
        };
        $remove($this->app_root);
    }
});

it('classifies what a loop goes over', function (string $iterable, array $expected) {
    $sites = webSites("foreach ({$iterable} as \$row) {\n    Route::get(\$row, 'X@y');\n}", ['app/Models/MenuItem.php' => SITES_MODEL]);

    expect($sites)->toBe(['routes/web.php:3' => $expected]);
})->with([
    'a model query' => ['\App\Models\MenuItem::query()->where("a", 1)->get()', ['kind' => 'database', 'model' => 'App\Models\MenuItem']],
    'every row of a model' => ['\App\Models\MenuItem::all()', ['kind' => 'database', 'model' => 'App\Models\MenuItem']],
    'a model cursor' => ['\App\Models\MenuItem::where("a", 1)->cursor()', ['kind' => 'database', 'model' => 'App\Models\MenuItem']],
    'a table' => ['\DB::table("menu_items")->where("a", 1)->get()', ['kind' => 'database', 'table' => 'menu_items']],
    'a table of another connection' => ['\DB::connection("cms")->table("pages")->get()', ['kind' => 'database', 'table' => 'cms.pages']],
    'a config key' => ['config("shop.reports")', ['kind' => 'config', 'key' => 'shop.reports']],
    'a config key through a collection' => ['collect(config("shop.reports"))->filter()->keys()', ['kind' => 'config', 'key' => 'shop.reports']],
    'a literal array' => ['["a", "b", "c"]', ['kind' => 'array', 'count' => 3]],
    'a filtered literal array' => ['array_filter(["a", "b"])', ['kind' => 'array']],
    'a glob' => ['glob(base_path("routes/modules/*.php"))', ['kind' => 'files', 'pattern' => 'base_path("routes/modules/*.php")']],
    'the File facade' => ['\File::allFiles(app_path("Modules"))', ['kind' => 'files', 'pattern' => 'app_path("Modules")']],
    'the directories of a folder' => ['\File::directories(app_path("Modules"))', ['kind' => 'files', 'pattern' => 'app_path("Modules")']],
    'every directory under a folder' => ['\File::allDirectories(app_path("Modules"))', ['kind' => 'files', 'pattern' => 'app_path("Modules")']],
    'a directory listing' => ['scandir(__DIR__."/modules")', ['kind' => 'files', 'pattern' => '__DIR__."/modules"']],
    'a finder' => ['\Symfony\Component\Finder\Finder::create()->files()->in(app_path("Modules"))', ['kind' => 'files', 'pattern' => 'app_path("Modules")']],
    'a JSON file' => ['json_decode(file_get_contents(base_path("menu.json")), true)', ['kind' => 'data_file', 'path' => 'base_path("menu.json")']],
    'a PHP data file' => ['require base_path("data/menu.php")', ['kind' => 'data_file', 'path' => 'base_path("data/menu.php")']],
    'a call Mapit does not know' => ['menu_rows()', ['kind' => 'unknown']],
    'a model that is not one' => ['\App\Support\Modules::all()', ['kind' => 'unknown']],
    'one row of a model' => ['\App\Models\MenuItem::first()->links()->get()', ['kind' => 'unknown']],
    'a spread array' => ['[...$a, "b"]', ['kind' => 'unknown']],
]);

it('writes no absolute path', function () {
    $sites = webSites("foreach (glob('/var/www/shop/routes/*.php') as \$file) {\n    require \$file;\n}");

    expect($sites)->toBe(['routes/web.php:3' => ['kind' => 'files']]);
});

it('follows a loop held in a variable that is assigned once', function () {
    $sites = webSites("\$reports = config('shop.reports');\nforeach (\$reports as \$key => \$title) {\n    Route::get(\"reports/{\$key}\", 'X@y');\n}");

    expect($sites)->toBe(['routes/web.php:4' => ['kind' => 'config', 'key' => 'shop.reports']]);
});

it('does not trust a variable that changes', function (string $change) {
    $sites = webSites("\$rows = ['a'];\n{$change}\nforeach (\$rows as \$row) {\n    Route::get(\$row, 'X@y');\n}");

    expect(array_column($sites, 'kind'))->toBe(['unknown']);
})->with([
    'assigned again' => ['$rows = load_rows();'],
    'appended to' => ['$rows[] = "b";'],
    'pushed to' => ['array_push($rows, "b");'],
]);

it('takes a variable a closure uses from around it', function () {
    $sites = webSites("\$rows = config('shop.pages');\nRoute::group([], function () use (\$rows) {\n    foreach (\$rows as \$row) {\n        Route::view(\$row, 'page');\n    }\n});");

    expect($sites)->toBe(['routes/web.php:5' => ['kind' => 'config', 'key' => 'shop.pages']]);
});

it('finds each() and array_map(), with a closure or an arrow function', function () {
    $sites = webSites(<<<'PHP'
    collect(config('a'))->each(fn ($p) => Route::view($p, 'x'));
    \App\Models\MenuItem::all()->each(function ($row) {
        Route::view($row->url, 'x');
    });
    array_map(fn ($p) => Route::view($p, 'x'), ['a', 'b']);
    PHP, ['app/Models/MenuItem.php' => SITES_MODEL]);

    expect($sites)->toBe([
        'routes/web.php:2' => ['kind' => 'config', 'key' => 'a'],
        'routes/web.php:4' => ['kind' => 'database', 'model' => 'App\Models\MenuItem'],
        'routes/web.php:6' => ['kind' => 'array', 'count' => 2],
    ]);
});

it('is no site when the loop only holds literal routes', function () {
    expect(webSites("foreach (config('a') as \$x) {\n    Route::view('fixed', 'x');\n}\ncollect(config('a'))->each(fn (\$p) => Route::view('p', 'x'));"))->toBe([]);
});

it('sees a variable made from the loop variable', function () {
    $sites = webSites("foreach (config('a') as \$row) {\n    \$uri = 'r/'.\$row['slug'];\n    Route::view(\$uri, 'x');\n}");

    expect(array_keys($sites))->toBe(['routes/web.php:4']);
});

it('counts two routes of one loop body as two sites', function () {
    $sites = webSites("foreach (config('a') as \$x) {\n    Route::view(\$x, 'x');\n    Route::view(\"{\$x}/edit\", 'x');\n}");

    expect(array_keys($sites))->toBe(['routes/web.php:3', 'routes/web.php:4']);
});

it('follows nested loops to the source', function (string $outer, string $inner, array $expected) {
    $sites = webSites("foreach ({$outer} as \$a) {\n    foreach ({$inner} as \$b) {\n        Route::view(\"{\$a}/{\$b}\", 'x');\n    }\n}");

    expect($sites)->toBe(['routes/web.php:4' => $expected]);
})->with([
    'the inner loop goes over the outer item' => ['config("shop.sections")', '$a["pages"]', ['kind' => 'config', 'key' => 'shop.sections']],
    'a literal array beside data says nothing' => ['["en", "fr"]', 'config("shop.pages")', ['kind' => 'config', 'key' => 'shop.pages']],
    'data beside a literal array' => ['config("shop.pages")', '["index", "show"]', ['kind' => 'config', 'key' => 'shop.pages']],
    'two literal arrays' => ['["en", "fr"]', '["a"]', ['kind' => 'array']],
    'two sources' => ['config("a")', 'config("b")', ['kind' => 'unknown']],
]);

it('calls a while or for loop unknown', function () {
    $sites = webSites("for (\$i = 0; \$i < 3; \$i++) {\n    Route::view(\"page/{\$i}\", 'x');\n}\nwhile (\$row = next_row()) {\n    Route::view(\$row, 'x');\n}");

    expect(array_column($sites, 'kind'))->toBe(['unknown', 'unknown']);
});

it('records the guards around a site, outermost first, as written', function () {
    $sites = webSites(<<<'PHP'
    if (Schema::hasTable('menu_items')) {
        try {
            foreach (config('a') as $x) {
                if ($x) {
                    Route::view($x, 'x');
                }
            }
        } catch (\Throwable $e) {
        }
    } else {
        foreach (config('a') as $x) {
            Route::view($x, 'y');
        }
    }
    PHP);

    expect(array_column($sites, 'guard'))->toBe([
        ["Schema::hasTable('menu_items')", 'try', '$x'],
        ["! (Schema::hasTable('menu_items'))"],
    ]);
});

it('keeps the guard of the code that loads a route file', function () {
    $sites = sitesOf([
        'routes/web.php' => "<?php\nif (config('shop.menu')) {\n    require __DIR__.'/menu.php';\n}\n",
        'routes/menu.php' => "<?php\nforeach (config('a') as \$x) {\n    Route::view(\$x, 'x');\n}\n",
    ]);

    expect($sites['routes/menu.php:3']['guard'])->toBe(["config('shop.menu')"]);
});

it('finds a dynamic method name outside a loop', function () {
    $sites = webSites("Route::{\$verb}('a', 'X@y');\nRoute::middleware('web')->{\$verb}('b', 'X@y');");

    expect($sites)->toBe(['routes/web.php:2' => ['kind' => 'unknown'], 'routes/web.php:3' => ['kind' => 'unknown']]);
});

it('finds a require of a path it cannot read', function () {
    $sites = webSites("foreach (glob(base_path('routes/m/*.php')) as \$file) {\n    require \$file;\n}\nrequire \$extra;\nrequire base_path('routes/'.'ok.php');\nrequire app_path('literal.php');\nforeach (config('a') as \$x) {\n    require __DIR__.'/a.php';\n}");

    expect($sites)->toBe([
        'routes/web.php:3' => ['kind' => 'files', 'pattern' => "base_path('routes/m/*.php')"],
        'routes/web.php:5' => ['kind' => 'unknown'],
    ]);
});

it('counts a group whose attributes come from the loop', function () {
    $sites = webSites(<<<'PHP'
    foreach (['en', 'fr'] as $locale) {
        Route::prefix($locale)
            ->group(base_path('routes/pages.php'));
    }
    foreach (config('a') as $area) {
        Route::prefix($area)->group(function () {
            Route::view('home', 'x');
        });
    }
    PHP, ['routes/pages.php' => "<?php\nRoute::view('about', 'x');\n"]);

    expect($sites)->toBe([
        'routes/web.php:4' => ['kind' => 'array', 'count' => 2],
        'routes/web.php:7' => ['kind' => 'config', 'key' => 'a'],
    ]);
});

it('places a resource on the last line of its statement', function () {
    $sites = webSites("foreach (config('a') as \$x) {\n    Route::resource(\$x, 'C')\n        ->only('index');\n    Route::get(\n        \$x,\n        'C@y',\n    )->name('n');\n}");

    expect(array_keys($sites))->toBe(['routes/web.php:4', 'routes/web.php:5']);
});

it('finds an app macro that registers routes, defined in another file', function () {
    $provider = <<<'PHP'
    <?php
    namespace App\Providers;
    use Illuminate\Support\Facades\Route;
    class AppServiceProvider extends \Illuminate\Support\ServiceProvider {
        public function boot(): void {
            Route::macro('shopResource', function (string $name) {
                Route::get($name, 'C@index');
            });
            Route::macro('nothing', fn () => 1);
        }
    }
    PHP;

    $sites = webSites("Route::shopResource('orders');\nRoute::middleware('web')->shopResource('items');\nRoute::nothing();\nforeach (config('a') as \$x) {\n    Route::shopResource(\$x);\n}", ['app/Providers/AppServiceProvider.php' => $provider]);

    $macro = ['kind' => 'macro', 'macro' => 'shopResource', 'defined_at' => ['file' => 'app/Providers/AppServiceProvider.php', 'line' => 6]];
    expect($sites)->toBe([
        'routes/web.php:2' => $macro,
        'routes/web.php:3' => $macro,
        'routes/web.php:6' => ['kind' => 'config', 'key' => 'a'],
    ]);
});

it('finds routes an app provider loads from a path it cannot read', function () {
    $provider = <<<'PHP'
    <?php
    namespace App\Providers;
    class ModuleServiceProvider extends \Illuminate\Support\ServiceProvider {
        public function boot(): void {
            foreach ($this->modules() as $module) {
                $this->loadRoutesFrom($module.'/routes.php');
            }
            $this->loadRoutesFrom(__DIR__.'/../../routes/web.php');
            foreach (glob(app_path('Helpers/*.php')) as $helper) {
                require_once $helper;
            }
            foreach (glob(base_path('routes/extra/*.php')) as $file) {
                \Illuminate\Support\Facades\Route::middleware('web')->group($file);
            }
        }
    }
    PHP;

    expect(sitesOf(['app/Providers/ModuleServiceProvider.php' => $provider]))->toBe([
        'app/Providers/ModuleServiceProvider.php:6' => ['kind' => 'package', 'provider' => 'App\Providers\ModuleServiceProvider'],
        'app/Providers/ModuleServiceProvider.php:13' => ['kind' => 'files', 'pattern' => "base_path('routes/extra/*.php')"],
    ]);
});

it('finds route attributes and Folio when the package is installed', function () {
    $controller = fn (string $class): string => "<?php\nnamespace App\\Http\\Controllers;\nuse Spatie\\RouteAttributes\\Attributes\\Get;\nclass {$class} {\n    #[Get('a')]\n    public function a() {}\n}\n";
    $files = [
        'app/Http/Controllers/A.php' => $controller('A'),
        'app/Http/Controllers/B.php' => $controller('B'),
        'app/Providers/FolioServiceProvider.php' => "<?php\nnamespace App\\Providers;\nclass FolioServiceProvider extends \\Illuminate\\Support\\ServiceProvider {\n    public function boot(): void {\n        \\Laravel\\Folio\\Folio::path(resource_path('views/pages'));\n    }\n}\n",
    ];

    expect(sitesOf($files))->toBe([]);

    $lock = json_encode(['packages' => [['name' => 'spatie/laravel-route-attributes'], ['name' => 'laravel/folio']]]);
    expect(sitesOf($files + ['composer.lock' => $lock]))->toBe([
        'app/Http/Controllers/A.php:5' => ['kind' => 'attributes', 'classes' => 2],
        'app/Providers/FolioServiceProvider.php:5' => ['kind' => 'folio', 'paths' => ["resource_path('views/pages')"]],
    ]);
});

it('reads a site the same with Windows line endings', function () {
    $sites = sitesOf(['routes/web.php' => "<?php\r\nif (config(\r\n    'a'\r\n)) {\r\n    foreach (glob(\r\n        base_path('routes/m/*.php')\r\n    ) as \$file) {\r\n        require \$file;\r\n    }\r\n}\r\n"]);

    expect($sites)->toBe(['routes/web.php:8' => ['kind' => 'files', 'pattern' => "base_path('routes/m/*.php')", 'guard' => ["config( 'a' )"]]]);
});

it('does not read a route action as a place that registers', function () {
    expect(webSites("Route::get('export', function () use (\$x) {\n    require \$x->path;\n});"))->toBe([]);
});

it('is no site when a loop changes only what names and URIs do not show', function () {
    $sites = webSites(<<<'PHP'
    foreach (central_domains() as $domain) {
        Route::middleware('web')->domain($domain)->group(base_path('routes/pages.php'));
        Route::view('home', 'x')->middleware($domain);
        Route::group(['domain' => $domain, 'middleware' => 'web'], function () {
            Route::view('about', 'x');
        });
    }
    foreach (config('a') as $area) {
        Route::group(['prefix' => $area], function () {
            Route::view('home', 'x');
        });
    }
    PHP, ['routes/pages.php' => "<?php\nRoute::view('p', 'x');\n"]);

    expect(array_keys($sites))->toBe(['routes/web.php:10']);
});

it('reads a callback a provider hands to the container', function () {
    $provider = "<?php\nnamespace App\\Providers;\nclass MenuServiceProvider extends \\Illuminate\\Support\\ServiceProvider {\n    public function boot(): void {\n        \$this->app->booted(function () {\n            foreach (config('menu') as \$uri) {\n                \\Illuminate\\Support\\Facades\\Route::view(\$uri, 'x');\n            }\n        });\n    }\n}\n";

    expect(sitesOf(['app/Providers/MenuServiceProvider.php' => $provider]))->toBe(['app/Providers/MenuServiceProvider.php:7' => ['kind' => 'config', 'key' => 'menu']]);
});

it('does not take an app class for a router because of its name', function (string $class) {
    $provider = "<?php\nnamespace App\\Providers;\nuse App\\Models\\{$class};\nclass LineServiceProvider extends \\Illuminate\\Support\\ServiceProvider {\n    public function boot(): void {\n        foreach (config('lines') as \$line) {\n            {$class}::where('line', \$line)->get(\$line);\n            {$class}::get(\$line);\n            {$class}::path(\$line);\n        }\n        {$class}::macro('lines', function () {\n            \\Illuminate\\Support\\Facades\\Route::view('lines', 'x');\n        });\n    }\n}\n";
    $model = "<?php\nnamespace App\\Models;\nclass {$class} extends \\Illuminate\\Database\\Eloquent\\Model {}\n";

    expect(sitesOf([
        'app/Providers/LineServiceProvider.php' => $provider,
        "app/Models/{$class}.php" => $model,
        'routes/web.php' => "<?php\nRoute::lines();\n",
        'composer.lock' => '{"packages":[{"name":"laravel/folio"}]}',
    ]))->toBe([]);
})->with(['Route', 'Router', 'Folio']);

it('knows the router by its facade, its alias and its variable', function (string $call) {
    $sites = webSites("use Illuminate\\Support\\Facades\\Route as Web;\nforeach (config('lines') as \$uri) {\n    {$call}(\$uri, 'x');\n}");

    expect($sites)->toBe(['routes/web.php:4' => ['kind' => 'config', 'key' => 'lines']]);
})->with([
    'the global alias' => ['\Route::view'],
    'the facade under another name' => ['Web::view'],
    'the router variable' => ['$router->view'],
    'the router from the container' => ["app('router')->view"],
]);

it('reads a model as a model when a facade or a helper class has its name', function (string $class) {
    $sites = webSites("use App\\Models\\{$class};\nforeach ({$class}::all() as \$row) {\n    Route::view(\$row, 'x');\n}", [
        "app/Models/{$class}.php" => "<?php\nnamespace App\\Models;\nclass {$class} extends \\Illuminate\\Database\\Eloquent\\Model {}\n",
    ]);

    expect($sites)->toBe(['routes/web.php:4' => ['kind' => 'database', 'model' => "App\\Models\\{$class}"]]);
})->with(['Collection', 'File', 'Config', 'DB', 'Finder']);

it('does not read another class as a facade because of its name', function (string $call) {
    $class = strstr($call, '::', true);
    $sites = webSites("use App\\Support\\{$class};\nforeach ({$call} as \$row) {\n    Route::view(\$row, 'x');\n}");

    expect($sites)->toBe(['routes/web.php:4' => ['kind' => 'unknown']]);
})->with(["Config::get('a')", "DB::table('a')->get()", "File::allFiles('a')", "Collection::make(['a'])"]);

it('writes no absolute path from an interpolated string', function (string $pattern) {
    $sites = webSites("\$dir = 'x';\nif (is_dir({$pattern})) {\n    foreach (glob({$pattern}) as \$file) {\n        require \$file;\n    }\n}");

    // The heredoc spans lines, so only what the site says is compared.
    expect(array_values($sites))->toBe([['kind' => 'files', 'guard' => ['?']]]);
})->with([
    'interpolated' => ['"/srv/data/{$dir}/*.php"'],
    'joined after interpolating' => ['"/srv/data/{$dir}" . "/*.php"'],
    'a heredoc' => ["<<<P\n/srv/data/{\$dir}\nP"],
]);

it('keeps a path written for a path helper', function (string $pattern) {
    $sites = webSites("\$area = 'x';\nif (is_dir({$pattern})) {\n    foreach (glob({$pattern}) as \$file) {\n        require \$file;\n    }\n}");

    expect($sites)->toBe(['routes/web.php:5' => ['kind' => 'files', 'pattern' => $pattern, 'guard' => ["is_dir({$pattern})"]]]);
})->with([
    'base_path' => ["base_path('/routes/modules/*.php')"],
    'app_path, interpolated' => ['app_path("/Modules/{$area}/*.php")'],
    'resource_path, joined' => ["resource_path('/routes/' . \$area)"],
]);

it('takes a loop over the files of each directory as one files site', function () {
    $sites = webSites(implode("\n", [
        'use Illuminate\Support\Facades\File;',
        '$path = base_path("routes/modules");',
        'foreach (File::directories($path) as $dir) {',
        '    foreach (File::files($dir) as $file) {',
        '        require $file->getPathname();',
        '    }',
        '    Route::prefix(basename($dir))->group($dir."/routes.php");',
        '}',
    ]));

    expect($sites)->toBe([
        'routes/web.php:6' => ['kind' => 'files', 'pattern' => '$path'],
        'routes/web.php:8' => ['kind' => 'files', 'pattern' => '$path'],
    ]);
});

it('does not call a model of a package a database source, nor an app class that extends one', function (string $class) {
    $files = ['app/Models/Permission.php' => "<?php\nnamespace App\\Models;\nuse Acme\\Access\\Models\\Permission as PackagePermission;\nclass Permission extends PackagePermission {}\n"];
    $sites = webSites("foreach ({$class}::all() as \$permission) {\n    Route::get(\$permission->slug, 'X@y');\n}", $files);

    expect($sites)->toBe(['routes/web.php:3' => ['kind' => 'unknown']]);
})->with(['\Acme\Access\Models\Permission', '\App\Models\Permission']);
