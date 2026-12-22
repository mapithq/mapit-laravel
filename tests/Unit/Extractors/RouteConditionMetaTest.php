<?php

use Illuminate\Filesystem\Filesystem;
use Mapit\Extractors\RouteExtractor;
use Mapit\Graph\Graph;
use Mapit\Scanner;
use Mapit\Support\ProjectFiles;
use Mapit\Tests\Support\ExpectedGraph;

/*
 * `meta.condition`, `branch`, `condition_site`, `condition_kind`, `variants` and `variant_of` on routes read
 * under a condition (ADR 0034, amendment). Mapit records the condition; it never evaluates it, so every
 * branch is still read. Invented apps only: the `shop-panel` fixture and small temporary apps.
 */

const CONDITION_FIXTURE = __DIR__.'/../../Fixtures/apps/shop-panel';

function conditionScan(string $root): Graph
{
    $graph = new Graph;
    (new RouteExtractor)->extract(ProjectFiles::for($root), $graph);

    return $graph;
}

/** @param  array<string, string>  $files  path => contents */
function conditionScanTemp(array $files): Graph
{
    $root = sys_get_temp_dir().'/mapit-cond-'.uniqid();
    foreach ($files as $path => $contents) {
        @mkdir(dirname("{$root}/{$path}"), 0777, true);
        file_put_contents("{$root}/{$path}", $contents);
    }

    try {
        return conditionScan($root);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
}

/** @return list<string> */
function conditionRouteIds(Graph $graph): array
{
    $ids = array_values(array_filter(ExpectedGraph::actualNodeIds($graph, 'route'), static fn (string $id): bool => ! str_starts_with($id, 'route:?:')));
    sort($ids, SORT_STRING);

    return $ids;
}

function conditionProvider(string $routes): string
{
    return <<<PHP
    <?php

    namespace App\Providers;

    use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
    use Illuminate\Support\Facades\Route;

    class RouteServiceProvider extends ServiceProvider
    {
        public function boot(): void
        {
            \$this->routes(function () {
    {$routes}
            });
        }
    }
    PHP;
}

function conditionRouteFile(string ...$lines): string
{
    return "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n".implode("\n", $lines)."\n";
}

it('marks the routes of a file loaded under a request-host condition with its if, branch, site and kind', function () {
    $graph = conditionScan(CONDITION_FIXTURE);

    expect(conditionRouteIds($graph))->toBe(['route:GET:/', 'route:GET:/cart', 'route:GET:/dashboard', 'route:GET:/orders']);

    $condition = "request()->getHost() === config('shop.panel_host')";
    foreach (['route:GET:/dashboard' => 'if', 'route:GET:/orders' => 'if', 'route:GET:/' => 'else', 'route:GET:/cart' => 'else'] as $id => $branch) {
        $meta = $graph->node($id)->meta;
        expect($meta['condition'])->toBe($condition)
            ->and($meta['branch'])->toBe($branch)
            ->and($meta['condition_kind'])->toBe('request_host')
            // The `if` that guards the file, not the route call inside the file.
            ->and($meta['condition_site'])->toBe(['file' => 'app/Providers/RouteServiceProvider.php', 'line' => 13])
            ->and($meta)->not->toHaveKey('variants');
    }
    expect($graph->node('route:GET:/dashboard')->file)->toBe('routes/panel.php');
});

it('marks no route read in the plain context', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                Route::middleware('web')->group(base_path('routes/web.php'));
        PHP),
        'routes/web.php' => conditionRouteFile("Route::view('/login', 'login');"),
    ]);

    $meta = $graph->node('route:GET:/login')->meta;
    foreach (['condition', 'branch', 'condition_site', 'condition_kind', 'variants', 'variant_of'] as $key) {
        expect($meta)->not->toHaveKey($key);
    }
});

it('reads every branch of conditions it cannot decide and never skips one', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                if (true) {
                    Route::group(['prefix' => 'a'], base_path('routes/a.php'));
                }
                if (config('shop.legacy')) {
                    Route::prefix('b')->group(base_path('routes/b.php'));
                } elseif (app()->environment('local')) {
                    Route::prefix('c')->group(base_path('routes/c.php'));
                } else {
                    Route::prefix('d')->group(base_path('routes/d.php'));
                }
                if (env('SHOP_BETA')) {
                    Route::prefix('e')->group(base_path('routes/e.php'));
                }
        PHP),
        'routes/a.php' => conditionRouteFile("Route::view('/x', 'x')->name('x');"),
        'routes/b.php' => conditionRouteFile("Route::view('/x', 'x')->name('x');"),
        'routes/c.php' => conditionRouteFile("Route::view('/x', 'x')->name('x');"),
        'routes/d.php' => conditionRouteFile("Route::view('/x', 'x')->name('x');"),
        'routes/e.php' => conditionRouteFile("Route::view('/x', 'x')->name('x');"),
    ]);

    expect(conditionRouteIds($graph))->toBe(['route:GET:/a/x', 'route:GET:/b/x', 'route:GET:/c/x', 'route:GET:/d/x', 'route:GET:/e/x']);

    $expected = [
        '/a/x' => ['true', 'if', 'other'],
        '/b/x' => ["config('shop.legacy')", 'if', 'env_config'],
        '/c/x' => ["app()->environment('local')", 'elseif', 'env_config'],
        // `else` carries the condition of its `if`, the one that was false.
        '/d/x' => ["config('shop.legacy')", 'else', 'env_config'],
        '/e/x' => ["env('SHOP_BETA')", 'if', 'env_config'],
    ];
    foreach ($expected as $uri => [$condition, $branch, $kind]) {
        $meta = $graph->node("route:GET:{$uri}")->meta;
        expect([$meta['condition'], $meta['branch'], $meta['condition_kind']])->toBe([$condition, $branch, $kind]);
    }

    // Five files, five definitions: no variants.
    expect($graph->node('route:GET:/a/x')->meta)->not->toHaveKey('variants');
});

it('joins nested conditions with && and keeps three at most', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                if (config('a')) {
                    if (request()->getHost() === 'x.test') {
                        Route::prefix('two')->group(base_path('routes/two.php'));
                        if (config('c')) {
                            if (config('d')) {
                                Route::prefix('four')->group(base_path('routes/four.php'));
                            }
                        }
                    }
                }
        PHP),
        'routes/two.php' => conditionRouteFile("Route::view('/x', 'x');"),
        'routes/four.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    $two = $graph->node('route:GET:/two/x')->meta;
    expect($two['condition'])->toBe("config('a') && request()->getHost() === 'x.test'")
        ->and($two['condition_kind'])->toBe('request_host')
        ->and($two['condition_site']['line'])->toBe(13);

    $four = $graph->node('route:GET:/four/x')->meta;
    expect($four['condition'])->toBe("config('a') && request()->getHost() === 'x.test' && config('c')")
        ->and($four['condition_kind'])->toBe('request_host');
});

it('marks the chains of a variable an if assigns again, with the first one after the if', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                $beta = Route::prefix('plain');
                if (config('shop.beta')) {
                    $beta = Route::prefix('beta');
                }
                $beta->group(base_path('routes/beta.php'));
        PHP),
        'routes/beta.php' => conditionRouteFile("Route::view('/faq', 'beta.faq')->name('beta.faq');"),
    ]);

    expect(conditionRouteIds($graph))->toBe(['route:GET:/beta/faq', 'route:GET:/plain/faq']);
    $beta = $graph->node('route:GET:/beta/faq')->meta;
    $plain = $graph->node('route:GET:/plain/faq')->meta;
    expect([$beta['condition'], $beta['branch']])->toBe(["config('shop.beta')", 'if'])
        ->and([$plain['condition'], $plain['branch']])->toBe(["config('shop.beta')", 'after-if'])
        ->and($beta['condition_site']['line'])->toBe(14)
        // One definition read twice: both are variants of the one read first, ids unchanged.
        ->and([$beta['variants'], $plain['variants']])->toBe([2, 2])
        ->and($beta['variant_of'])->toBe($plain['variant_of'])
        ->and(in_array($beta['variant_of'], ['route:GET:/beta/faq', 'route:GET:/plain/faq'], true))->toBeTrue();
});

it('marks a route read in a loop and in a ternary', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                foreach (['en', 'fr'] as $locale) {
                    Route::prefix($locale)->group(base_path('routes/locale.php'));
                }
                config('shop.beta') ? $this->mapBeta() : Route::prefix('live')->group(base_path('routes/live.php'));
        PHP),
        'routes/locale.php' => conditionRouteFile("Route::view('/home', 'home');"),
        'routes/live.php' => conditionRouteFile("Route::view('/home', 'home');"),
    ]);

    $loop = $graph->node('route:GET:/{?}/home')->meta;
    expect($loop['branch'])->toBe('loop')->and($loop['condition'])->toBe("foreach (['en', 'fr'] as ...)")
        ->and($loop['condition_kind'])->toBe('other');

    $live = $graph->node('route:GET:/live/home')->meta;
    expect([$live['condition'], $live['branch']])->toBe(["config('shop.beta')", 'else']);
});

it('marks a route read plain and under a condition as plain', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                if (config('shop.beta')) {
                    Route::group([], base_path('routes/web.php'));
                }
                Route::group([], base_path('routes/web.php'));
        PHP),
        'routes/web.php' => conditionRouteFile("Route::view('/login', 'login');"),
    ]);

    expect($graph->node('route:GET:/login')->meta)->not->toHaveKey('condition');
});

it('marks the routes of a file loaded under a condition in withRouting(then:)', function () {
    $graph = conditionScanTemp([
        'bootstrap/app.php' => <<<'PHP'
        <?php

        use Illuminate\Foundation\Application;
        use Illuminate\Support\Facades\Route;

        return Application::configure(basePath: dirname(__DIR__))
            ->withRouting(web: __DIR__.'/../routes/web.php', then: function () {
                if (! app()->runningInConsole()) {
                    Route::prefix('panel')->group(base_path('routes/panel.php'));
                }
            })
            ->create();
        PHP,
        'routes/web.php' => conditionRouteFile("Route::view('/login', 'login');"),
        'routes/panel.php' => conditionRouteFile("Route::view('/home', 'panel.home');"),
    ]);

    $panel = $graph->node('route:GET:/panel/home')->meta;
    expect($panel['condition'])->toBe('! app()->runningInConsole()')
        ->and($panel['branch'])->toBe('if')
        ->and($panel['condition_kind'])->toBe('console')
        ->and($panel['condition_site'])->toBe(['file' => 'bootstrap/app.php', 'line' => 8])
        ->and($graph->node('route:GET:/login')->meta)->not->toHaveKey('condition');
});

it('follows a helper function one level to tell what a condition asks about', function () {
    $helpers = <<<'PHP'
    <?php

    function is_panel_host(): bool
    {
        return $_SERVER['HTTP_HOST'] === env('SHOP_PANEL_HOST');
    }

    function is_long_helper(): bool
    {
        $host = $_SERVER['HTTP_HOST'];

        return $host === 'panel.shop.test';
    }
    PHP;
    $graph = conditionScanTemp([
        'composer.json' => '{"autoload": {"files": ["app/helpers.php"]}}',
        'app/helpers.php' => $helpers,
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                if (is_panel_host()) {
                    Route::prefix('one')->group(base_path('routes/one.php'));
                }
                if (is_long_helper()) {
                    Route::prefix('two')->group(base_path('routes/two.php'));
                }
        PHP),
        'routes/one.php' => conditionRouteFile("Route::view('/x', 'x');"),
        'routes/two.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    expect($graph->node('route:GET:/one/x')->meta['condition_kind'])->toBe('request_host')
        ->and($graph->node('route:GET:/two/x')->meta['condition_kind'])->toBe('other');
});

it('gives the edges of a name that reaches variants of one definition the variant count, still inferred', function () {
    $result = Scanner::staticOnly()->scan(__DIR__.'/../../Fixtures/apps/route-provider');
    $edges = collect($result->graph->edges())
        ->where('type.value', 'navigates_to')
        ->where('from', 'ui_element:login:link:GET:beta.faq');

    expect($edges)->toHaveCount(2)
        ->and($edges->pluck('meta.variants')->unique()->all())->toBe([2])
        ->and($edges->pluck('confidence.value')->unique()->all())->toBe(['inferred']);

    $faq = $result->graph->node('route:GET:/{locale}/beta/faq')->meta;
    expect($faq['condition'])->toBe("config('shop.beta')")->and($faq['variants'])->toBe(2);
});
