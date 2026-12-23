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

/** @return array<string, array{0: ?string, 1: ?string}> id => [condition, branch] */
function conditionOf(Graph $graph): array
{
    $out = [];
    foreach (conditionRouteIds($graph) as $id) {
        $meta = $graph->node($id)->meta;
        $out[$id] = [$meta['condition'] ?? null, $meta['branch'] ?? null];
    }

    return $out;
}

it('states the negation of an inner condition for a chain held under an outer one, and lists every route', function () {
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

    // The prefix-only chain runs when the inner condition is false, with the outer one true. That the two cannot
    // both hold is not decided: the map shows the code as it is, so the route stays.
    expect(conditionOf($graph))->toBe([
        'route:GET:/shop/x' => ['shop_enabled() && ! (shop_enabled())', 'after-if'],
        'route:GET:shop.test/s/x' => ['shop_enabled() && shop_enabled()', 'if'],
    ]);
});

it('writes the chain held under an outer condition as the outer condition and the negated inner one', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider("config('a')", <<<'PHP'
                $r = Route::prefix('p');
                if (config('b')) {
                    $r = Route::prefix('q');
                }
                $r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    expect(conditionOf($graph))->toBe([
        'route:GET:/p/x' => ["config('a') && ! (config('b'))", 'after-if'],
        'route:GET:/q/x' => ["config('a') && config('b')", 'if'],
    ]);
});

it('keeps the condition main records when the assignment is not directly in the arm of the last condition', function (string $assign) {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider("config('a')", <<<PHP
                \$r = Route::prefix('p');
                if (config('b')) {
        {$assign}
                }
                \$r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // The chain before the `if` runs when `b` is false, or when the inner statement is not reached: no negation is claimed.
    $conditions = conditionOf($graph);
    expect(array_keys($conditions))->toBe(['route:GET:/p/x', 'route:GET:/q/x'])
        ->and($conditions['route:GET:/p/x'])->toBe(["config('a')", 'if']);
})->with([
    'inside a further if' => ["        if (config('c')) {\n            \$r = Route::prefix('q');\n        }"],
    'inside a switch' => ["        switch (\$mode) {\n            case 1:\n                \$r = Route::prefix('q');\n        }"],
    'inside a try' => ["        try {\n            \$r = Route::prefix('q');\n        } catch (\\Throwable \$e) {\n        }"],
    'inside a switch that holds an if' => ["        switch (\$mode) {\n            case 1:\n                if (config('c')) {\n                    \$r = Route::prefix('q');\n                }\n        }"],
]);

it('lists both sides of a condition that is repeated, and the else arm of an if that reassigned a variable', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionProvider(<<<'PHP'
                if (config('a')) {
                    if (config('a')) {
                        Route::prefix('one')->group(base_path('routes/shop.php'));
                    } else {
                        Route::prefix('two')->group(base_path('routes/shop.php'));
                    }
                }
                $r = Route::prefix('p');
                if (config('b')) {
                    $r = Route::prefix('q');
                    $r->group(base_path('routes/a.php'));
                } else {
                    $r->group(base_path('routes/b.php'));
                }
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
        'routes/a.php' => conditionRouteFile("Route::view('/a', 'a');"),
        'routes/b.php' => conditionRouteFile("Route::view('/b', 'b');"),
    ]);

    // `two` needs `config('a') && ! (config('a'))`: still listed, with the condition it was read under.
    expect(conditionOf($graph)['route:GET:/two/x'])->toBe(["config('a') && ! (config('a'))", 'else'])
        ->and(array_keys(conditionOf($graph)))->toContain('route:GET:/one/x', 'route:GET:/p/b', 'route:GET:/q/a');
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
    expect(conditionOf($graph)['route:GET:/p/x'])->toBe(["config('a')", 'if']);
});

it('keeps the chain held under an outer condition when the inner condition has the same line and branch but another text', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider("config('a')", <<<'PHP'
                $r = Route::prefix('p');
                if (config('b')) { $r = Route::prefix('q'); }
                $r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    expect(conditionOf($graph)['route:GET:/p/x'])->toBe(["config('a') && ! (config('b'))", 'after-if']);
});

it('does not negate the condition of an elseif arm for the chain held before the if', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider("config('a')", <<<'PHP'
                $r = Route::prefix('p');
                if (config('b')) {
                    Route::view('/b', 'b');
                } elseif (config('c')) {
                    $r = Route::prefix('q');
                }
                $r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // `p` also runs when `b` and `c` are both true, so `! (c)` would be wrong: it keeps what main records.
    expect(conditionOf($graph)['route:GET:/p/x'])->toBe(["config('a')", 'if'])
        ->and(conditionOf($graph)['route:GET:/q/x'])->toBe(["config('a') && config('c')", 'elseif']);
});

it('negates the condition of an else arm for the chain held before the if', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider("config('a')", <<<'PHP'
                $r = Route::prefix('p');
                if (config('b')) {
                    Route::view('/b', 'b');
                } else {
                    $r = Route::prefix('q');
                }
                $r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    expect(conditionOf($graph)['route:GET:/p/x'])->toBe(["config('a') && config('b')", 'after-if']);
});

/** @param  array<string, string>  $routes  file => the lines of one route file */
function ifArmScan(string $body): Graph
{
    return conditionScanTemp(['routes/web.php' => conditionRouteFile($body)]);
}

it('does not read the else arm of an if under the chain the then arm assigned', function () {
    $graph = ifArmScan(<<<'PHP'
    $r = Route::prefix('orders');
    if (config('shop.beta')) {
        $r = Route::prefix('beta');
        $r->post('/{order}/approve', fn () => 1);
    } else {
        $r->post('/{order}/cancel', fn () => 1);
    }
    $r->get('/', fn () => 1);
    PHP);

    // `beta/.../cancel` would need `config('shop.beta') && ! (config('shop.beta'))`: no code path reads it. Nor does
    // any read `orders/.../approve`: inside the then arm `$r` is the `beta` prefix, the `orders` one is for after the `if`.
    expect(conditionOf($graph))->toBe([
        'route:GET:/beta' => ["config('shop.beta')", 'if'],
        'route:GET:/orders' => ["! (config('shop.beta'))", 'after-if'],
        'route:POST:/beta/{order}/approve' => ["config('shop.beta')", 'if'],
        'route:POST:/orders/{order}/cancel' => ["! (config('shop.beta'))", 'else'],
    ]);
});

it('does not read the else arm under a chain an inner if of the then arm assigned', function () {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile(<<<'PHP'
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

    expect(conditionOf($graph))->toBe([
        'route:GET:/p/a' => ["config('a') && ! (config('c'))", 'after-if'],
        'route:GET:/p/b' => ["! (config('a'))", 'else'],
        'route:GET:/q/a' => ["config('a') && config('c')", 'if'],
    ]);
});

it('does not read an elseif or else arm under a chain an earlier arm assigned', function () {
    $graph = ifArmScan(<<<'PHP'
    $r = Route::prefix('p');
    if (config('a')) {
        $r = Route::prefix('q');
    } elseif (config('b')) {
        $r->get('/eb', fn () => 1);
        $r = Route::prefix('s');
    } else {
        $r->get('/ee', fn () => 1);
    }
    $r->get('/z', fn () => 1);
    PHP);

    $ids = array_keys(conditionOf($graph));
    expect($ids)->toContain('route:GET:/p/eb', 'route:GET:/p/ee', 'route:GET:/p/z', 'route:GET:/q/z', 'route:GET:/s/z')
        ->and($ids)->not->toContain('route:GET:/q/eb', 'route:GET:/q/ee', 'route:GET:/s/ee');
});

it('keeps the chain held before an if with no else, and the chain the if assigned', function () {
    $graph = ifArmScan(<<<'PHP'
    $r = Route::prefix('p');
    if (config('a')) {
        $r = Route::prefix('q');
    }
    $r->get('/z', fn () => 1);
    PHP);

    expect(conditionOf($graph))->toBe([
        'route:GET:/p/z' => ["! (config('a'))", 'after-if'],
        'route:GET:/q/z' => ["config('a')", 'if'],
    ]);
});

it('keeps a variable another arm did not touch, and one an arm assigned in a switch inside it', function () {
    $graph = ifArmScan(<<<'PHP'
    $r = Route::prefix('p');
    $s = Route::prefix('s');
    if (config('a')) {
        switch (config('mode')) {
            case 'x':
                $r = Route::prefix('q');
                break;
            default:
                $r->get('/d', fn () => 1);
        }
    } else {
        $s = Route::prefix('t');
        $r->get('/e', fn () => 1);
    }
    $r->get('/rz', fn () => 1);
    $s->get('/sz', fn () => 1);
    PHP);

    $ids = array_keys(conditionOf($graph));
    // Nothing a real arm made is dropped: both chains of each variable reach the end of the if.
    expect($ids)->toContain('route:GET:/p/rz', 'route:GET:/q/rz', 'route:GET:/s/sz', 'route:GET:/t/sz', 'route:GET:/p/e', 'route:GET:/q/d')
        // The else arm no longer sees `q`, which only the then arm assigns.
        ->and($ids)->not->toContain('route:GET:/q/e');
});

it('keeps a chain an arm assigned and the other arm reads in the next loop iteration', function () {
    $graph = ifArmScan(<<<'PHP'
    $r = Route::prefix('p');
    foreach ([1, 2] as $i) {
        if (config('a')) {
            $r = Route::prefix('q');
        } else {
            $r->get('/in-else', fn () => 1);
        }
    }
    $r->get('/after', fn () => 1);
    PHP);

    // The loop runs the then arm in one iteration and the else arm in the next: `q/in-else` is a real path.
    expect(array_keys(conditionOf($graph)))->toContain('route:GET:/q/in-else', 'route:GET:/p/in-else', 'route:GET:/p/after', 'route:GET:/q/after');
});

it('keeps a chain assigned in a loop inside an arm when the other arm reads it', function () {
    $graph = ifArmScan(<<<'PHP'
    $r = Route::prefix('p');
    if (config('a')) {
        foreach ([1] as $i) {
            $r = Route::prefix('q');
        }
    } else {
        $r->get('/e', fn () => 1);
    }
    $r->get('/z', fn () => 1);
    PHP);

    $ids = array_keys(conditionOf($graph));
    expect($ids)->toContain('route:GET:/p/e', 'route:GET:/p/z', 'route:GET:/q/z')
        ->and($ids)->not->toContain('route:GET:/q/e');
});

it('keeps the arms of an if in order in a closure that takes a variable by reference inside a loop', function () {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile(<<<'PHP'
        $r = Route::prefix('p');
        foreach ([1, 2] as $i) {
            Route::middleware('web')->group(function () use (&$r, $i) {
                if ($i === 1) {
                    $r = Route::prefix('q');
                } else {
                    $r->group(base_path('routes/a.php'));
                }
            });
        }
        PHP),
        'routes/a.php' => conditionRouteFile("Route::post('/orders/{order}/approve', fn () => 1);"),
    ]);

    // The closure runs once per iteration: the first one assigns `q`, the second one reads it.
    expect(array_keys(conditionOf($graph)))->toContain('route:POST:/p/orders/{order}/approve', 'route:POST:/q/orders/{order}/approve');
});

it('keeps the arms of an if in order in code that a goto can run again', function () {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile(<<<'PHP'
        $r = Route::prefix('p');
        $n = 0;
        start:
        $n++;
        if ($n === 1) {
            $r = Route::prefix('q');
            goto start;
        } else {
            $r->group(base_path('routes/a.php'));
        }
        PHP),
        'routes/a.php' => conditionRouteFile("Route::post('/orders/{order}/approve', fn () => 1);"),
    ]);

    expect(array_keys(conditionOf($graph)))->toContain('route:POST:/p/orders/{order}/approve', 'route:POST:/q/orders/{order}/approve');
});

it('reads the arms of an if apart in a provider method called inside a loop, which starts with fresh variables', function () {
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
                    foreach ([1, 2] as $i) {
                        $this->mapOrderRoutes();
                    }
                });
            }

            protected function mapOrderRoutes(): void
            {
                $r = Route::prefix('p');
                if (config('shop.beta')) {
                    $r = Route::prefix('q');
                } else {
                    $r->group(base_path('routes/a.php'));
                }
            }
        }
        PHP,
        'routes/a.php' => conditionRouteFile("Route::post('/orders/{order}/approve', fn () => 1);"),
    ]);

    // Each call has its own `$r`: the else arm never sees `q`, so `q/orders/...` has no code path.
    expect(array_keys(conditionOf($graph)))->toContain('route:POST:/p/orders/{order}/approve')
        ->and(array_keys(conditionOf($graph)))->not->toContain('route:POST:/q/orders/{order}/approve');
});

it('keeps the arms of an if in order when a goto can jump into an arm', function (string $else) {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile(<<<PHP
        \$r = Route::prefix('p');
        if (config('a')) {
            \$r = Route::prefix('q');
            goto inside;
        } else {
        {$else}
        }
        PHP),
        'routes/a.php' => conditionRouteFile("Route::post('/orders/{order}/approve', fn () => 1);"),
    ]);

    expect(array_keys(conditionOf($graph)))->toContain('route:POST:/q/orders/{order}/approve');
})->with([
    'label in the else arm' => ["inside:\n\$r->group(base_path('routes/a.php'));"],
    'label in an if inside the else arm' => ["if (config('b')) {\ninside:\n\$r->group(base_path('routes/a.php'));\n}"],
]);

it('keeps the arms of an if in order in a method with a static variable that is called more than once', function () {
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
                    foreach ([1, 2] as $i) {
                        $this->mapPart();
                    }
                });
            }

            protected function mapPart(): void
            {
                static $r = null;
                if ($r === null) {
                    $r = Route::prefix('q');
                } else {
                    $r->group(base_path('routes/a.php'));
                }
            }
        }
        PHP,
        'routes/a.php' => conditionRouteFile("Route::post('/orders/{order}/approve', fn () => 1);"),
    ]);

    expect(array_keys(conditionOf($graph)))->toContain('route:POST:/q/orders/{order}/approve');
});

it('keeps the arms of an if in order in a scope that has a construct sharing variables between runs', function (string $line) {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile(<<<PHP
        {$line}
        \$r = Route::prefix('p');
        if (config('a')) {
            \$r = Route::prefix('q');
        } else {
            \$r->group(base_path('routes/a.php'));
        }
        PHP),
        'routes/a.php' => conditionRouteFile("Route::post('/orders/{order}/approve', fn () => 1);"),
    ]);

    // Mapit cannot tell what such a scope shares, so it reads the arms in order, as before, and keeps both reads.
    expect(array_keys(conditionOf($graph)))->toContain('route:POST:/p/orders/{order}/approve', 'route:POST:/q/orders/{order}/approve');
})->with([
    'global' => ['global $shared;'],
    'static' => ['static $count = 0;'],
    'reference assignment' => ['$alias = &$GLOBALS;'],
    'variable variable' => ["\$name = 'r'; \$\$name = 1;"],
    'by-reference parameter' => ['$f = function (array &$list) { $list[] = 1; };'],
    'by-reference use' => ['$n = 0; $g = function () use (&$n) { $n++; };'],
]);

it('reads the arms apart in a scope with none of those constructs', function () {
    $graph = ifArmScan(<<<'PHP'
    $r = Route::prefix('p');
    if (config('a')) {
        $r = Route::prefix('q');
    } else {
        $r->group(base_path('routes/a.php'));
    }
    PHP);

    expect(array_keys(conditionOf($graph)))->not->toContain('route:GET:/q/a');
});

/** @param  array<string, string>  $files */
function includedArmsScan(array $files): array
{
    $part = "if (\$i === 1) {\n    \$r = Route::prefix('q');\n} else {\n    \$r->group(base_path('routes/a.php'));\n}";

    return array_keys(conditionOf(conditionScanTemp([
        ...$files,
        'routes/part.php' => conditionRouteFile($part),
        'routes/a.php' => conditionRouteFile("Route::post('/orders/{order}/approve', fn () => 1);"),
    ])));
}

function includedArmsProvider(string $body): string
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
                \$r = Route::prefix('p');
    {$body}
            });
        }
    }
    PHP;
}

it('keeps the arms of an if in order in a file that include or require loads', function (array $files) {
    expect(includedArmsScan($files))->toContain('route:POST:/q/orders/{order}/approve');
})->with([
    'require in a loop in the provider' => [[
        'app/Providers/RouteServiceProvider.php' => includedArmsProvider("        foreach ([1, 2] as \$i) {\n            require base_path('routes/part.php');\n        }"),
    ]],
    'include in a loop in the provider' => [[
        'app/Providers/RouteServiceProvider.php' => includedArmsProvider("        foreach ([1, 2] as \$i) {\n            include base_path('routes/part.php');\n        }"),
    ]],
    'the same file required twice' => [[
        'app/Providers/RouteServiceProvider.php' => includedArmsProvider("        \$i = 1;\n        require base_path('routes/part.php');\n        \$i = 2;\n        require base_path('routes/part.php');"),
    ]],
    'routes/web.php requires it in a loop' => [[
        'routes/web.php' => conditionRouteFile("foreach ([1, 2] as \$i) {\n    require base_path('routes/part.php');\n}"),
    ]],
]);

it('does not read an arm under the chain held before the if when the arm assigned the variable itself', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider("config('shop.on')", <<<'PHP'
                $r = Route::prefix('p');
                if (config('a')) {
                    $r = Route::prefix('q');
                    $r->group(base_path('routes/a.php'));
                }
                $r->group(base_path('routes/z.php'));
        PHP),
        'routes/a.php' => conditionRouteFile("Route::view('/a', 'a');"),
        'routes/z.php' => conditionRouteFile("Route::view('/z', 'z');"),
    ]);

    $conditions = conditionOf($graph);
    // `p/a` would be `! (config('a')) && config('a')`: the arm that loads `a.php` has `q`, never `p`.
    expect(array_keys($conditions))->not->toContain('route:GET:/p/a')
        ->and($conditions['route:GET:/q/a'])->toBe(["config('shop.on') && config('a')", 'if'])
        // After the `if` both chains are still read: nothing the code can reach is dropped.
        ->and($conditions['route:GET:/p/z'])->toBe(["config('shop.on') && ! (config('a'))", 'after-if'])
        ->and($conditions['route:GET:/q/z'])->toBe(["config('shop.on') && config('a')", 'if']);
});

it('does not read an elseif or else arm under the chain held before the if when the arm assigned the variable itself', function () {
    $graph = ifArmScan(<<<'PHP'
    $r = Route::prefix('p');
    if (config('a')) {
        Route::view('/a', 'a');
    } elseif (config('b')) {
        $r = Route::prefix('q');
        $r->get('/in-b', fn () => 1);
    } else {
        $r = Route::prefix('s');
        $r->get('/in-else', fn () => 1);
    }
    $r->get('/after', fn () => 1);
    PHP);

    $ids = array_keys(conditionOf($graph));
    expect($ids)->toContain('route:GET:/q/in-b', 'route:GET:/s/in-else', 'route:GET:/p/after', 'route:GET:/q/after', 'route:GET:/s/after')
        ->and($ids)->not->toContain('route:GET:/p/in-b')
        ->and($ids)->not->toContain('route:GET:/p/in-else');
});

it('does not read a closure in the arm under the chain held before the if', function () {
    $graph = ifArmScan(<<<'PHP'
    $r = Route::prefix('p');
    if (config('a')) {
        $r = Route::prefix('q');
        Route::group([], function () use ($r) {
            $r->get('/in-closure', fn () => 1);
        });
    }
    PHP);

    expect(array_keys(conditionOf($graph)))->toContain('route:GET:/q/in-closure')
        ->and(array_keys(conditionOf($graph)))->not->toContain('route:GET:/p/in-closure');
});

it('keeps the chain held before the if in an arm when the assignment is in a switch or try that may not run', function (string $block) {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile(<<<PHP
        \$r = Route::prefix('p');
        if (shop_enabled()) {
            {$block}
            \$r->group(base_path('routes/a.php'));
        }
        PHP),
        'routes/a.php' => conditionRouteFile("Route::view('/a', 'a');"),
    ]);

    // `case 1` may not run: `/p/a` is read as it was before, and so is `/q/a`.
    expect(array_keys(conditionOf($graph)))->toContain('route:GET:/p/a', 'route:GET:/q/a');
})->with([
    'switch' => ["switch (config('shop.mode')) {\n    case 1:\n        \$r = Route::prefix('q');\n        break;\n}"],
    'try' => ["try {\n    \$r = Route::prefix('q');\n} catch (\\Throwable \$e) {\n}"],
]);

it('keeps the chain held before the if in an arm that a loop may run again', function () {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile(<<<'PHP'
        $r = Route::prefix('p');
        foreach ([1, 2] as $i) {
            if (config('a')) {
                $r = Route::prefix('q');
                $r->group(base_path('routes/a.php'));
            }
        }
        PHP),
        'routes/a.php' => conditionRouteFile("Route::view('/a', 'a');"),
    ]);

    expect(array_keys(conditionOf($graph)))->toContain('route:GET:/p/a', 'route:GET:/q/a');
});

/** @return array<string, array<string, mixed>> id => meta.condition_conflict, for the routes that have it */
function conflictOf(Graph $graph): array
{
    $out = [];
    foreach (conditionRouteIds($graph) as $id) {
        if (isset($graph->node($id)->meta['condition_conflict'])) {
            $out[$id] = $graph->node($id)->meta['condition_conflict'];
        }
    }

    return $out;
}

it('records the condition a route is read under and its negation, and keeps every route', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider('shop_enabled()', <<<'PHP'
                $r = Route::middleware('web')->prefix('shop');
                if (shop_enabled()) {
                    $r = Route::domain('shop.test')->prefix('s');
                }
                $r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');", "Route::view('/y', 'y');"),
    ]);

    // The provider's `if` is line 13, the mapper's is line 22. Nothing is dropped.
    $conflict = ['condition' => 'shop_enabled()', 'site' => ['file' => 'app/Providers/RouteServiceProvider.php', 'line' => 13], 'negation' => '! (shop_enabled())', 'negation_site' => ['file' => 'app/Providers/RouteServiceProvider.php', 'line' => 22]];
    expect(conditionRouteIds($graph))->toBe(['route:GET:/shop/x', 'route:GET:/shop/y', 'route:GET:shop.test/s/x', 'route:GET:shop.test/s/y'])
        ->and(conflictOf($graph))->toBe(['route:GET:/shop/x' => $conflict, 'route:GET:/shop/y' => $conflict]);
});

it('records a conflict between conditions written in the forms that answer the same each time', function (string $outer, string $inner, string $route) {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider($outer, <<<PHP
                \$r = Route::prefix('p');
                if ({$inner}) {
                    \$r = Route::prefix('q');
                }
                \$r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // `p` runs when the inner condition is false: it contradicts an outer one that says it is true. `q` runs when it
    // is true: it contradicts an outer one that says it is false.
    expect(array_keys(conflictOf($graph)))->toBe([$route]);
})->with([
    'function' => ['shop_enabled()', 'shop_enabled()', 'route:GET:/p/x'],
    'negated outer' => ['! shop_enabled()', 'shop_enabled()', 'route:GET:/q/x'],
    'config' => ["config('a')", 'config("a")', 'route:GET:/p/x'],
    'not config' => ["! config('a')", "config('a')", 'route:GET:/q/x'],
    'environment' => ["app()->environment('local')", "app()->environment('local')", 'route:GET:/p/x'],
    'strict comparison' => ["config('mode') === 'live'", "config('mode') === 'live'", 'route:GET:/p/x'],
    'strict not equal outer' => ["config('mode') !== 'live'", "config('mode') === 'live'", 'route:GET:/q/x'],
    'this method' => ['$this->shopOn()', '$this->shopOn()', 'route:GET:/p/x'],
]);

it('does not record a conflict for a condition that may answer differently or that Mapit cannot name', function (string $outer, string $inner) {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider($outer, <<<PHP
                \$r = Route::prefix('p');
                if ({$inner}) {
                    \$r = Route::prefix('q');
                }
                \$r->group(base_path('routes/shop.php'));
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // The route is still there, read under both.
    expect(conflictOf($graph))->toBe([])
        ->and(conditionRouteIds($graph))->toContain('route:GET:/p/x', 'route:GET:/q/x');
})->with([
    'now' => ['now()', 'now()'],
    'random' => ['random_int(1, 2)', 'random_int(1, 2)'],
    'pulled from the session' => ["session()->pull('x')", "session()->pull('x')"],
    'variable' => ['$shop', '$shop'],
    'property' => ['$this->enabled', '$this->enabled'],
    'non-literal argument' => ['config($key)', 'config($key)'],
    'other config key' => ["config('a')", "config('b')"],
    'other literal' => ["config('mode') === 'live'", "config('mode') === 'beta'"],
    'loose and strict' => ["config('mode') == 'live'", "config('mode') !== 'live'"],
    'env and config' => ["env('A')", "config('a')"],
    'call on a call' => ['request()->isSecure()', 'request()->isSecure()'],
    'both at once' => ['a() && b()', 'a() && b()'],
]);

it('does not mistake the same written name for the same call', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => str_replace('use Illuminate\Support\Facades\Route;', "use Illuminate\\Support\\Facades\\Route;\nuse App\\One\\Feature;", conditionMapperProvider('Feature::on() && shop_enabled()', <<<'PHP'
                Route::group([], base_path('routes/shop.php'));
        PHP)),
        // No `namespace`: this `shop_enabled()` is the global function, the provider's is `App\Providers\shop_enabled()`.
        'routes/shop.php' => "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\nuse App\\Two\\Feature;\n\nif (! Feature::on() && ! shop_enabled()) {\n    Route::view('/x', 'x');\n}\n",
    ]);

    expect(conflictOf($graph))->toBe([])
        ->and(conditionRouteIds($graph))->toBe(['route:GET:/x']);
});

it('does not record a conflict for a route whose chain was made in a switch case or a try block', function (string $block) {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile(<<<PHP
        \$r = Route::prefix('p');
        {$block}
        PHP),
        'routes/f.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // Read in order, a case or a `try` block is not the path the code takes: the `q` chain made under `config('b')`
    // is read in a block that runs when `config('b')` is false. The conditions are a guess, so nothing is said.
    expect(conflictOf($graph))->toBe([])
        ->and(conditionRouteIds($graph))->toContain('route:GET:/q/x');
})->with([
    'switch' => ["switch (\$mode) {\n    case 'x':\n        if (config('b')) {\n            \$r = Route::prefix('q');\n        }\n        break;\n    default:\n        if (! config('b')) {\n            \$r->group(base_path('routes/f.php'));\n        }\n}"],
    'try' => ["try {\n    if (config('b')) {\n        \$r = Route::prefix('q');\n    }\n} catch (\\Throwable \$e) {\n    if (! config('b')) {\n        \$r->group(base_path('routes/f.php'));\n    }\n}"],
    'finally' => ["try {\n    if (config('b')) {\n        \$r = Route::prefix('q');\n    }\n} finally {\n    if (! config('b')) {\n        \$r->group(base_path('routes/f.php'));\n    }\n}"],
]);

it('records a conflict for the same chain made and read outside a switch or a try', function () {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile(<<<'PHP'
        $r = Route::prefix('p');
        if (config('b')) {
            $r = Route::prefix('q');
        }
        if (! config('b')) {
            $r->group(base_path('routes/f.php'));
        }
        PHP),
        'routes/f.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    expect(array_keys(conflictOf($graph)))->toBe(['route:GET:/q/x']);
});

it('does not record a conflict for the chain held before an if that has an elseif', function () {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile(<<<'PHP'
        $r = Route::prefix('p');
        if (config('a')) {
            Route::view('/a', 'a');
        } elseif (config('b')) {
            $r = Route::prefix('q');
        }
        if (config('b')) {
            $r->group(base_path('routes/f.php'));
        }
        PHP),
        'routes/f.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // `p` also runs when `a` and `b` are both true: `! (b)` is the text Mapit gives it, not a fact about the code.
    expect(conflictOf($graph))->toBe([])
        ->and(conditionRouteIds($graph))->toContain('route:GET:/p/x', 'route:GET:/q/x');
});

it('does not record a conflict for a route that one of its reads registers', function () {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile(<<<'PHP'
        $r = Route::prefix('p');
        if (config('b')) {
            $r = Route::prefix('q');
        }
        if (config('b')) {
            $r->group(base_path('routes/f.php'));
        }
        if (config('c')) {
            Route::prefix('p')->group(base_path('routes/f.php'));
        }
        PHP),
        'routes/f.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // One read of `/p/x` is under `b` and `! (b)`, the other under `c` alone: that one can register it.
    expect(conflictOf($graph))->toBe([])
        ->and(conditionRouteIds($graph))->toContain('route:GET:/p/x', 'route:GET:/q/x');
});

it('records no conflict for a route read plain once, or under an if and its else', function () {
    $graph = conditionScanTemp([
        'app/Providers/RouteServiceProvider.php' => conditionMapperProvider("config('a')", <<<'PHP'
                if (config('a')) {
                    Route::group([], base_path('routes/shop.php'));
                } else {
                    Route::group([], base_path('routes/shop.php'));
                }
        PHP),
        'routes/shop.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    expect(conflictOf($graph))->toBe([])
        ->and($graph->node('route:GET:/x')->meta)->not->toHaveKey('condition_conflict');
});

it('records no conflict for a chain held before an if whose assignment is not directly in that if', function (string $body) {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile("\$r = Route::prefix('p');\n".$body),
        'routes/f.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // `p` is read under the negation text, but it runs when `beta()` is false OR `shop_enabled()` is: the text is not a fact.
    expect(conflictOf($graph))->toBe([])
        ->and(conditionRouteIds($graph))->toContain('route:GET:/p/x')
        ->and(count(conditionRouteIds($graph)))->toBeGreaterThan(1);
})->with([
    'nested if' => ["if (shop_enabled()) {\n    if (beta()) {\n        \$r = Route::prefix('q');\n    }\n}\nif (beta()) {\n    \$r->group(base_path('routes/f.php'));\n}"],
    'switch case in an if' => ["if (shop_enabled()) {\n    switch (config('shop.mode')) {\n        case 1:\n            \$r = Route::prefix('q');\n            break;\n    }\n}\nif (shop_enabled()) {\n    \$r->group(base_path('routes/f.php'));\n}"],
    'if in a switch case' => ["switch (config('shop.mode')) {\n    case 1:\n        if (shop_enabled()) {\n            \$r = Route::prefix('q');\n        }\n        break;\n}\nif (shop_enabled()) {\n    \$r->group(base_path('routes/f.php'));\n}"],
    'loop that may run zero times' => ["foreach (config('shop.domains') as \$d) {\n    if (shop_enabled()) {\n        \$r = Route::domain(\$d);\n    }\n}\nif (shop_enabled()) {\n    \$r->group(base_path('routes/f.php'));\n}"],
]);

it('records no conflict for a chain assigned in a loop, which may run again or not at all', function () {
    $graph = conditionScanTemp([
        'routes/web.php' => conditionRouteFile("\$r = Route::prefix('p');\nforeach ([1, 2] as \$i) {\n    if (config('b')) {\n        \$r = Route::prefix('q');\n    }\n    if (! config('b')) {\n        \$r->group(base_path('routes/f.php'));\n    }\n}"),
        'routes/f.php' => conditionRouteFile("Route::view('/x', 'x');"),
    ]);

    // The `q` read under `b` then `! (b)` is the loop's second turn: a guess, not a path.
    expect(conflictOf($graph))->toBe([])
        ->and(conditionRouteIds($graph))->toContain('route:GET:/q/x');
});
