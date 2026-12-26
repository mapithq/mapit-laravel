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

const UNREGISTERED_PROVIDER = 'app/Providers/RouteServiceProvider.php';

const UNREGISTERED_HOST = "request()->getHost() === config('shop.panel_host')";

const UNREGISTERED_GUARDED = 'if ('.UNREGISTERED_HOST.") {\n                \$this->mapPanelRoutes();\n            }";

const UNREGISTERED_VIEW = 'resources/views/home.blade.php';

const UNREGISTERED_WHEN = "only when request()->getHost() === config('shop.panel_host') (app/Providers/RouteServiceProvider.php:15).";

/**
 * A file of the fixture with `\n` line endings (a Windows checkout has `\r\n`), and with each text replaced. A text
 * that is not there throws: a replacement that matched nothing would run the test on the unchanged file.
 *
 * @param  array<string, string>  $replace  text => its replacement, applied in order
 */
function unregisteredFixture(string $path, array $replace = []): string
{
    $contents = str_replace("\r\n", "\n", file_get_contents(UNREGISTERED_APP."/{$path}"));
    foreach ($replace as $search => $replacement) {
        if (! str_contains($contents, $search)) {
            throw new RuntimeException("Not found in {$path}: {$search}");
        }
        $contents = str_replace($search, $replacement, $contents);
    }

    return $contents;
}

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

/** A runtime scan in which only `routes/web.php` loaded, read as `Scanner::forApplication()` reads it. */
function unregisteredScan(bool $fallback = true, string $root = UNREGISTERED_APP): ScanResult
{
    Route::view('/', 'home')->name('home');
    $reader = new RuntimeRouteReader(app()->make('router'), $root, fallback: $fallback ? new StaticFallback : StaticFallback::off());

    return (new Scanner([new RouteExtractor($reader), new ControllerExtractor($reader), new BladeExtractor]))->scan($root, 'shop');
}

/** A registered route to `OrderController@index`, written in the app's `web.php` as well, so that the action is read. */
function routeToOrders(string $root): void
{
    file_put_contents("{$root}/routes/web.php", "\nRoute::get('home/orders', [\\App\\Http\\Controllers\\OrderController::class, 'index']);\n", FILE_APPEND);
    Route::get('home/orders', 'App\\Http\\Controllers\\OrderController@index');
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
    routeToOrders($root);

    $result = unregisteredScan(false, $root);
    $problem = unregisteredProblems($result, 'app/Http/Controllers/OrderController.php')[9];

    expect($problem)->toMatchArray(['code' => 'unresolved', 'severity' => 'low'])
        ->and($problem['message'])->toStartWith("route('panel.done') has no route in this run. The routes of routes/panel.php are not registered here");
});

it('says no condition and promises nothing for --host when it found none', function () {
    $root = unregisteredApp(['app/Providers/RouteServiceProvider.php' => unregisteredFixture(UNREGISTERED_PROVIDER, [UNREGISTERED_GUARDED => '$this->mapPanelRoutes();'])]);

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
    $root = unregisteredApp(['app/Providers/RouteServiceProvider.php' => unregisteredFixture(UNREGISTERED_PROVIDER, [UNREGISTERED_HOST => "config('shop.panel')"])]);

    $problem = unregisteredProblems(unregisteredScan(false, $root))[1];

    expect($problem['message'])->toContain("only when config('shop.panel') (app/Providers/RouteServiceProvider.php:15)")
        ->and($problem['fix'])->toStartWith('Check that condition')->not->toContain('--host');
});

it('takes the condition written inside the file when it holds every route', function () {
    $root = unregisteredApp([
        'app/Providers/RouteServiceProvider.php' => unregisteredFixture(UNREGISTERED_PROVIDER, [UNREGISTERED_GUARDED => '$this->mapPanelRoutes();']),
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

const UNREGISTERED_LOOP = "\nforeach (config('shop.reports') as \$key) {\n    Route::view(\"reports/{\$key}\", 'home');\n}\n";

const UNREGISTERED_GENERATED = 'This app registers routes from config key shop.reports (routes/web.php:8); the name may come from an entry that is missing in this environment.';

/** The fixture with its panel file guarded by `$condition` ('' for none), and a site that generates routes when asked. */
function unregisteredVariant(string $condition, bool $generating): string
{
    $replace = match ($condition) {
        '' => [UNREGISTERED_GUARDED => '$this->mapPanelRoutes();'],
        UNREGISTERED_HOST => [],
        default => [UNREGISTERED_HOST => $condition],
    };
    $files = [UNREGISTERED_PROVIDER => unregisteredFixture(UNREGISTERED_PROVIDER, $replace)];
    if ($generating) {
        $files['routes/web.php'] = unregisteredFixture('routes/web.php').UNREGISTERED_LOOP;
    }

    return unregisteredApp($files);
}

/** The sentence about the panel file, for a literal or a computed name. */
function unregisteredSentence(string $condition, bool $computed): string
{
    $when = $condition === '' ? '.' : ': '.($computed ? 'it loads' : 'they load')." only when {$condition} (app/Providers/RouteServiceProvider.php:15).";

    return $computed
        ? "The name is built by app code, so it may point to a route in routes/panel.php, which is not registered here{$when}"
        : "The routes of routes/panel.php are not registered here{$when}";
}

// `may_be_generated` stays first, high; the unregistered file must not be hidden behind it.
it('adds the unregistered file to a name that may be generated', function (string $condition, bool $fallback) {
    $result = unregisteredScan($fallback, unregisteredVariant($condition, true));
    $targets = unregisteredTargets($result);
    $problems = unregisteredProblems($result);
    // With the fallback on, the literal name is read from the code and is not missing.
    $lines = $fallback ? [2 => ['panel.reports.index', true]] : [1 => ['panel.orders.index', false], 2 => ['panel.reports.index', true]];

    foreach ($lines as $line => [$name, $computed]) {
        expect($targets["route:?:{$name}"])->toMatchArray(['reason' => 'may_be_generated', 'site' => ['file' => 'routes/web.php', 'line' => 8, 'kind' => 'config']])
            ->and($targets["route:?:{$name}"]['unregistered']['route_file'])->toBe('routes/panel.php')
            ->and($targets["route:?:{$name}"]['unregistered']['computed'] ?? false)->toBe($computed)
            ->and(array_key_exists('condition', $targets["route:?:{$name}"]['unregistered']))->toBe($condition !== '')
            ->and(array_key_exists('site', $targets["route:?:{$name}"]['unregistered']))->toBe($condition !== '')
            ->and($problems[$line])->toMatchArray([
                'code' => 'broken_link', 'severity' => 'high',
                'message' => '"'.($computed ? 'Reports' : 'Orders')."\" points to route('{$name}'), which has no route in this scan: the page fails to render. ".UNREGISTERED_GENERATED.' '.unregisteredSentence($condition, $computed),
            ]);
    }
    // Only the site applies to a prefix no unregistered file shares.
    expect($targets['route:?:admin.users.index'])->not->toHaveKey('unregistered')
        ->and($problems[3]['message'])->toEndWith(UNREGISTERED_GENERATED);
})->with([
    'host' => ["request()->getHost() === config('shop.panel_host')"],
    'config' => ["config('shop.panel')"],
    'no condition' => [''],
])->with(['fallback on' => [true], 'fallback off' => [false]]);

it('adds it to a name that is not behind a link too', function () {
    $root = unregisteredVariant("config('shop.panel')", true);
    file_put_contents("{$root}/app/Http/Controllers/OrderController.php", "<?php\n\nnamespace App\\Http\\Controllers;\n\nclass OrderController\n{\n    public function index()\n    {\n        return redirect()->route('panel.done');\n    }\n}\n");
    routeToOrders($root);

    $problem = unregisteredProblems(unregisteredScan(false, $root), 'app/Http/Controllers/OrderController.php')[9];

    expect($problem)->toMatchArray([
        'code' => 'unresolved', 'severity' => 'medium',
        'message' => "route('panel.done') has no route in this scan: it throws when this line runs. ".UNREGISTERED_GENERATED.' '.unregisteredSentence("config('shop.panel')", false),
    ]);
});

/** `admin.users.index` is registered; the unregistered panel file holds `admin.reports` only. */
function unregisteredAdmin(): string
{
    $links = ["route('admin.reports.daily')", "route('admin.users.indx')", "route('admin.other.page')", "adminRoute('reports.daily')", "adminRoute('users.indx')"];
    $root = unregisteredApp([
        'routes/panel.php' => "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::view('reports', 'home')->name('admin.reports');\n",
        'routes/web.php' => unregisteredFixture('routes/web.php')."\nRoute::view('admin/users', 'home')->name('admin.users.index');\nRoute::get('home/orders', [\\App\\Http\\Controllers\\OrderController::class, 'index']);\nRoute::get('home/order', [\\App\\Http\\Controllers\\OrderController::class, 'show']);\n",
        'app/helpers.php' => "<?php\n\nfunction adminRoute(string \$page): string\n{\n    return route('admin.'.\$page);\n}\n",
        'resources/views/home.blade.php' => implode('', array_map(static fn (string $link): string => "<a href=\"{{ {$link} }}\">Go</a>\n", $links)),
        'app/Http/Controllers/OrderController.php' => "<?php\n\nnamespace App\\Http\\Controllers;\n\nclass OrderController\n{\n    public function index()\n    {\n        return redirect()->route('admin.users.gone');\n    }\n\n    public function show()\n    {\n        return redirect()->route('admin.reports.gone');\n    }\n}\n",
    ]);
    Route::view('admin/users', 'home')->name('admin.users.index');
    Route::get('home/orders', 'App\\Http\\Controllers\\OrderController@index');
    Route::get('home/order', 'App\\Http\\Controllers\\OrderController@show');

    return $root;
}

it('lowers a name only when the unregistered file is strictly closer than a registered route', function (bool $fallback) {
    $result = unregisteredScan($fallback, unregisteredAdmin());
    $targets = unregisteredTargets($result);
    $problems = unregisteredProblems($result);
    $file = unregisteredSentence("request()->getHost() === config('shop.panel_host')", false);
    $built = unregisteredSentence("request()->getHost() === config('shop.panel_host')", true);
    $broken = static fn (string $name): string => "\"Go\" points to route('{$name}'), which does not exist: the page fails to render. ";

    // Two segments of the file's name against one of the registered route's.
    expect($targets['route:?:admin.reports.daily']['reason'])->toBe('group_not_registered')
        ->and($problems[1])->toMatchArray([
            'severity' => 'low',
            'message' => "\"Go\" points to route('admin.reports.daily'), which has no route in this run. {$file}",
        ])
        // A typo of a registered name stays high, keeps its suggestion and still says the file.
        ->and($targets['route:?:admin.users.indx'])->not->toHaveKey('reason')
        ->and($targets['route:?:admin.users.indx']['unregistered']['route_file'])->toBe('routes/panel.php')
        ->and($problems[2])->toMatchArray(['code' => 'broken_link', 'severity' => 'high', 'message' => $broken('admin.users.indx').$file])
        ->and($problems[2]['fix'])->toStartWith("Did you mean 'admin.users.index'?")
        // One segment each: a tie keeps the severity.
        ->and($targets['route:?:admin.other.page'])->not->toHaveKey('reason')
        ->and($problems[3])->toMatchArray(['severity' => 'high', 'message' => $broken('admin.other.page').$file]);

    // The fourth and fifth links ask for the same two names through a wrapper, and are reported as the literal ones are.
    expect($problems[4]['severity'])->toBe('low')->and($problems[5]['severity'])->toBe('high')->and($built)->not->toBe($file);

    $redirect = unregisteredProblems($result, 'app/Http/Controllers/OrderController.php');
    expect($redirect[9])->toMatchArray([
        'code' => 'unresolved', 'severity' => 'medium',
        'message' => "route('admin.users.gone') has no route with this name: it throws when this line runs. {$file}",
    ])
        ->and(array_keys($redirect))->toBe([9, 14])
        ->and($redirect[14])->toMatchArray(['code' => 'unresolved', 'severity' => 'low']);

    $graph = json_decode((new JsonWriter)->encode($result->graph, $result->metadata), true);
    if ((new ExecutableFinder)->find('node') !== null) {
        expect(viewerText($graph)['unresolved'])
            ->toContain("route('admin.users.indx') has no route with this name. {$file} Used in ")
            ->toContain("route('admin.reports.daily') has no route with this name. {$file} Used in ");
    }
})->with(['fallback on' => [true], 'fallback off' => [false]]);

it('keeps computed_no_route on a built name a registered route is as close to', function () {
    $root = unregisteredAdmin();
    file_put_contents("{$root}/resources/views/home.blade.php", "<a href=\"{{ adminRoute('users.indx') }}\">Go</a>\n<a href=\"{{ adminRoute('reports.daily') }}\">Go</a>\n");

    $result = unregisteredScan(false, $root);
    $targets = unregisteredTargets($result);
    $problems = unregisteredProblems($result);

    expect($targets['route:?:admin.users.indx'])->toMatchArray(['reason' => 'computed_no_route'])
        ->and($targets['route:?:admin.users.indx']['unregistered']['computed'])->toBeTrue()
        ->and($problems[1])->toMatchArray([
            'severity' => 'high',
            'message' => "\"Go\" points to route('admin.users.indx'), which does not exist: the page fails to render. ".unregisteredSentence("request()->getHost() === config('shop.panel_host')", true),
        ])
        ->and($targets['route:?:admin.reports.daily'])->toMatchArray(['reason' => 'group_not_registered', 'computed' => true])
        ->and($problems[2]['severity'])->toBe('low');
});

/**
 * `admin.users.index` is registered. The panel file holds `admin.reports`; `admin.users.export` is in it too, or in the
 * second unregistered file, `routes/api.php`.
 */
function unregisteredExact(bool $second, string $extra = ''): string
{
    $head = "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n";
    $export = "Route::view('export', 'home')->name('admin.users.export');\n";
    $root = unregisteredApp([
        'routes/web.php' => unregisteredFixture('routes/web.php')."\nRoute::view('admin/users', 'home')->name('admin.users.index');\nRoute::get('home/orders', [\\App\\Http\\Controllers\\OrderController::class, 'index']);\n".$extra,
        'routes/panel.php' => $head."Route::view('reports', 'home')->name('admin.reports');\n".($second ? '' : $export),
        'routes/api.php' => $head.($second ? $export : ''),
        'resources/views/home.blade.php' => "<a href=\"{{ route('admin.reports') }}\">Go</a>\n<a href=\"{{ route('admin.users.export') }}\">Go</a>\n<a href=\"{{ route('admin.users.indx') }}\">Go</a>\n",
        'app/Http/Controllers/OrderController.php' => "<?php\n\nnamespace App\\Http\\Controllers;\n\nclass OrderController\n{\n    public function index()\n    {\n        return redirect()->route('admin.users.export');\n    }\n}\n",
    ]);
    Route::view('admin/users', 'home')->name('admin.users.index');
    Route::get('home/orders', 'App\\Http\\Controllers\\OrderController@index');

    return $root;
}

// A registered `admin.*` route ties on segments; the file that holds the very name is closer than that.
it('is low for a name an unregistered file holds word for word', function () {
    $result = unregisteredScan(false, unregisteredExact(false));
    $targets = unregisteredTargets($result);
    $problems = unregisteredProblems($result);
    $file = unregisteredSentence("request()->getHost() === config('shop.panel_host')", false);

    foreach ([1 => 'admin.reports', 2 => 'admin.users.export'] as $line => $name) {
        expect($targets["route:?:{$name}"])->toMatchArray(['reason' => 'group_not_registered', 'route_file' => 'routes/panel.php'])
            ->and($problems[$line])->toMatchArray([
                'code' => 'broken_link', 'severity' => 'low',
                'message' => "\"Go\" points to route('{$name}'), which has no route in this run. {$file}",
            ])
            ->and($problems[$line]['fix'])->not->toContain('Define a route');
    }
    expect($problems[3])->toMatchArray(['severity' => 'high'])
        ->and($problems[3]['fix'])->toStartWith("Did you mean 'admin.users.index'?");
});

it('is low for such a name that is not behind a link', function () {
    $root = unregisteredExact(false);
    file_put_contents("{$root}/resources/views/home.blade.php", '');

    $problem = unregisteredProblems(unregisteredScan(false, $root), 'app/Http/Controllers/OrderController.php')[9];

    expect($problem)->toMatchArray([
        'code' => 'unresolved', 'severity' => 'low',
        'message' => "route('admin.users.export') has no route in this run. ".unregisteredSentence("request()->getHost() === config('shop.panel_host')", false),
    ])->and($problem['fix'])->not->toContain('Define a route');
});

it('names the file that holds the name, not one that only shares a prefix', function (bool $generating) {
    $targets = unregisteredTargets(unregisteredScan(false, unregisteredExact(true, $generating ? UNREGISTERED_LOOP : '')));
    $exact = $targets['route:?:admin.users.export'];

    expect($exact['reason'])->toBe($generating ? 'may_be_generated' : 'group_not_registered')
        ->and($generating ? $exact['unregistered']['route_file'] : $exact['route_file'])->toBe('routes/api.php');
})->with(['alone' => [false], 'with a generating site' => [true]]);

it('words the reason in the viewer as the doctor does', function (string $condition, bool $computed, bool $generating) {
    $result = unregisteredScan(false, unregisteredVariant($condition, $generating));
    $graph = json_decode((new JsonWriter)->encode($result->graph, $result->metadata), true);
    $message = unregisteredProblems($result)[$computed ? 2 : 1]['message'];
    // The sentence about the file, to the end of the message; what comes before it is the generating site's.
    $words = substr($message, strpos($message, $computed ? 'The name is built' : 'The routes of'));
    $name = $computed ? 'panel.reports.index' : 'panel.orders.index';
    $before = $generating ? '(routes/web.php:8); the name may come from an entry that is missing in this environment.' : "route('{$name}') has no route with this name.";

    expect($words)->toContain('routes/panel.php')
        ->and(viewerText($graph)['unresolved'])->toContain("{$before} {$words} Used in ");
})->with([
    'host' => ["request()->getHost() === config('shop.panel_host')"],
    'no condition' => [''],
])->with(['literal' => [false], 'computed' => [true]])->with(['alone' => [false], 'with a generating site' => [true]])
    ->skip(fn (): bool => (new ExecutableFinder)->find('node') === null, 'Node is not installed');
