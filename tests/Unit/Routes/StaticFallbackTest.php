<?php

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;
use Mapit\Extractors\BladeExtractor;
use Mapit\Extractors\RouteExtractor;
use Mapit\Graph\Confidence;
use Mapit\Graph\EdgeType;
use Mapit\Routes\RouteAction;
use Mapit\Routes\RouteDefinition;
use Mapit\Routes\RuntimeRouteReader;
use Mapit\Routes\StaticFallback;
use Mapit\Scanner;
use Mapit\ScanResult;

/*
 * The static fallback (route origins plan, B2; ADR 0042): a runtime scan reads a route file that the router did not
 * register from the code, marked. Invented `shop-panel` app only.
 */

const FALLBACK_APP = __DIR__.'/../../Fixtures/apps/shop-panel';

function fallbackScan(?StaticFallback $fallback = null, string $root = FALLBACK_APP): ScanResult
{
    $reader = new RuntimeRouteReader(app()->make('router'), $root, fallback: $fallback ?? new StaticFallback);

    return (new Scanner([new RouteExtractor($reader)]))->scan($root);
}

function fallbackStorefront(): void
{
    // Under the command line only the else branch of the provider loaded.
    Route::view('/', 'storefront.home')->name('storefront.home');
    Route::view('/cart', 'storefront.cart')->name('storefront.cart');
}

it('reads a route file the router did not register, inferred and marked, with the if that guards it', function () {
    fallbackStorefront();

    $result = fallbackScan();
    $panel = $result->graph->node('route:GET:/dashboard');

    expect($panel)->not->toBeNull()
        ->and($panel->confidence)->toBe(Confidence::Inferred)
        ->and($panel->file)->toBe('routes/panel.php')
        ->and($panel->meta)->toMatchArray([
            'not_registered_at_runtime' => true,
            'not_registered_reason' => 'condition',
            'condition_kind' => 'request_host',
            'condition_site' => ['file' => 'app/Providers/RouteServiceProvider.php', 'line' => 13],
        ])
        ->and($panel->meta['condition'])->toBe("request()->getHost() === config('shop.panel_host')")
        ->and($result->graph->node('route:GET:/orders')->meta)->toMatchArray(['not_registered_at_runtime' => true])
        ->and($result->metadata['route_fallback'])->toBe(['files' => 1, 'routes' => 2])
        ->and($result->metadata['scan_mode'])->toBe('runtime');
});

it('never replaces a runtime route and leaves it certain', function () {
    fallbackStorefront();

    $home = fallbackScan()->graph->node('route:GET:/');

    expect($home->confidence)->toBe(Confidence::Certain)
        ->and($home->meta)->not->toHaveKey('not_registered_at_runtime');
});

it('adds nothing with --no-static-fallback', function () {
    fallbackStorefront();

    $result = fallbackScan(StaticFallback::off());

    expect($result->graph->node('route:GET:/dashboard'))->toBeNull()
        ->and($result->metadata)->not->toHaveKey('route_fallback');
});

it('does not read a file that registered one route', function () {
    Route::view('/dashboard', 'panel.dashboard')->name('panel.dashboard');
    Route::view('/', 'storefront.home')->name('storefront.home');

    $result = fallbackScan();

    // /orders is in the same file: the file did load, so it is not read from the code.
    expect($result->graph->node('route:GET:/orders'))->toBeNull()
        ->and($result->graph->node('route:GET:/dashboard')->confidence)->toBe(Confidence::Certain)
        ->and($result->metadata)->not->toHaveKey('route_fallback');
});

it('makes a link to an unregistered route inferred', function () {
    fallbackStorefront();
    $root = sys_get_temp_dir().'/mapit-fallback-'.uniqid();
    (new Filesystem)->copyDirectory(FALLBACK_APP, $root);
    mkdir("{$root}/resources/views", 0777, true);
    file_put_contents("{$root}/resources/views/nav.blade.php", "<a href=\"{{ route('panel.dashboard') }}\">Panel</a>\n<a href=\"{{ route('storefront.cart') }}\">Cart</a>\n");

    try {
        $reader = new RuntimeRouteReader(app()->make('router'), $root);
        $graph = (new Scanner([new RouteExtractor($reader), new BladeExtractor]))->scan($root)->graph;
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }

    $links = [];
    foreach ($graph->edges() as $edge) {
        if ($edge->type === EdgeType::NavigatesTo) {
            $links[$edge->to] = $edge->confidence;
        }
    }

    expect($links['route:GET:/dashboard'])->toBe(Confidence::Inferred)
        ->and($links['route:GET:/cart'])->toBe(Confidence::Certain);
});

it('resolves a route name that both files use to the registered route, not to a placeholder', function () {
    // `home` is `/` in the file that loaded and `/panel` in the one the fallback adds.
    Route::view('/', 'home')->name('home');
    $root = sys_get_temp_dir().'/mapit-fallback-'.uniqid();
    foreach ([
        'routes/web.php' => "Route::view('/', 'home')->name('home');",
        'routes/panel.php' => "Route::view('/panel', 'panel.home')->name('home');",
        'resources/views/nav.blade.php' => "<a href=\"{{ route('home') }}\">Home</a>",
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
                    if (request()->getHost() === config('shop.panel_host')) {
                        Route::group([], base_path('routes/panel.php'));
                    } else {
                        Route::group([], base_path('routes/web.php'));
                    }
                });
            }
        }
        PHP,
    ] as $path => $contents) {
        @mkdir(dirname("{$root}/{$path}"), 0777, true);
        file_put_contents("{$root}/{$path}", str_ends_with($path, 'web.php') || str_ends_with($path, 'panel.php') ? "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n{$contents}\n" : $contents);
    }

    try {
        $reader = new RuntimeRouteReader(app()->make('router'), $root);
        $result = (new Scanner([new RouteExtractor($reader), new BladeExtractor]))->scan($root);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }

    $links = array_values(array_filter($result->graph->edges(), static fn ($e) => $e->type === EdgeType::NavigatesTo));
    $broken = array_filter($result->metadata['problems'], static fn (array $p): bool => $p['code'] === 'broken_link');

    expect($result->graph->node('route:GET:/panel')->meta)->toMatchArray(['not_registered_at_runtime' => true])
        ->and(array_map(static fn ($e) => $e->to, $links))->toBe(['route:GET:/'])
        ->and($broken)->toBe([])
        ->and(array_filter($result->metadata['unresolved'], static fn (array $u): bool => str_starts_with($u['id'], 'route:?:')))->toBe([]);
});

it('does not let a booted route the reader could not match by id make its file look unregistered', function () {
    $static = [
        new RouteDefinition(['GET'], '/{?}/orders', null, 'panel.orders', RouteAction::controller('App\\Http\\OrderController', 'index'), [], 'routes/panel.php', 3, '', uriUnreadable: true),
        new RouteDefinition(['GET'], '/stats', null, 'panel.stats', RouteAction::controller('App\\Http\\StatsController', 'index'), [], 'routes/panel.php', 4, ''),
    ];
    // Booted under a prefix the reader could not read: no id matched, so the route carries the file of its controller.
    $booted = new RouteDefinition(['GET'], '/fr/orders', null, 'panel.orders', RouteAction::controller('App\\Http\\OrderController', 'index'), [], 'app/Http/OrderController.php', 8, '');
    $fallback = new StaticFallback;

    expect($fallback->add($static, [$booted]))->toBe([$booted])
        ->and($fallback->report())->toBe(['files' => 0, 'routes' => 0]);
});

it('credits a shared uri to the file whose action the runtime route has', function () {
    $panel = new RouteDefinition(['GET'], '/', null, null, RouteAction::view('panel.home'), [], 'routes/panel.php', 3, '');
    $panelOnly = new RouteDefinition(['GET'], '/stats', null, null, RouteAction::view('panel.stats'), [], 'routes/panel.php', 4, '');
    $storefront = new RouteDefinition(['GET'], '/', null, null, RouteAction::view('storefront.home'), [], 'routes/storefront.php', 3, '');
    $fallback = new StaticFallback;

    // The runtime `/` is the storefront's: the panel file registered nothing.
    $out = $fallback->add([$panel, $panelOnly, $storefront], [$storefront]);

    expect(array_map(static fn (RouteDefinition $r) => $r->uri, $out))->toBe(['/', '/stats'])
        ->and($out[0]->notRegistered)->toBeFalse()
        ->and($out[1]->notRegistered)->toBeTrue()
        ->and($fallback->report())->toBe(['files' => 1, 'routes' => 1]);
});

it('records no condition site and the reason unknown when the reader found no condition', function () {
    $root = sys_get_temp_dir().'/mapit-fallback-'.uniqid();
    mkdir("{$root}/routes", 0777, true);
    mkdir("{$root}/app/Providers", 0777, true);
    file_put_contents("{$root}/routes/extra.php", "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::view('/extra', 'extra')->name('extra');\n");
    file_put_contents("{$root}/app/Providers/RouteServiceProvider.php", <<<'PHP'
    <?php

    namespace App\Providers;

    use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
    use Illuminate\Support\Facades\Route;

    class RouteServiceProvider extends ServiceProvider
    {
        public function boot(): void
        {
            $this->routes(function () {
                Route::group([], base_path('routes/extra.php'));
            });
        }
    }
    PHP);

    try {
        $node = fallbackScan(root: $root)->graph->node('route:GET:/extra');
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }

    expect($node->meta)->toMatchArray(['not_registered_at_runtime' => true, 'not_registered_reason' => 'unknown'])
        ->and($node->meta)->not->toHaveKey('condition_site');
});

it('counts a file as registered when a booted route was traced to it', function () {
    $static = new RouteDefinition(['GET'], '/panel/unused', null, 'panel.unused', RouteAction::view('x'), [], 'routes/panel.php', 3, 'x');
    // A package controller behind an app route file: no `file` of its own, only the registration site.
    $booted = new RouteDefinition(['GET'], '/panel/other', null, null, RouteAction::view('y'), [], null, null, 'x', true,
        origin: ['registered_at' => ['file' => 'routes/panel.php', 'line' => 5], 'registered_in_vendor' => false]);

    expect((new StaticFallback)->add([$static], [$booted]))->toBe([$booted]);
});
