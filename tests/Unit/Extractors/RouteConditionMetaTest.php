<?php

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;
use Mapit\Extractors\RouteExtractor;
use Mapit\Graph\Graph;
use Mapit\Routes\RuntimeRouteReader;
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
        // An `else` is the condition false, written so.
        expect($meta['condition'])->toBe($branch === 'else' ? "! ({$condition})" : $condition)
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
        // `else` is the condition of its `if` false, written so.
        '/d/x' => ["! (config('shop.legacy'))", 'else', 'env_config'],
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
        ->and([$plain['condition'], $plain['branch']])->toBe(["! (config('shop.beta'))", 'after-if'])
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
                config('shop.beta') ? Route::prefix('beta')->group(base_path('routes/live.php')) : Route::prefix('live')->group(base_path('routes/live.php'));
        PHP),
        'routes/locale.php' => conditionRouteFile("Route::view('/home', 'home');"),
        'routes/live.php' => conditionRouteFile("Route::view('/home', 'home');"),
    ]);

    $loop = $graph->node('route:GET:/{?}/home')->meta;
    expect($loop['branch'])->toBe('loop')->and($loop['condition'])->toBe("foreach (['en', 'fr'] as ...)")
        ->and($loop['condition_kind'])->toBe('other');

    $live = $graph->node('route:GET:/live/home')->meta;
    expect([$live['condition'], $live['branch']])->toBe(["! (config('shop.beta'))", 'else']);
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
    expect($faq['condition'])->toBe("! (config('shop.beta'))")->and($faq['branch'])->toBe('after-if')->and($faq['variants'])->toBe(2);
});

it('reads both sides of a ternary that picks a mapper, which a plain call never reads', function () {
    $files = [
        'app/Providers/RouteServiceProvider.php' => <<<'PHP'
        <?php

        namespace App\Providers;

        use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
        use Illuminate\Support\Facades\Route;

        class RouteServiceProvider extends ServiceProvider
        {
            public function boot(): void
            {
                $this->routes(function () {
                    app()->isLocal() ? $this->mapDev() : $this->mapProd();
                });
            }

            protected function mapDev(): void
            {
                Route::group([], base_path('routes/dev.php'));
            }

            protected function mapProd(): void
            {
                Route::group([], base_path('routes/prod.php'));
            }
        }
        PHP,
        'routes/dev.php' => conditionRouteFile("Route::view('/dev', 'dev');"),
        'routes/prod.php' => conditionRouteFile("Route::view('/home', 'home');"),
        // The convention is replaced, because the provider has route calls.
        'routes/web.php' => conditionRouteFile("Route::view('/ignored', 'x');"),
    ];
    $graph = conditionScanTemp($files);

    expect(conditionRouteIds($graph))->toBe(['route:GET:/dev', 'route:GET:/home'])
        ->and($graph->node('route:GET:/dev')->meta['condition'])->toBe('app()->isLocal()')
        ->and($graph->node('route:GET:/home')->meta['condition'])->toBe('! (app()->isLocal())')
        ->and($graph->node('route:GET:/home')->meta['branch'])->toBe('else');
});

it('treats a file loaded under an if and its else as loaded whatever the condition says', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                if (config('shop.beta')) {
                    Route::prefix('shop')->group(base_path('routes/shared.php'));
                } else {
                    Route::prefix('shop')->group(base_path('routes/shared.php'));
                }
                if (config('shop.a')) {
                    Route::prefix('x')->group(base_path('routes/shared.php'));
                } elseif (config('shop.b')) {
                    Route::prefix('x')->group(base_path('routes/other.php'));
                } else {
                    Route::prefix('x')->group(base_path('routes/shared.php'));
                }
                if (config('outer')) {
                    if (config('inner')) {
                        Route::prefix('n')->group(base_path('routes/shared.php'));
                    } else {
                        Route::prefix('n')->group(base_path('routes/shared.php'));
                    }
                }
        PHP),
        'routes/shared.php' => conditionRouteFile("Route::view('/p', 'p');"),
        'routes/other.php' => conditionRouteFile("Route::view('/o', 'o');"),
    ]);

    // Both branches of one `if`/`else`: plain.
    expect($graph->node('route:GET:/shop/p')->meta)->not->toHaveKey('condition');
    // An `elseif` may run instead: still conditional.
    expect($graph->node('route:GET:/x/p')->meta['condition'])->toBe("config('shop.a')");
    // Nested: only the inner condition drops.
    expect($graph->node('route:GET:/n/p')->meta['condition'])->toBe("config('outer')")
        ->and($graph->node('route:GET:/n/p')->meta['branch'])->toBe('if');
});

it('does not call two routes written on one line variants', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                Route::middleware('web')->group(base_path('routes/web.php'));
        PHP),
        'routes/web.php' => conditionRouteFile("Route::view('/a', 'a'); Route::view('/b', 'b');"),
    ]);

    expect($graph->node('route:GET:/a')->meta)->not->toHaveKey('variants')
        ->and($graph->node('route:GET:/b')->meta)->not->toHaveKey('variants');

    $both = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                $g = Route::prefix('one');
                if (config('x')) {
                    $g = Route::prefix('two');
                }
                $g->group(base_path('routes/web.php'));
        PHP),
        'routes/web.php' => conditionRouteFile("Route::view('/a', 'a'); Route::view('/b', 'b');"),
    ]);
    expect($both->node('route:GET:/one/a')->meta['variants'])->toBe(2)
        ->and($both->node('route:GET:/two/b')->meta['variants'])->toBe(2)
        ->and($both->node('route:GET:/one/a')->meta['variant_of'])->not->toBe($both->node('route:GET:/one/b')->meta['variant_of']);
});

it('gives a booted route the condition of the static route it matches by id', function () {
    Route::view('/dashboard', 'panel.dashboard')->name('panel.dashboard');
    Route::view('/cart', 'storefront.cart')->name('storefront.cart');
    Route::view('/elsewhere', 'x')->name('elsewhere');

    $graph = new Graph;
    (new RouteExtractor(new RuntimeRouteReader(app()->make('router'), CONDITION_FIXTURE)))->extract(ProjectFiles::for(CONDITION_FIXTURE), $graph);

    $dashboard = $graph->node('route:GET:/dashboard')->meta;
    expect($dashboard['condition'])->toBe("request()->getHost() === config('shop.panel_host')")
        ->and($dashboard['branch'])->toBe('if')
        ->and($dashboard['condition_kind'])->toBe('request_host')
        ->and($dashboard['condition_site'])->toBe(['file' => 'app/Providers/RouteServiceProvider.php', 'line' => 13])
        ->and($graph->node('route:GET:/cart')->meta['branch'])->toBe('else')
        ->and($graph->node('route:GET:/cart')->meta['condition'])->toStartWith('! (');
    // A route the static reader never read has no condition.
    expect($graph->node('route:GET:/elsewhere')?->meta ?? [])->not->toHaveKey('condition');
});

it('marks the nodes and the edges of one definition by the same rule, whatever its last URI segment', function () {
    $root = sys_get_temp_dir().'/mapit-cond-'.uniqid();
    $files = [
        'composer.json' => '{"autoload": {"psr-4": {"App\\\\": "app/"}}}',
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                $g = Route::prefix('one');
                if (config('x')) {
                    $g = Route::prefix('two');
                }
                $g->group(base_path('routes/web.php'));
        PHP),
        'routes/web.php' => conditionRouteFile("Route::view('/', 'home')->name('home'); Route::view('/a', 'a'); Route::view('/b', 'b');"),
        'resources/views/nav.blade.php' => "<a href=\"{{ route('home') }}\">Home</a>\n",
    ];
    foreach ($files as $path => $contents) {
        @mkdir(dirname("{$root}/{$path}"), 0777, true);
        file_put_contents("{$root}/{$path}", $contents);
    }

    try {
        $graph = Scanner::staticOnly()->scan($root)->graph;
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }

    // `/` has no last segment to tell the variants apart, and still they are two; `/a` and `/b` share a line, and are not one.
    expect($graph->node('route:GET:/one')->meta['variants'])->toBe(2)
        ->and($graph->node('route:GET:/two')->meta['variant_of'])->toBe($graph->node('route:GET:/one')->meta['variant_of'])
        ->and($graph->node('route:GET:/one/a')->meta['variants'])->toBe(2)
        ->and($graph->node('route:GET:/one/a')->meta['variant_of'])->not->toBe($graph->node('route:GET:/one/b')->meta['variant_of']);

    $edges = collect($graph->edges())->where('type.value', 'navigates_to')->where('meta.resolved_by', 'name');
    expect($edges->pluck('to')->sort()->values()->all())->toBe(['route:GET:/one', 'route:GET:/two'])
        ->and($edges->pluck('meta.variants')->unique()->all())->toBe([2])
        ->and($edges->pluck('confidence.value')->unique()->all())->toBe(['inferred']);
});

it('treats a file loaded under every arm of an if, elseif and else as loaded whatever the conditions say', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                if (config('a')) {
                    Route::prefix('all')->group(base_path('routes/shared.php'));
                } elseif (config('b')) {
                    Route::prefix('all')->group(base_path('routes/shared.php'));
                } else {
                    Route::prefix('all')->group(base_path('routes/shared.php'));
                }
                if (config('a')) {
                    Route::prefix('some')->group(base_path('routes/shared.php'));
                } elseif (config('b')) {
                    Route::prefix('some')->group(base_path('routes/shared.php'));
                } elseif (config('c')) {
                    Route::prefix('some')->group(base_path('routes/shared.php'));
                } else {
                    Route::prefix('some')->group(base_path('routes/shared.php'));
                }
                if (config('a')) {
                    Route::prefix('two')->group(base_path('routes/shared.php'));
                } elseif (config('b')) {
                    Route::prefix('two')->group(base_path('routes/shared.php'));
                }
        PHP),
        'routes/shared.php' => conditionRouteFile("Route::view('/p', 'p');"),
    ]);

    expect($graph->node('route:GET:/all/p')->meta)->not->toHaveKey('condition')
        // Every arm of the second chain is read too, so it is plain as well.
        ->and($graph->node('route:GET:/some/p')->meta)->not->toHaveKey('condition')
        // No `else`: nothing may run.
        ->and($graph->node('route:GET:/two/p')->meta['condition'])->toBe("config('a')");
});

it('writes a chain held before a loop as after-loop, not as the negation of a loop header', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                $g = Route::prefix('plain');
                foreach (['en'] as $locale) {
                    $g = Route::prefix('loop');
                }
                $g->group(base_path('routes/web.php'));
        PHP),
        'routes/web.php' => conditionRouteFile("Route::view('/p', 'p');"),
    ]);

    $plain = $graph->node('route:GET:/plain/p')->meta;
    expect($plain['branch'])->toBe('after-loop')->and($plain['condition'])->toBe("foreach (['en'] as ...)")
        ->and($graph->node('route:GET:/loop/p')->meta['branch'])->toBe('loop');
});

/** A provider whose routes closure calls `$this->mapShopRoutes()` under `$outer`; the mapper body is `$mapper`. */
function conditionMapperProvider(string $outer, string $mapper): string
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
                if ({$outer}) {
                    \$this->mapShopRoutes();
                }
            });
        }

        protected function mapShopRoutes(): void
        {
    {$mapper}
        }
    }
    PHP;
}

it('drops the variant of a held chain that needs a condition and its negation at once', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider('shop_enabled()', <<<'PHP'
                $r = Route::middleware('web')->prefix('shop');
                if (shop_enabled()) {
                    $r = Route::domain('shop.test')->prefix('s');
                }
                $r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // `shop_enabled() && ! (shop_enabled())` never holds: the prefix-only chain is not a route.
    expect(conditionRouteIds($graph))->toBe(['route:GET:shop.test/s/x'])
        ->and($graph->node('route:GET:shop.test/s/x')->meta['condition'])->toBe('shop_enabled() && shop_enabled()')
        ->and($graph->node('route:GET:shop.test/s/x')->meta['branch'])->toBe('if');
});

it('writes the chain held under an outer condition as the outer condition and the negated inner one', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider('config(\'a\')', <<<'PHP'
                $r = Route::prefix('p');
                if (config('b')) {
                    $r = Route::prefix('q');
                }
                $r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    $p = $graph->node('route:GET:/p/x')->meta;
    $q = $graph->node('route:GET:/q/x')->meta;
    // Both sides of an ordinary if/else stay, each under the outer condition.
    expect(conditionRouteIds($graph))->toBe(['route:GET:/p/x', 'route:GET:/q/x'])
        ->and([$p['condition'], $p['branch']])->toBe(["config('a') && ! (config('b'))", 'after-if'])
        ->and([$q['condition'], $q['branch']])->toBe(["config('a') && config('b')", 'if']);
});

it('keeps both chains when the repeated condition is a call that may give another answer the second time', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider('random_int(0, 1)', <<<'PHP'
                $r = Route::prefix('p');
                if (random_int(0, 1)) {
                    $r = Route::prefix('q');
                }
                $r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // Same text twice, but `random_int()` is not one answer: the negation can hold with the outer condition.
    expect(conditionRouteIds($graph))->toBe(['route:GET:/p/x', 'route:GET:/q/x'])
        ->and($graph->node('route:GET:/p/x')->meta['condition'])->toBe('random_int(0, 1) && ! (random_int(0, 1))');
});

it('drops the else of an if nested in the same condition, and keeps it for a changing call', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                if (config('a')) {
                    if (config('a')) {
                        Route::prefix('one')->group(base_path('routes/shop.php'));
                    } else {
                        Route::prefix('two')->group(base_path('routes/shop.php'));
                    }
                }
                if (random_int(0, 1)) {
                    if (random_int(0, 1)) {
                        Route::prefix('three')->group(base_path('routes/shop.php'));
                    } else {
                        Route::prefix('four')->group(base_path('routes/shop.php'));
                    }
                }
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    expect(conditionRouteIds($graph))->toBe(['route:GET:/four/x', 'route:GET:/one/x', 'route:GET:/three/x']);
});

it('keeps the file of the else arm when an arm assigned the variable', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                $r = Route::prefix('p');
                if (config('a')) {
                    if (config('c')) {
                        $r = Route::prefix('q');
                    }
                    $r->group(base_path('routes/a.php'));
                } else {
                    $r->group(base_path('routes/b.php'));
                }
        PHP),
        'routes/a.php' => conditionRouteFile("Route::view('/a', 'a');"),
        'routes/b.php' => conditionRouteFile("Route::view('/b', 'b');"),
    ]);

    // The `else` arm sees `$r` as it was before the `if`, not as the first arm left it.
    expect(conditionRouteIds($graph))->toBe(['route:GET:/p/a', 'route:GET:/p/b', 'route:GET:/q/a'])
        ->and($graph->node('route:GET:/p/b')->meta['condition'])->toBe("! (config('a'))");
});

it('keeps both sides of a nested condition that is not one answer', function (string $body, array $extra, array $expected) {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider($body),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
        ...$extra,
    ]);

    expect(conditionRouteIds($graph))->toBe($expected);
})->with([
    'a variable reassigned between nested ifs' => [<<<'PHP'
            $f = true;
            if ($f) {
                $f = false;
                if ($f) {
                    Route::prefix('one')->group(base_path('routes/shop.php'));
                } else {
                    Route::prefix('two')->group(base_path('routes/shop.php'));
                }
            }
    PHP, [], ['route:GET:/one/x', 'route:GET:/two/x']],
    'a variable reused by nested loops' => [<<<'PHP'
            foreach (['en'] as $l) {
                if ($l) {
                    foreach (['fr'] as $l) {
                        if ($l) {
                            Route::prefix('one')->group(base_path('routes/shop.php'));
                        } else {
                            Route::prefix('two')->group(base_path('routes/shop.php'));
                        }
                    }
                }
            }
    PHP, [], ['route:GET:/one/x', 'route:GET:/two/x']],
    'a call that consumes what it reads' => [<<<'PHP'
            if (session()->pull('flag')) {
                if (session()->pull('flag')) {
                    Route::prefix('one')->group(base_path('routes/shop.php'));
                } else {
                    Route::prefix('two')->group(base_path('routes/shop.php'));
                }
            }
    PHP, [], ['route:GET:/one/x', 'route:GET:/two/x']],
    'an increment' => [<<<'PHP'
            $i = 0;
            if ($i++) {
                if ($i++) {
                    Route::prefix('one')->group(base_path('routes/shop.php'));
                } else {
                    Route::prefix('two')->group(base_path('routes/shop.php'));
                }
            }
    PHP, [], ['route:GET:/one/x', 'route:GET:/two/x']],
    'a closure with its own variable' => [<<<'PHP'
            $on = true;
            if ($on) {
                Route::group([], function () {
                    $on = false;
                    if ($on) {
                        Route::prefix('one')->group(base_path('routes/shop.php'));
                    } else {
                        Route::prefix('two')->group(base_path('routes/shop.php'));
                    }
                });
            }
    PHP, [], ['route:GET:/one/x', 'route:GET:/two/x']],
    'a route file that reuses the name of a provider variable' => [<<<'PHP'
            $on = true;
            if ($on) {
                Route::prefix('p')->group(base_path('routes/own.php'));
            }
    PHP, ['routes/own.php' => conditionRouteFile('$on = false;', "if (\$on) { Route::view('/one', 'x'); } else { Route::view('/two', 'x'); }")], ['route:GET:/p/one', 'route:GET:/p/two']],
    'a call that changes' => [<<<'PHP'
            if (now()) {
                if (now()) {
                    Route::prefix('one')->group(base_path('routes/shop.php'));
                } else {
                    Route::prefix('two')->group(base_path('routes/shop.php'));
                }
            }
    PHP, [], ['route:GET:/one/x', 'route:GET:/two/x']],
]);

it('keeps the else of a mapper whose parameter shadows an outer variable', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => <<<'PHP'
        <?php

        namespace App\Providers;

        use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
        use Illuminate\Support\Facades\Route;

        class RouteServiceProvider extends ServiceProvider
        {
            public function boot(): void
            {
                $this->routes(function () {
                    $on = true;
                    if ($on) {
                        $this->mapShopRoutes(false);
                    }
                });
            }

            protected function mapShopRoutes(bool $on): void
            {
                if ($on) {
                    Route::prefix('one')->group(base_path('routes/shop.php'));
                } else {
                    Route::prefix('two')->group(base_path('routes/shop.php'));
                }
            }
        }
        PHP,
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    expect(conditionRouteIds($graph))->toBe(['route:GET:/one/x', 'route:GET:/two/x']);
});

it('drops a nested contradiction of the one-answer forms and keeps the rest', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                if (config('a')) {
                    if (! config('a')) {
                        Route::prefix('neg')->group(base_path('routes/shop.php'));
                    }
                }
                if (config('mode') === 'live') {
                    if (config('mode') !== 'live') {
                        Route::prefix('cmp')->group(base_path('routes/shop.php'));
                    }
                    if (config('mode') === 'beta') {
                        Route::prefix('other')->group(base_path('routes/shop.php'));
                    }
                }
                if (app()->environment('local')) {
                    if (! app()->environment('local')) {
                        Route::prefix('env')->group(base_path('routes/shop.php'));
                    }
                }
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // `neg`, `cmp` and `env` need a condition and its negation; `other` is a different comparison.
    expect(conditionRouteIds($graph))->toBe(['route:GET:/other/x']);
});

it('compares the whole condition, not the text it is shortened to for display', function () {
    $long = str_repeat('k', 210);
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<PHP
                if (config('{$long}1')) {
                    if (config('{$long}2')) {
                        Route::prefix('one')->group(base_path('routes/shop.php'));
                    } else {
                        Route::prefix('two')->group(base_path('routes/shop.php'));
                    }
                }
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // The two keys differ only after the 200th character: they are two conditions.
    expect(conditionRouteIds($graph))->toBe(['route:GET:/one/x', 'route:GET:/two/x']);
});

it('keeps a chain held under another condition when an if on the same line assigns the variable again', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                if (config('a')) { $r = Route::prefix('p'); } if (config('b')) { if (config('c')) { $r = Route::prefix('q'); } }
                $r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // Same file, line and branch, another condition: the chain of the first `if` is not the one held before the second.
    $p = $graph->node('route:GET:/p/x')->meta;
    expect($p['condition'])->toBe("config('a')")->and($p['branch'])->toBe('if')
        ->and($graph->node('route:GET:/q/x')->meta['condition'])->toBe("config('b') && config('c')");
});
