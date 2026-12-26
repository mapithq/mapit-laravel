<?php

use Mapit\Scanner;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process as SymfonyProcess;

/*
 * `route-origins` booted as a real app by a real `artisan` process, so that the install rule, the entry script
 * and the backtraces are the ones a user gets. Ground truth: the fixture's EXPECTED.md.
 */

const ORIGINS_FIXTURE = __DIR__.'/Fixtures/apps/route-origins';

/** The fixture's "Sites" table, without `routes`, as a static scan writes it. */
const ORIGINS_SITES = [
    ['file' => 'routes/menu.php', 'line' => 9, 'kind' => 'database', 'model' => 'App\\Models\\MenuItem', 'table' => 'menu_items', 'guard' => ["Schema::hasTable('menu_items')"]],
    ['file' => 'routes/web.php', 'line' => 9, 'kind' => 'config', 'key' => 'shop.reports'],
    ['file' => 'routes/web.php', 'line' => 13, 'kind' => 'files', 'pattern' => "base_path('routes/modules/*.php')"],
    ['file' => 'routes/web.php', 'line' => 16, 'kind' => 'macro', 'macro' => 'shopResource', 'defined_at' => ['file' => 'app/Providers/AppServiceProvider.php', 'line' => 13]],
];

/** @return list<array<string, mixed>> the sites of the table with the runtime count of each */
function originsSites(int ...$routes): array
{
    return array_map(static fn (array $site, int $count): array => [
        'file' => $site['file'], 'line' => $site['line'], 'routes' => $count, ...array_diff_key($site, ['file' => 1, 'line' => 1]),
    ], ORIGINS_SITES, $routes);
}

/** Copies the fixture (the package inside the app root, as installed) and adds what a real app has. */
function originsApp(): string
{
    $app = sys_get_temp_dir().'/mapit-origins-'.bin2hex(random_bytes(6));
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ORIGINS_FIXTURE, FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen(ORIGINS_FIXTURE)));
        if (str_starts_with($relative, '/shop-panel/')) {
            continue;
        }
        is_dir(dirname($app.$relative)) || mkdir(dirname($app.$relative), 0755, true);
        copy($file->getPathname(), $app.$relative);
    }
    foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views', 'database'] as $directory) {
        is_dir("{$app}/{$directory}") || mkdir("{$app}/{$directory}", 0755, true);
    }

    $db = new PDO("sqlite:{$app}/database/database.sqlite");
    $db->exec('create table menu_items (id integer primary key, verb text, url text, controller text, method text, route_name text)');
    $insert = $db->prepare('insert into menu_items (verb, url, controller, method, route_name) values (?, ?, ?, ?, ?)');
    $insert->execute(['get', 'admin/orders', 'App\\Http\\Controllers\\Admin\\OrderController', 'index', 'admin.orders.index']);
    $insert->execute(['post', 'admin/orders', 'App\\Http\\Controllers\\Admin\\OrderController', 'store', 'admin.orders.store']);
    unset($insert, $db);

    file_put_contents("{$app}/.env", "APP_URL=http://localhost\nDB_CONNECTION=sqlite\n");
    $autoload = var_export(dirname(__DIR__).'/vendor/autoload.php', true);
    file_put_contents("{$app}/artisan", <<<PHP
    <?php

    require {$autoload};
    spl_autoload_register(function (string \$class): void {
        foreach (['App\\\\' => 'app/', 'Database\\\\Seeders\\\\' => 'database/seeders/', 'Acme\\\\Shopkit\\\\' => 'vendor/acme/shopkit/src/'] as \$prefix => \$dir) {
            if (str_starts_with(\$class, \$prefix)) {
                require __DIR__.'/'.\$dir.str_replace('\\\\', '/', substr(\$class, strlen(\$prefix))).'.php';
            }
        }
    });
    \$app = require __DIR__.'/bootstrap/app.php';
    register_shutdown_function(fn () => file_put_contents(__DIR__.'/collection.txt', get_class(\$app['router']->getRoutes())));
    exit(\$app->handleCommand(new Symfony\Component\Console\Input\ArgvInput));
    PHP);

    return $app;
}

function originsArtisan(string $app, string ...$arguments): SymfonyProcess
{
    // Without the variables Testbench set: the app must read its own .env.
    $process = new SymfonyProcess([PHP_BINARY, 'artisan', ...$arguments], $app, ['APP_URL' => false, 'APP_ENV' => false, 'APP_KEY' => false, 'DB_CONNECTION' => false, 'DB_DATABASE' => false]);
    $process->setTimeout(120)->run();

    return $process;
}

/** @return array{routes: array<string, array>, metadata: array} */
function originsScan(string $app, string ...$options): array
{
    $process = originsArtisan($app, 'mapit:scan', ...$options);
    if ($process->getExitCode() !== 0) {
        throw new RuntimeException($process->getOutput().$process->getErrorOutput());
    }
    $graph = json_decode(file_get_contents("{$app}/storage/mapit/graph.json"), true);
    $routes = array_filter($graph['nodes'], static fn (array $n): bool => $n['type'] === 'route');

    return ['routes' => array_column($routes, null, 'id'), 'metadata' => $graph['metadata']];
}

/** @return array<string, array{problem: array|null, target: array|null}> the report on each missing name of home.blade.php */
function originsMissing(array $metadata): array
{
    $targets = array_column($metadata['unresolved'], 'target', 'id');
    $report = [];
    foreach (['admin.orders.index', 'admin.orders.export'] as $name) {
        $problem = array_values(array_filter($metadata['problems'], static fn (array $p): bool => str_contains($p['message'], "route('{$name}')")));
        $report[$name] = ['problem' => $problem[0] ?? null, 'target' => $targets["route:?:{$name}"] ?? null];
    }

    return $report;
}

const ORIGINS_REASON = ['reason' => 'may_be_generated', 'site' => ['file' => 'routes/menu.php', 'line' => 9, 'kind' => 'database']];

function at(string $reference): array
{
    [$file, $line] = explode(':', $reference);

    return ['file' => $file, 'line' => (int) $line];
}

function removeOriginsTree(string $directory): void
{
    foreach (array_diff(scandir($directory), ['.', '..']) as $entry) {
        $path = "{$directory}/{$entry}";
        is_dir($path) && ! is_link($path) ? removeOriginsTree($path) : @unlink($path);
    }
    @rmdir($directory);
}

afterEach(function () {
    if (isset($this->shop)) {
        removeOriginsTree($this->shop);
    }
});

it('records where each route of the app was registered, as EXPECTED.md lists them', function () {
    $this->shop = originsApp();
    ['routes' => $routes, 'metadata' => $metadata] = originsScan($this->shop);

    expect($metadata['scan_mode'])->toBe('runtime')
        ->and($metadata['route_origins'])->toBe(['mode' => 'traced', 'untraced' => 0]);

    $expected = [
        'route:GET:/' => ['routes/web.php:6', []],
        'route:GET:/reports/sales' => ['routes/web.php:9', []],
        'route:GET:/reports/returns' => ['routes/web.php:9', []],
        'route:GET:/blog' => ['routes/modules/blog.php:6', ['routes/web.php:13']],
        'route:GET:/stock' => ['routes/modules/stock.php:6', ['routes/web.php:13']],
        'route:GET:/admin/orders' => ['routes/menu.php:9', ['bootstrap/app.php:11']],
        'route:POST:/admin/orders' => ['routes/menu.php:9', ['bootstrap/app.php:11']],
        'route:GET:/orders' => ['routes/web.php:16', ['app/Providers/AppServiceProvider.php:14']],
        'route:GET:/orders/{id}' => ['routes/web.php:16', ['app/Providers/AppServiceProvider.php:15']],
    ];
    foreach ($expected as $id => [$site, $via]) {
        expect($routes)->toHaveKey($id);
        $meta = $routes[$id]['meta'];
        expect($meta['registered_at'])->toBe(at($site), $id)
            ->and($meta['registered_via'] ?? [])->toBe(array_map('at', $via), $id)
            ->and($meta['registered_in_vendor'])->toBeFalse()
            ->and($meta)->not->toHaveKeys(['registered_by', 'registered_package', 'variants'])
            // The static reader finds `/` and nothing else here.
            ->and($meta['dynamic'] ?? false)->toBe($id !== 'route:GET:/', $id)
            // Also for `/`, which the static reader found: its `file` and `line` are the same place.
            ->and([$routes[$id]['file'], $routes[$id]['line']])->toBe(array_values(at($site)), $id);
    }

    expect($routes)->not->toHaveKey('route:GET:/admin/orders/export')
        // A module's routes count at the `require` that loads them, by `registered_via`.
        ->and($metadata['route_sites'])->toEqual(originsSites(2, 2, 2, 2));

    $generated = array_filter($routes, static fn (array $route): bool => isset($route['meta']['generated_from']));
    expect(array_keys($generated))->toBe(['route:GET:/admin/orders', 'route:POST:/admin/orders'])
        ->and($routes['route:GET:/admin/orders']['meta']['generated_from'])->toBe(['kind' => 'database', 'table' => 'menu_items']);
    $graph = json_decode(file_get_contents("{$this->shop}/storage/mapit/graph.json"), true);
    expect(array_column($graph['nodes'], null, 'id')['table:menu_items']['meta']['feeds_routes'])->toBe(['routes/menu.php:9']);
});

it('shows the origins of a runtime scan in the viewer', function () {
    $this->shop = originsApp();
    originsScan($this->shop);
    $graph = json_decode(file_get_contents("{$this->shop}/storage/mapit/graph.json"), true);

    ['detail' => $orders, 'tree' => $tree] = viewerText($graph, 'route:GET:/admin/orders');

    expect($orders)->toContain('Registered at routes/menu.php:9 (one of 2 routes from this line)', 'Generated from the menu_items table.')
        ->and(viewerText($graph, 'route:GET:/blog')['detail'])->toContain('One of 2 routes counted at routes/web.php:13')
        ->and(viewerText($graph, 'route:GET:/orders')['detail'])->toContain('registers routes with the route macro shopResource.', 'The macro is defined at app/Providers/AppServiceProvider.php:13')
        ->and(viewerText($graph, 'route:GET:/shopkit/status')['detail'])->toContain('Registered in a package: acme/shopkit')
        ->and(viewerText($graph, 'table:menu_items')['detail'])->toContain('routes/menu.php:9 2 routes in this run')
        ->and($tree)->toContain('Dynamic routes by registration site (4)')
        ->and(viewerText($graph)['unresolved'])->toContain("route('admin.orders.export') has no route with this name. This app registers routes from the menu_items table (routes/menu.php:9) and has 3 other places that generate routes; the name may come from a row that is missing in this environment.");
})->skip(fn (): bool => (new ExecutableFinder)->find('node') === null, 'Node is not installed');

it('keeps a missing name high when the app was booted, and says to check the data', function () {
    $this->shop = originsApp();
    ['metadata' => $metadata] = originsScan($this->shop);
    ['admin.orders.index' => $index, 'admin.orders.export' => $export] = originsMissing($metadata);

    // The row is there, so the router has the route; the seeder's third row is not.
    expect($index)->toBe(['problem' => null, 'target' => null])
        ->and($export['target'])->toMatchArray(ORIGINS_REASON)
        ->and($export['problem'])->toMatchArray(['code' => 'broken_link', 'severity' => 'high', 'file' => 'resources/views/home.blade.php', 'line' => 3])
        ->and($export['problem']['message'])->toContain('from the `menu_items` table (routes/menu.php:9) and has 3 other places')
        ->and($export['problem']['fix'])->toBe('Check that the data exists in this environment (the `menu_items` table), or fix the name.');
});

it('writes the same sites from the code alone, without counts', function () {
    $this->shop = originsApp();

    $result = Scanner::staticOnly()->scan($this->shop);
    $nodes = array_column(array_map(static fn ($node): array => $node->toArray(), $result->graph->nodes()), null, 'id');

    expect($result->metadata['route_sites'])->toEqual(ORIGINS_SITES)
        ->and($result->metadata['route_origins'])->toBe(['mode' => 'static', 'untraced' => 0])
        ->and($nodes['table:menu_items']['meta']['feeds_routes'])->toBe(['routes/menu.php:9'])
        // No route is built from the data.
        ->and(array_keys(array_filter($nodes, static fn (array $n): bool => $n['type'] === 'route' && $n['file'] !== null)))->toBe(['route:GET:/']);

    foreach (originsMissing($result->metadata) as $name => $report) {
        expect($report['target'])->toMatchArray(ORIGINS_REASON, $name)
            ->and($report['problem'])->toMatchArray(['code' => 'unresolved', 'severity' => 'medium'], $name);
    }
});

it('joins routes registered by statements written over several lines', function () {
    $this->shop = originsApp();
    $added = <<<'PHP'

    foreach (['alpha', 'beta'] as $page) {
        Route::resource(
            $page,
            \App\Http\Controllers\StockController::class
        );
        Route::resource("{$page}-logs", \App\Http\Controllers\StockController::class)
            ->only(
                'index'
            );
        Route::get(
            "one/{$page}",
            [\App\Http\Controllers\StockController::class, 'index']
        )
            ->name("one.{$page}");
        Route::middleware('web')
            ->prefix($page)
            ->group(
                function () {
                    Route::view('inside', 'home');
                }
            );
    }
    PHP;
    file_put_contents("{$this->shop}/routes/web.php", $added."\n", FILE_APPEND);

    ['metadata' => $metadata] = originsScan($this->shop);

    $unclassified = array_filter($metadata['route_sites'], static fn (array $site): bool => ! isset($site['kind']));
    $empty = array_filter($metadata['route_sites'], static fn (array $site): bool => $site['routes'] === 0);
    expect(array_values($unclassified))->toBe([])
        ->and(array_values($empty))->toBe([]);
});

it('does not mark a route the static reader matched by the fallback', function () {
    $this->shop = originsApp();
    // The prefix is unreadable, so the ids differ and the match is by name and action.
    $added = "\nRoute::prefix(config('shop.admin_prefix', 'panel'))->group(function () {\n    Route::get('stocktakes', [\App\\Http\\Controllers\\StockController::class, 'index'])->name('stocktakes');\n});\n";
    file_put_contents("{$this->shop}/routes/web.php", $added, FILE_APPEND);

    ['routes' => $routes, 'metadata' => $metadata] = originsScan($this->shop);

    $id = array_key_first(array_filter($routes, static fn (array $n): bool => ($n['meta']['name'] ?? null) === 'stocktakes'));
    expect($routes[$id]['meta']['uri_unreadable'])->toBeTrue()
        ->and($routes[$id]['meta'])->not->toHaveKey('dynamic')
        ->and(array_sum(array_column($metadata['route_sites'], 'routes')))->toBe(8);
});

it('marks a route the app registers for a package controller', function () {
    $this->shop = originsApp();
    $added = "\nforeach (['a', 'b', 'c'] as \$page) {\n    Route::get(\"kit/{\$page}\", \\Illuminate\\Routing\\ViewController::class);\n}\n";
    file_put_contents("{$this->shop}/routes/web.php", $added, FILE_APPEND);
    $line = count(file("{$this->shop}/routes/web.php")) - 1;

    ['routes' => $routes, 'metadata' => $metadata] = originsScan($this->shop);

    expect($routes['route:GET:/kit/a']['meta'])->toMatchArray(['dynamic' => true, 'vendor' => true])
        ->and($routes['route:GET:/kit/a']['file'] ?? null)->toBeNull()
        ->and($metadata['route_sites'][0])->toEqual(['file' => 'routes/web.php', 'line' => $line, 'routes' => 3, 'kind' => 'array', 'count' => 3]);
});

it('keeps package and framework routes without a file of their own', function () {
    $this->shop = originsApp();
    ['routes' => $routes] = originsScan($this->shop);

    $status = $routes['route:GET:/shopkit/status'];
    $orders = $routes['route:GET:/shopkit/orders'];
    $up = $routes['route:GET:/up'];

    expect($status['meta'])->toMatchArray(['registered_at' => at('vendor/acme/shopkit/routes/shopkit.php:7'), 'registered_in_vendor' => true, 'registered_package' => 'acme/shopkit', 'vendor' => true, 'package' => 'acme/shopkit'])
        ->and($orders['meta'])->toMatchArray(['registered_at' => at('vendor/acme/shopkit/routes/shopkit.php:8'), 'registered_in_vendor' => true, 'registered_package' => 'acme/shopkit'])
        ->and($orders['meta'])->not->toHaveKeys(['vendor', 'package'])
        ->and($up['meta'])->toMatchArray(['registered_by' => 'framework', 'vendor' => true, 'package' => 'laravel/framework'])
        ->and($up['meta'])->not->toHaveKeys(['registered_at', 'registered_in_vendor']);
    foreach ([$status, $orders, $up] as $node) {
        expect($node['meta'])->not->toHaveKey('dynamic', message: $node['id']);
    }
    foreach ([$status, $orders, $up] as $node) {
        expect([$node['file'] ?? null, $node['line'] ?? null])->toBe([null, null], $node['id']);
    }
});

it('records a resource at the statement that registers it', function () {
    $this->shop = originsApp();
    file_put_contents("{$this->shop}/routes/web.php", "\nRoute::resource('stocktakes', \App\\Http\\Controllers\\StockController::class)->only('index');\n", FILE_APPEND);
    $line = count(file("{$this->shop}/routes/web.php"));

    ['routes' => $routes] = originsScan($this->shop);

    expect($routes['route:GET:/stocktakes']['meta']['registered_at'])->toBe(['file' => 'routes/web.php', 'line' => $line]);
});

it('keeps a generated route with no action location, and no variants for one loop', function () {
    $this->shop = originsApp();
    $added = "\nforeach (['a', 'b'] as \$page) {\n    Route::view(\"pages/{\$page}\", 'home');\n}\n";
    file_put_contents("{$this->shop}/routes/web.php", $added, FILE_APPEND);
    $line = count(file("{$this->shop}/routes/web.php")) - 1;

    ['routes' => $routes] = originsScan($this->shop);

    foreach (['route:GET:/pages/a', 'route:GET:/pages/b'] as $id) {
        expect($routes)->toHaveKey($id)
            ->and([$routes[$id]['file'], $routes[$id]['line']])->toBe(['routes/web.php', $line])
            ->and($routes[$id]['meta'])->not->toHaveKeys(['variants', 'variant_of']);
    }
});

it('says the routes are cached and traces nothing', function () {
    $this->shop = originsApp();
    expect(originsArtisan($this->shop, 'route:cache')->getExitCode())->toBe(0);

    ['routes' => $routes, 'metadata' => $metadata] = originsScan($this->shop);

    expect($metadata['route_origins']['mode'])->toBe('cached')
        ->and($metadata['route_origins']['untraced'])->toBeGreaterThanOrEqual(count($routes))
        ->and($routes['route:GET:/']['meta'])->not->toHaveKeys(['registered_at', 'registered_by', 'dynamic'])
        // Cached routes have no site: what the static reader missed is still marked, and nothing is grouped.
        ->and($routes['route:GET:/reports/sales']['meta']['dynamic'])->toBeTrue()
        ->and($routes['route:GET:/shopkit/status']['meta'])->not->toHaveKey('dynamic')
        // The code still says where routes are generated; nothing says how many came from where.
        ->and($metadata['route_sites'])->toEqual(ORIGINS_SITES)
        // Mapit never clears the cache.
        ->and(is_file("{$this->shop}/bootstrap/cache/routes-v7.php"))->toBeTrue();

    $export = originsMissing($metadata)['admin.orders.export'];
    expect($export['target'])->toMatchArray(ORIGINS_REASON)
        ->and($export['problem'])->toMatchArray(['code' => 'broken_link', 'severity' => 'high'])
        ->and($export['problem']['message'])->toContain('which the cached routes do not have', 'Routes are cached')->not->toContain('menu_items')
        ->and($export['problem']['fix'])->toStartWith('Run php artisan route:clear and scan again.');
});

it('installs the tracing collection for Mapit commands only', function (array $arguments, bool $traced) {
    $this->shop = originsApp();
    originsArtisan($this->shop, ...$arguments);

    expect(file_get_contents("{$this->shop}/collection.txt"))->toBe($traced ? 'Mapit\\Routes\\TracingRouteCollection' : 'Illuminate\\Routing\\RouteCollection');
})->with([
    [['mapit:scan'], true],
    [['mapit:doctor'], true],
    [['mapit:impact', 'menu_items'], true],
    [['route:list'], false],
    [['list'], false],
]);
