<?php

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;
use Mapit\Extractors\BladeExtractor;
use Mapit\Extractors\ControllerExtractor;
use Mapit\Extractors\RouteExtractor;
use Mapit\Output\JsonWriter;
use Mapit\Routes\RuntimeRouteReader;
use Mapit\Routes\StaticFallback;
use Mapit\Scanner;
use Mapit\ScanResult;
use Symfony\Component\Process\ExecutableFinder;

/*
 * A missing route name that shares a prefix with a route file the runtime scan did not register (ADR 0042, "Names of
 * a route file that was not registered"). Invented `shop-panel` app; its EXPECTED.md lists the names.
 */

const UNREGISTERED_APP = __DIR__.'/../../Fixtures/apps/route-origins/shop-panel';

const UNREGISTERED_VIEW = 'resources/views/home.blade.php';

const UNREGISTERED_WHEN = "only when request()->getHost() === config('shop.panel_host') (app/Providers/RouteServiceProvider.php:15).";

/** @param  array<string, string>  $files  path => contents, over a copy of the fixture */
function unregisteredApp(array $files): string
{
    $root = sys_get_temp_dir().'/mapit-unregistered-'.bin2hex(random_bytes(6));
    (new Filesystem)->copyDirectory(UNREGISTERED_APP, $root);
    foreach ($files as $path => $contents) {
        is_dir(dirname("{$root}/{$path}")) || mkdir(dirname("{$root}/{$path}"), 0755, true);
        file_put_contents("{$root}/{$path}", $contents);
    }
    test()->unregistered = [...test()->unregistered, $root];

    return $root;
}

/** A runtime scan in which only `routes/web.php` loaded. */
function unregisteredScan(bool $fallback = true, string $root = UNREGISTERED_APP): ScanResult
{
    Route::view('/', 'home')->name('home');
    $reader = new RuntimeRouteReader(app()->make('router'), $root, fallback: $fallback ? new StaticFallback : StaticFallback::off());

    return (new Scanner([new RouteExtractor($reader), new ControllerExtractor, new BladeExtractor]))->scan($root, 'shop');
}

/** @return array<string, array> `target` by placeholder id */
function unregisteredTargets(ScanResult $result): array
{
    return array_column($result->metadata['unresolved'], 'target', 'id');
}

/** @return array<int, array> problems about a route name in the view, by line */
function unregisteredProblems(ScanResult $result, string $file = UNREGISTERED_VIEW): array
{
    $found = array_filter($result->metadata['problems'], static fn (array $p): bool => $p['file'] === $file && str_contains($p['message'], "route('"));

    return array_column($found, null, 'line');
}

beforeEach(function () {
    $this->unregistered = [];
});

afterEach(function () {
    foreach ($this->unregistered as $root) {
        (new Filesystem)->deleteDirectory($root);
    }
});

it('says which file holds the prefix of a computed name, at low severity', function (bool $fallback) {
    $result = unregisteredScan($fallback);

    expect(unregisteredTargets($result)['route:?:panel.reports.index'])->toBe([
        'by' => 'name', 'value' => 'panel.reports.index', 'reason' => 'group_not_registered', 'route_file' => 'routes/panel.php',
        'computed' => true, 'condition' => "request()->getHost() === config('shop.panel_host')",
        'site' => ['file' => 'app/Providers/RouteServiceProvider.php', 'line' => 15, 'kind' => 'request_host'],
    ])
        ->and(unregisteredProblems($result)[2])->toMatchArray([
            'code' => 'broken_link', 'severity' => 'low',
            'message' => "\"Reports\" points to route('panel.reports.index'), which has no route in this run. The name is built by app code, so it may point to a route in routes/panel.php, which is not registered here: it loads ".UNREGISTERED_WHEN,
            'fix' => 'Run php artisan mapit:scan --host=<your host> to load the file, or look for the name among the routes read from the code (marked inferred; --no-static-fallback leaves them out).',
        ]);
})->with(['fallback on' => [true], 'fallback off' => [false]]);

it('resolves a literal name through the fallback, and gives it the reason without it', function () {
    $on = unregisteredScan();

    expect(unregisteredTargets($on))->not->toHaveKey('route:?:panel.orders.index')
        ->and($on->graph->node('route:GET:/panel/orders')->meta)->toMatchArray(['not_registered_at_runtime' => true])
        ->and(unregisteredProblems($on))->not->toHaveKey(1);
});

it('gives a literal name the reason when the fallback is off, without adding the routes', function () {
    $off = unregisteredScan(false);

    expect($off->graph->node('route:GET:/panel/orders'))->toBeNull()
        ->and($off->metadata)->not->toHaveKey('route_fallback')
        ->and(unregisteredTargets($off)['route:?:panel.orders.index'])->toMatchArray(['reason' => 'group_not_registered', 'route_file' => 'routes/panel.php'])
        ->and(unregisteredProblems($off)[1])->toMatchArray([
            'code' => 'broken_link', 'severity' => 'low',
            'message' => "\"Orders\" points to route('panel.orders.index'), which has no route in this run. The routes of routes/panel.php are not registered here: they load ".UNREGISTERED_WHEN,
        ]);
});

it('leaves a name whose prefix no unregistered file shares as it was', function () {
    $result = unregisteredScan(false);

    expect(unregisteredTargets($result)['route:?:admin.users.index'])->toBe(['by' => 'name', 'value' => 'admin.users.index'])
        ->and(unregisteredProblems($result)[3])->toMatchArray([
            'code' => 'broken_link', 'severity' => 'high',
            'message' => "\"Users\" points to route('admin.users.index'), which does not exist: the page fails to render.",
        ]);
});

it('reports a name that is not behind a link at low severity too', function () {
    $root = unregisteredApp(['app/Http/Controllers/OrderController.php' => "<?php\n\nnamespace App\\Http\\Controllers;\n\nclass OrderController\n{\n    public function index()\n    {\n        return redirect()->route('panel.done');\n    }\n}\n"]);
    Route::get('home/orders', 'App\\Http\\Controllers\\OrderController@index');

    $result = unregisteredScan(false, $root);
    $problem = unregisteredProblems($result, 'app/Http/Controllers/OrderController.php')[9];

    expect($problem)->toMatchArray(['code' => 'unresolved', 'severity' => 'low'])
        ->and($problem['message'])->toStartWith("route('panel.done') has no route in this run. The routes of routes/panel.php are not registered here");
});

it('says no condition and promises nothing for --host when it found none', function () {
    $provider = file_get_contents(UNREGISTERED_APP.'/app/Providers/RouteServiceProvider.php');
    $root = unregisteredApp(['app/Providers/RouteServiceProvider.php' => str_replace("if (request()->getHost() === config('shop.panel_host')) {\n                \$this->mapPanelRoutes();\n            }", '$this->mapPanelRoutes();', $provider)]);

    $result = unregisteredScan(false, $root);
    $problem = unregisteredProblems($result)[1];

    expect(unregisteredTargets($result)['route:?:panel.orders.index'])->toBe([
        'by' => 'name', 'value' => 'panel.orders.index', 'reason' => 'group_not_registered', 'route_file' => 'routes/panel.php',
    ])
        ->and($problem['message'])->toEndWith('The routes of routes/panel.php are not registered here.')
        ->and($problem['fix'])->toStartWith('Find out why routes/panel.php does not load here')
        ->toContain('may load it');
});

it('does not suggest --host for a condition the host does not decide', function () {
    $provider = file_get_contents(UNREGISTERED_APP.'/app/Providers/RouteServiceProvider.php');
    $root = unregisteredApp(['app/Providers/RouteServiceProvider.php' => str_replace("request()->getHost() === config('shop.panel_host')", "config('shop.panel')", $provider)]);

    $problem = unregisteredProblems(unregisteredScan(false, $root))[1];

    expect($problem['message'])->toContain("only when config('shop.panel') (app/Providers/RouteServiceProvider.php:15)")
        ->and($problem['fix'])->toStartWith('Check that condition')->not->toContain('--host');
});

it('takes the condition written inside the file when it holds every route', function () {
    $provider = file_get_contents(UNREGISTERED_APP.'/app/Providers/RouteServiceProvider.php');
    $root = unregisteredApp([
        'app/Providers/RouteServiceProvider.php' => str_replace("if (request()->getHost() === config('shop.panel_host')) {\n                \$this->mapPanelRoutes();\n            }", '$this->mapPanelRoutes();', $provider),
        'routes/panel.php' => "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nif (config('shop.panel')) {\n    Route::view('orders', 'home')->name('panel.orders.index');\n}\n",
    ]);

    expect(unregisteredTargets(unregisteredScan(false, $root))['route:?:panel.orders.index'])->toMatchArray([
        'condition' => "config('shop.panel')", 'site' => ['file' => 'routes/panel.php', 'line' => 5, 'kind' => 'env_config'],
    ]);
});

it('gives no reason when the code alone was read', function () {
    $metadata = Scanner::staticOnly()->scan(UNREGISTERED_APP, 'shop')->metadata;

    expect(array_column($metadata['unresolved'], 'target', 'id')['route:?:panel.reports.index'])
        ->toBe(['by' => 'name', 'value' => 'panel.reports.index', 'reason' => 'computed_no_route']);
});

// The order of reasons is fixed (route origins plan, B3): a generating site anywhere in the app is named first.
it('prefers may_be_generated when both apply', function () {
    $web = file_get_contents(UNREGISTERED_APP.'/routes/web.php');
    $root = unregisteredApp(['routes/web.php' => $web."\nforeach (config('shop.reports') as \$key) {\n    Route::view(\"reports/{\$key}\", 'home');\n}\n"]);

    $result = unregisteredScan(false, $root);

    expect(unregisteredTargets($result)['route:?:panel.orders.index']['reason'])->toBe('may_be_generated')
        ->and(unregisteredProblems($result)[1])->toMatchArray(['severity' => 'high'])
        ->and(unregisteredProblems($result)[1]['message'])->toContain('config key shop.reports')->not->toContain('routes/panel.php');
});

it('words the reason in the viewer as the doctor does', function (string $condition, bool $computed) {
    $provider = file_get_contents(UNREGISTERED_APP.'/app/Providers/RouteServiceProvider.php');
    $guarded = "if (request()->getHost() === config('shop.panel_host')) {\n                \$this->mapPanelRoutes();\n            }";
    $root = unregisteredApp(['app/Providers/RouteServiceProvider.php' => str_replace($guarded, $condition === '' ? '$this->mapPanelRoutes();' : str_replace("request()->getHost() === config('shop.panel_host')", $condition, $guarded), $provider)]);

    $result = unregisteredScan(false, $root);
    $graph = json_decode((new JsonWriter)->encode($result->graph, $result->metadata), true);
    $message = unregisteredProblems($result)[$computed ? 2 : 1]['message'];
    $words = substr($message, strpos($message, 'in this run. ') + strlen('in this run. '));
    $name = $computed ? 'panel.reports.index' : 'panel.orders.index';

    expect(viewerText($graph)['unresolved'])->toContain("route('{$name}') has no route with this name. {$words}");
})->with([
    'host' => ["request()->getHost() === config('shop.panel_host')"],
    'no condition' => [''],
])->with(['literal' => [false], 'computed' => [true]])->skip(fn (): bool => (new ExecutableFinder)->find('node') === null, 'Node is not installed');
