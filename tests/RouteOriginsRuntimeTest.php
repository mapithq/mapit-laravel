<?php

use Symfony\Component\Process\Process as SymfonyProcess;

/*
 * `route-origins` booted as a real app by a real `artisan` process, so that the install rule, the entry script
 * and the backtraces are the ones a user gets. Ground truth: the fixture's EXPECTED.md, runtime columns this
 * change writes (`dynamic`, `route_sites`, `generated_from` and `may_be_generated` come later).
 */

const ORIGINS_FIXTURE = __DIR__.'/Fixtures/apps/route-origins';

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
            ->and($meta)->not->toHaveKeys(['registered_by', 'registered_package', 'dynamic', 'variants'])
            // Also for `/`, which the static reader found: its `file` and `line` are the same place.
            ->and([$routes[$id]['file'], $routes[$id]['line']])->toBe(array_values(at($site)), $id);
    }

    expect($routes)->not->toHaveKey('route:GET:/admin/orders/export');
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
        expect([$node['file'] ?? null, $node['line'] ?? null])->toBe([null, null], $node['id']);
    }
});

it('records a resource at the statement that registers it', function () {
    $this->shop = originsApp();
    file_put_contents("{$this->shop}/routes/web.php", "\nRoute::resource('stocktakes', \\App\\Http\\Controllers\\StockController::class)->only('index');\n", FILE_APPEND);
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
        ->and($routes['route:GET:/']['meta'])->not->toHaveKeys(['registered_at', 'registered_by'])
        // Mapit never clears the cache.
        ->and(is_file("{$this->shop}/bootstrap/cache/routes-v7.php"))->toBeTrue();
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
