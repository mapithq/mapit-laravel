<?php

use Illuminate\Process\PendingProcess;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Mapit\Extractors\RouteExtractor;
use Mapit\Routes\HostRoutes;
use Mapit\Routes\HostRunner;
use Mapit\Routes\MiddlewareUse;
use Mapit\Routes\RouteAction;
use Mapit\Routes\RouteDefinition;
use Mapit\Routes\RuntimeRouteReader;
use Mapit\Scanner;
use Symfony\Component\Process\Process as SymfonyProcess;

const SHOP_PANEL = __DIR__.'/Fixtures/apps/route-origins/shop-panel';

beforeEach(function () {
    $this->out = sys_get_temp_dir().'/mapit-host-test-'.bin2hex(random_bytes(6));
    $this->app->setBasePath(SHOP_PANEL);
    $this->app->useStoragePath($this->out.'/storage');
});

afterEach(function () {
    removeHostTree($this->out);
});

function removeHostTree(string $directory): void
{
    if (! is_dir($directory)) {
        return;
    }
    foreach (array_diff(scandir($directory), ['.', '..']) as $entry) {
        $path = "{$directory}/{$entry}";
        is_dir($path) && ! is_link($path) ? removeHostTree($path) : unlink($path);
    }
    rmdir($directory);
}

function hostRoute(string $uri, string $name): RouteDefinition
{
    return new RouteDefinition(['GET'], $uri, null, $name, RouteAction::view('home'), [], 'routes/panel.php', 6, 'Route::get()');
}

/**
 * Stands in for the child process.
 *
 * @param  array<string, list<RouteDefinition>|string>  $answers  per host: the routes, or why it crashed
 * @param  list<PendingProcess>  $started
 */
function fakeHostRuns(array $answers, ?array &$started = null): void
{
    Process::fake(function (PendingProcess $process) use ($answers, &$started) {
        $started[] = $process;
        $host = $process->environment['MAPIT_HOST'];
        $answer = $answers[$host];
        $file = $process->environment[HostRunner::RESULT];
        if (is_string($answer)) {
            HostRunner::writeError($file, new RuntimeException($answer), SHOP_PANEL);

            return Process::result(exitCode: 255);
        }
        HostRunner::write($file, $answer, explode(':', $host)[0]);

        return Process::result();
    });
}

function scanJson(string $out, array $options): array
{
    $status = Artisan::call('mapit:scan', ['--json' => true, '--output' => $out.'/graph.json', ...$options]);
    $text = Artisan::output();

    return [
        'status' => $status,
        'text' => $text,
        'report' => json_decode($text, true),
        'graph' => is_file($out.'/graph.json') ? json_decode(file_get_contents($out.'/graph.json'), true) : null,
    ];
}

function routeNodes(array $graph): array
{
    return array_column(array_filter($graph['nodes'], static fn (array $n): bool => $n['type'] === 'route'), null, 'id');
}

it('refuses --host in static mode', function () {
    $this->app->bind(Scanner::class, fn () => Scanner::staticOnly());
    Process::fake();

    expect(Artisan::call('mapit:scan', ['--host' => ['panel.shop.test']]))->toBe(1)
        ->and(Artisan::output())->toContain('runtime mode');
    Process::assertNothingRan();
});

it('refuses options it cannot use', function (array $options, string $message) {
    Process::fake();

    expect(Artisan::call('mapit:scan', $options))->toBe(1)
        ->and(Artisan::output())->toContain($message);
    Process::assertNothingRan();
})->with([
    'a URL as host' => [['--host' => ['https://panel.shop.test']], 'without a scheme'],
    'a path' => [['--host' => ['panel.shop.test/admin']], 'without a scheme'],
    'an empty host' => [['--host' => ['']], 'without a scheme'],
    'too many hosts' => [['--host' => ['a.test', 'b.test', 'c.test', 'd.test', 'e.test', 'f.test']], 'at most 5'],
    'another scheme' => [['--host' => ['panel.shop.test'], '--scheme' => 'ftp'], 'http or https'],
    'a scheme alone' => [['--scheme' => 'https'], 'only used with --host'],
]);

it('gives the child the host, the scheme and APP_URL', function () {
    fakeHostRuns(['panel.shop.test:8443' => []], $started);

    scanJson($this->out, ['--host' => ['Panel.Shop.test:8443'], '--scheme' => 'https']);

    expect($started)->toHaveCount(1)
        ->and($started[0]->command)->toContain('artisan', 'mapit:scan', '--internal-host-run')
        ->and($started[0]->command[1])->toBe('-d')
        ->and($started[0]->command[2])->toStartWith('auto_prepend_file="')->toEndWith('/resources/host-prepend.php"')
        ->and($started[0]->path)->toBe(SHOP_PANEL)
        ->and($started[0]->environment)->toMatchArray([
            'APP_URL' => 'https://panel.shop.test:8443',
            'MAPIT_HOST' => 'panel.shop.test:8443',
            'MAPIT_HOST_SCHEME' => 'https',
            'MAPIT_HOST_PREPEND' => (string) ini_get('auto_prepend_file'),
            'HTTP_HOST' => false,
            'HTTPS' => false,
        ]);
});

it('uses http unless told otherwise', function () {
    fakeHostRuns(['panel.shop.test' => []], $started);

    scanJson($this->out, ['--host' => ['panel.shop.test']]);

    expect($started[0]->environment)->toMatchArray(['APP_URL' => 'http://panel.shop.test', 'MAPIT_HOST_SCHEME' => 'http']);
});

it('lets the child read .env again instead of inheriting what this process loaded from it', function () {
    $env = SHOP_PANEL.'/.env.hostrun';
    file_put_contents($env, "SHOP_LOADED=from-file\nSHOP_SHELL=from-file\n");
    $this->app->loadEnvironmentFrom('.env.hostrun');
    $_ENV['SHOP_LOADED'] = 'from-file';
    $_ENV['SHOP_SHELL'] = 'from-shell';

    try {
        fakeHostRuns(['panel.shop.test' => []], $started);
        scanJson($this->out, ['--host' => ['panel.shop.test']]);
    } finally {
        unlink($env);
        unset($_ENV['SHOP_LOADED'], $_ENV['SHOP_SHELL']);
    }

    expect($started[0]->environment['SHOP_LOADED'])->toBeFalse()
        ->and($started[0]->environment)->not->toHaveKey('SHOP_SHELL');
});

it('adds the routes of the host runs, the first one winning, and marks them', function () {
    fakeHostRuns([
        'panel.shop.test' => [hostRoute('/panel/orders', 'panel.orders.index')],
        'api.shop.test' => [hostRoute('/panel/orders', 'api.orders'), hostRoute('/api/orders', 'api.orders.index')],
    ]);

    $scan = scanJson($this->out, ['--host' => ['panel.shop.test', 'api.shop.test', 'panel.shop.test']]);
    $routes = routeNodes($scan['graph']);

    expect($scan['status'])->toBe(0)
        ->and($routes['route:GET:/panel/orders']['meta'])->toMatchArray(['name' => 'panel.orders.index', 'read_with_host' => 'panel.shop.test'])
        ->and($routes['route:GET:/api/orders']['meta']['read_with_host'])->toBe('api.shop.test')
        ->and($scan['graph']['metadata']['scan_host'])->toBe(['hosts' => ['panel.shop.test', 'api.shop.test'], 'scheme' => 'http'])
        ->and(array_column($scan['report']['host_runs'], 'new_routes', 'host'))->toBe(['panel.shop.test' => 1, 'api.shop.test' => 1]);
});

it('groups a dynamic route that only a host run read, and not one the fallback added', function () {
    $generated = new RouteDefinition(['GET'], 'menu/reports', null, null, RouteAction::view('home'), [], 'routes/menu.php', 9, 'Route::get()',
        origin: ['registered_at' => ['file' => 'routes/menu.php', 'line' => 9], 'registered_in_vendor' => false], dynamic: true);
    fakeHostRuns(['panel.shop.test' => [$generated]]);

    ['graph' => $graph] = scanJson($this->out, ['--host' => ['panel.shop.test']]);
    $routes = routeNodes($graph);

    expect($routes['route:GET:/menu/reports']['meta'])->toMatchArray(['dynamic' => true, 'read_with_host' => 'panel.shop.test'])
        // `routes/panel.php` is not loaded without a real host run here, so the fallback reads it from the code.
        ->and($routes['route:GET:/panel/orders']['meta'])->toHaveKey('not_registered_at_runtime')
        ->and($routes['route:GET:/panel/orders']['meta'])->not->toHaveKey('dynamic')
        ->and($graph['metadata']['route_sites'])->toBe([['file' => 'routes/menu.php', 'line' => 9, 'routes' => 1]]);
});

it('says when a host changes nothing', function () {
    fakeHostRuns(['other.shop.test' => []]);

    expect(Artisan::call('mapit:scan', ['--host' => ['other.shop.test'], '--output' => $this->out.'/graph.json']))->toBe(0)
        ->and(Artisan::output())->toContain('No new routes with host other.shop.test');
});

it('keeps the plain result and exits with the child code when a host run crashes', function () {
    fakeHostRuns(['reports.shop.test' => 'Database file does not exist.']);

    $scan = scanJson($this->out, ['--host' => ['reports.shop.test']]);

    expect($scan['status'])->toBe(255)
        ->and($scan['report']['host_runs'][0]['message'])->toContain('did not boot with host reports.shop.test: RuntimeException: Database file does not exist.')
        ->and($scan['graph']['nodes'])->not->toBeEmpty()
        ->and($scan['graph']['metadata'])->not->toHaveKey('scan_host');
});

it('fails when the host routes could not be merged', function () {
    $router = Mockery::mock(Router::class);
    $router->shouldReceive('getMiddlewareGroups')->andThrow(new RuntimeException('Router unreadable.'));
    $this->app->bind(Scanner::class, fn () => new Scanner([new RouteExtractor(new RuntimeRouteReader($router, SHOP_PANEL))]));
    fakeHostRuns(['panel.shop.test' => [hostRoute('/panel/orders', 'panel.orders.index')]]);

    $scan = scanJson($this->out, ['--host' => ['panel.shop.test']]);

    expect($scan['status'])->toBe(1)
        ->and($scan['report']['host_runs'][0]['message'])->toContain('were not added')
        ->and($scan['graph']['metadata'])->not->toHaveKey('scan_host');
});

it('keeps no host routes for a later command in the same process', function () {
    fakeHostRuns(['panel.shop.test' => [hostRoute('/panel/orders', 'panel.orders.index')]]);

    scanJson($this->out, ['--host' => ['panel.shop.test']]);

    expect(app(HostRoutes::class)->merge([]))->toBe([]);
});

it('reports what a child that wrote nothing printed', function () {
    Process::fake(fn () => Process::result(errorOutput: "\n  ParseError \n\n  syntax error in /home/someone/else/Boot.php\n", exitCode: 255));

    $scan = scanJson($this->out, ['--host' => ['panel.shop.test']]);

    expect($scan['report']['host_runs'][0]['message'])->toContain('ParseError syntax error in Boot.php');
});

it('refuses --internal-host-run outside a host run', function () {
    expect(Artisan::call('mapit:scan', ['--internal-host-run' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('cannot be run directly');
});

it('sets the server variables from the prepend file and loads the one it replaced', function () {
    mkdir($this->out.'/own (prepend)', 0755, true);
    $own = $this->out.'/own (prepend)/own.php';
    file_put_contents($own, "<?php\n\$ownSaw = \$_SERVER['HTTP_HOST'] ?? null;\n");
    $prepend = str_replace('\\', '/', dirname(__DIR__).'/resources/host-prepend.php');
    $code = 'echo json_encode([$_SERVER["HTTP_HOST"] ?? null, $_SERVER["SERVER_NAME"] ?? null, $_SERVER["SERVER_PORT"] ?? null, $_SERVER["HTTPS"] ?? null, $GLOBALS["ownSaw"] ?? null, isset($GLOBALS["mapitPrepend"])]);';

    // `-r` does not run auto_prepend_file, so the check is a script.
    file_put_contents($this->out.'/probe.php', '<?php '.$code);
    $run = function (array $env) use ($prepend): array {
        $process = new SymfonyProcess([PHP_BINARY, '-d', "auto_prepend_file=\"{$prepend}\"", $this->out.'/probe.php'], null, $env);
        $process->mustRun();

        return json_decode($process->getOutput(), true);
    };

    expect($run(['MAPIT_HOST' => 'panel.shop.test:8443', 'MAPIT_HOST_SCHEME' => 'https', 'MAPIT_HOST_PREPEND' => $own]))
        ->toBe(['panel.shop.test:8443', 'panel.shop.test', '8443', 'on', 'panel.shop.test:8443', false])
        ->and($run(['MAPIT_HOST' => 'panel.shop.test', 'MAPIT_HOST_SCHEME' => 'http', 'MAPIT_HOST_PREPEND' => $this->out.'/missing.php', 'HTTPS' => false]))
        ->toBe(['panel.shop.test', 'panel.shop.test', '80', null, null, false]);
});

it('leaves a scan without --host as it was', function () {
    Process::fake();

    $scan = scanJson($this->out, []);

    expect($scan['status'])->toBe(0)
        ->and($scan['report'])->not->toHaveKey('host_runs')
        ->and($scan['graph']['metadata'])->not->toHaveKey('scan_host');
    Process::assertNothingRan();
});

it('keeps a route mark through the middleware list and a serialized round trip', function () {
    $route = new RouteDefinition(['GET'], '/x', null, null, RouteAction::view('x'), [MiddlewareUse::fromName('auth', 'routes/web.php', 1, 'x')], 'routes/web.php', 1, 'x');
    $marked = $route->readWith('panel.shop.test');

    expect($marked->with('routes/web.php', 2)->readWithHost)->toBe('panel.shop.test')
        ->and(unserialize(serialize($marked))->middleware[0]->id)->toBe('middleware:auth');
});

it('loads the guarded routes in a real child process', function () {
    $app = $this->out.'/app';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SHOP_PANEL, FilesystemIterator::SKIP_DOTS)) as $file) {
        $target = $app.substr($file->getPathname(), strlen(SHOP_PANEL));
        is_dir(dirname($target)) || mkdir(dirname($target), 0755, true);
        copy($file->getPathname(), $target);
    }
    foreach (['bootstrap/cache', 'storage/logs', 'storage/framework/views'] as $directory) {
        mkdir("{$app}/{$directory}", 0755, true);
    }
    file_put_contents("{$app}/.env", "APP_URL=http://localhost\n");
    $autoload = var_export(dirname(__DIR__).'/vendor/autoload.php', true);
    file_put_contents("{$app}/artisan", <<<PHP
    <?php

    require {$autoload};
    spl_autoload_register(function (string \$class): void {
        if (str_starts_with(\$class, 'App\\\\')) {
            require __DIR__.'/app/'.str_replace('\\\\', '/', substr(\$class, 4)).'.php';
        }
    });
    \$app = require __DIR__.'/bootstrap/app.php';
    exit(\$app->handleCommand(new Symfony\Component\Console\Input\ArgvInput));
    PHP);

    // A prepend file the user already has, in a folder whose name needs quoting.
    mkdir($this->out.'/own (prepend)', 0755, true);
    $marker = var_export($this->out.'/seen.txt', true);
    file_put_contents($this->out.'/own (prepend)/own.php', "<?php\nfile_put_contents({$marker}, (\$_SERVER['HTTP_HOST'] ?? 'plain').\"\\n\", FILE_APPEND);\n");
    $own = str_replace('\\', '/', $this->out.'/own (prepend)/own.php');

    $scan = function (string ...$options) use ($app, $own): array {
        // Without the variables Testbench set: the app must read its own .env.
        $process = new SymfonyProcess([PHP_BINARY, '-d', "auto_prepend_file=\"{$own}\"", 'artisan', 'mapit:scan', '--json', ...$options], $app, ['APP_URL' => false, 'APP_ENV' => false, 'APP_KEY' => false, 'DB_CONNECTION' => false]);
        $process->setTimeout(120)->run();

        return [
            'stderr' => $process->getErrorOutput(),
            'status' => $process->getExitCode(),
            'report' => json_decode($process->getOutput(), true) ?? throw new RuntimeException($process->getOutput().$process->getErrorOutput()),
            'routes' => routeNodes(json_decode(file_get_contents("{$app}/storage/mapit/graph.json"), true)),
        ];
    };

    $plain = $scan();
    expect($plain['status'])->toBe(0)
        // The plain run does not load the file; the static fallback adds its routes, marked.
        ->and($plain['routes']['route:GET:/panel/orders']['meta'])->toMatchArray(['not_registered_at_runtime' => true])
        ->and($plain['routes']['route:GET:/panel/orders']['meta'])->not->toHaveKey('read_with_host')
        ->and($plain['report']['route_fallback'])->toBe(['files' => 2, 'routes' => 3]);

    // The text run says what was added, and suggests --host because the panel file is guarded by a host check.
    $text = function (string ...$options) use ($app, $own): string {
        $process = new SymfonyProcess([PHP_BINARY, '-d', "auto_prepend_file=\"{$own}\"", 'artisan', 'mapit:scan', ...$options], $app, ['APP_URL' => false, 'APP_ENV' => false, 'APP_KEY' => false, 'DB_CONNECTION' => false]);
        $process->setTimeout(120)->run();

        return $process->getOutput().$process->getErrorOutput();
    };
    expect($text())->toContain('3 route(s) in 2 route file(s) were not registered in this run', 'any condition', 'scan with --host=<host>', '--no-static-fallback')
        ->and($text('--no-static-fallback'))->not->toContain('were not registered in this run');

    $off = $scan('--no-static-fallback');
    expect($off['routes'])->not->toHaveKey('route:GET:/panel/orders')
        ->and($off['report'])->not->toHaveKey('route_fallback');

    $panel = $scan('--host=panel.shop.test');
    expect($panel['status'])->toBe(0)
        ->and($panel['report']['host_runs'][0])->toMatchArray(['ok' => true, 'new_routes' => 2, 'warnings' => []])
        ->and($panel['routes']['route:GET:/panel/orders']['meta']['read_with_host'])->toBe('panel.shop.test')
        ->and($panel['routes']['route:GET:/panel/orders']['meta'])->not->toHaveKey('not_registered_at_runtime')
        // The child run traces too.
        ->and($panel['routes']['route:GET:/panel/orders']['meta']['registered_at']['file'])->toBe('routes/panel.php')
        // The api file is still not loaded: only the file the host loaded is left out of the fallback.
        ->and($panel['report']['route_fallback'])->toBe(['files' => 1, 'routes' => 1])
        ->and($panel['routes']['route:GET:/api/orders']['meta'])->toMatchArray(['not_registered_at_runtime' => true])
        ->and($panel['routes']['route:GET:/']['meta'])->not->toHaveKey('read_with_host')
        ->and(file($this->out.'/seen.txt', FILE_IGNORE_NEW_LINES))->toBe(['plain', 'plain', 'plain', 'plain', 'plain', 'panel.shop.test']);

    $api = $scan('--host=api.shop.test');
    expect($api['report']['host_runs'][0])->toMatchArray(['ok' => true, 'new_routes' => 1])
        ->and($api['routes']['route:GET:/api/orders']['meta']['read_with_host'])->toBe('api.shop.test');

    $other = $scan('--host=other.shop.test');
    expect($other['report']['host_runs'][0])->toMatchArray(['ok' => true, 'new_routes' => 0]);

    $crash = $scan('--host=reports.shop.test', '--host=panel.shop.test');
    // What the crashed child printed is passed on, and stdout stays JSON.
    expect($crash['stderr'])->toContain('In Connection.php')
        ->and($crash['status'])->toBe(1)
        ->and($crash['report']['host_runs'][0]['message'])->toContain('did not boot with host reports.shop.test', 'QueryException')
        ->and($crash['report']['host_runs'][1])->toMatchArray(['ok' => true, 'new_routes' => 2]);
})->group('slow');
