<?php

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Route;
use Mapit\Extractors\RouteExtractor;
use Mapit\Routes\RuntimeRouteReader;
use Mapit\Scanner;

/*
 * `route_file_not_loaded_at_runtime` (ADR 0034, amendment): a route file guarded by a request-host or console
 * condition, none of whose routes a runtime scan registered. Invented apps only: the `shop-panel` fixture and
 * small temporary apps.
 */

const CONDITIONAL_FILES_FIXTURE = __DIR__.'/../../Fixtures/apps/shop-panel';

/** @return list<array<string, mixed>> */
function conditionalFileProblems(string $root, bool $runtime = true): array
{
    $scanner = $runtime
        ? new Scanner([new RouteExtractor(new RuntimeRouteReader(app()->make('router'), $root))])
        : Scanner::staticOnly();

    return array_values(array_filter(
        $scanner->scan($root)->metadata['problems'],
        static fn (array $p): bool => $p['code'] === 'route_file_not_loaded_at_runtime',
    ));
}

/**
 * @param  array<string, string>  $files  path => contents
 * @return list<array<string, mixed>>
 */
function conditionalFileProblemsOfTemp(array $files, bool $runtime = true): array
{
    $root = sys_get_temp_dir().'/mapit-condfiles-'.uniqid();
    foreach ($files as $path => $contents) {
        @mkdir(dirname("{$root}/{$path}"), 0777, true);
        file_put_contents("{$root}/{$path}", $contents);
    }

    try {
        return conditionalFileProblems($root, $runtime);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
}

function conditionalFileApp(string $condition, string $panel = "Route::view('/dashboard', 'panel.dashboard')->name('panel.dashboard');"): array
{
    return [
        'app/Providers/RouteServiceProvider.php' => <<<PHP
        <?php

        namespace App\Providers;

        use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
        use Illuminate\Support\Facades\Route;

        class RouteServiceProvider extends ServiceProvider
        {
            public function boot(): void
            {
                \$this->routes(function () {
                    if ({$condition}) {
                        Route::group([], base_path('routes/panel.php'));
                    }
                });
            }
        }
        PHP,
        'routes/panel.php' => "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n{$panel}\n",
    ];
}

it('reports the file a request-host condition keeps out of a runtime scan, with the if that guards it', function () {
    // Under the CLI only the storefront file loaded: the else branch.
    Route::view('/', 'storefront.home')->name('storefront.home');
    Route::view('/cart', 'storefront.cart')->name('storefront.cart');

    $problems = conditionalFileProblems(CONDITIONAL_FILES_FIXTURE);

    expect($problems)->toHaveCount(1)
        ->and($problems[0]['severity'])->toBe('medium')
        ->and($problems[0]['file'])->toBe('app/Providers/RouteServiceProvider.php')
        ->and($problems[0]['line'])->toBe(13)
        ->and($problems[0]['message'])->toContain("routes/panel.php is loaded only when request()->getHost() === config('shop.panel_host') (app/Providers/RouteServiceProvider.php:13)")
        ->and($problems[0]['message'])->toContain("where \$_SERVER['HTTP_HOST'] is not set and request() is built from the app URL")
        ->and($problems[0]['fix'])->toContain('mapit:scan --host=')
        // The storefront file loaded, so it is not reported.
        ->and(json_encode($problems))->not->toContain('storefront.php');
});

it('reports nothing for a static scan, which reads every branch', function () {
    expect(conditionalFileProblems(CONDITIONAL_FILES_FIXTURE, runtime: false))->toBe([]);
});

it('reports nothing when the file registered a route anyway', function () {
    Route::view('/dashboard', 'panel.dashboard')->name('panel.dashboard');
    Route::view('/', 'storefront.home')->name('storefront.home');

    expect(conditionalFileProblems(CONDITIONAL_FILES_FIXTURE))->toBe([]);
});

it('does not report an env or config condition, which the command line can satisfy too', function () {
    expect(conditionalFileProblemsOfTemp(conditionalFileApp("config('shop.panel')")))->toBe([])
        ->and(conditionalFileProblemsOfTemp(conditionalFileApp("app()->environment('local')")))->toBe([])
        ->and(conditionalFileProblemsOfTemp(conditionalFileApp('shop_feature()')))->toBe([]);
});

it('reports a console condition in neutral words', function () {
    $problems = conditionalFileProblemsOfTemp(conditionalFileApp('! app()->runningInConsole()'));

    expect($problems)->toHaveCount(1)
        ->and($problems[0]['message'])->toContain('routes/panel.php is loaded only when ! app()->runningInConsole() (app/Providers/RouteServiceProvider.php:13)')
        ->and($problems[0]['message'])->not->toContain('request host')
        ->and($problems[0]['severity'])->toBe('medium');
});

it('reports a mixed condition as the request host when it asks about it, and never prints a value', function () {
    $problems = conditionalFileProblemsOfTemp(conditionalFileApp("config('shop.panel') && \$_SERVER['HTTP_HOST'] === env('PANEL_HOST')"));

    expect($problems)->toHaveCount(1)
        ->and($problems[0]['message'])->toContain("config('shop.panel') && \$_SERVER['HTTP_HOST'] === env('PANEL_HOST')");
});

it('does not report a file that is also loaded without a condition', function () {
    $files = conditionalFileApp("request()->getHost() === 'panel.shop.test'");
    $files['app/Providers/RouteServiceProvider.php'] = str_replace('        });', "    Route::group([], base_path('routes/panel.php'));\n        });", $files['app/Providers/RouteServiceProvider.php']);

    expect(conditionalFileProblemsOfTemp($files))->toBe([]);
});

it('tells the two files apart when both define the same URI, and reports the one that did not load', function () {
    $root = sys_get_temp_dir().'/mapit-condfiles-'.uniqid();
    $files = [
        'app/Providers/RouteServiceProvider.php' => str_replace(
            "Route::group([], base_path('routes/panel.php'));\n            }",
            "Route::group([], base_path('routes/panel.php'));\n            } else {\n                Route::group([], base_path('routes/storefront.php'));\n            }",
            conditionalFileApp("request()->getHost() === 'panel.shop.test'")['app/Providers/RouteServiceProvider.php'],
        ),
        'routes/panel.php' => "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::view('/', 'panel.home');\nRoute::view('/login', 'panel.login');\n",
        'routes/storefront.php' => "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::view('/', 'storefront.home');\nRoute::view('/login', 'storefront.login');\n",
    ];
    foreach ($files as $path => $contents) {
        @mkdir(dirname("{$root}/{$path}"), 0777, true);
        file_put_contents("{$root}/{$path}", $contents);
    }
    // Under the command line only the `else` file loaded.
    Route::view('/', 'storefront.home');
    Route::view('/login', 'storefront.login');

    try {
        $scan = (new Scanner([new RouteExtractor(new RuntimeRouteReader(app()->make('router'), $root))]))->scan($root);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }

    $problems = array_values(array_filter($scan->metadata['problems'], static fn (array $p): bool => $p['code'] === 'route_file_not_loaded_at_runtime'));
    expect($problems)->toHaveCount(1)
        ->and($problems[0]['message'])->toStartWith('routes/panel.php is loaded only when')
        // The routes that loaded are the storefront's, and their ids did not change.
        ->and($scan->graph->node('route:GET:/')->file)->toBe('routes/storefront.php')
        ->and($scan->graph->node('route:GET:/login')->file)->toBe('routes/storefront.php')
        ->and($scan->graph->node('route:GET:/')->meta['condition'])->toStartWith('! (');
});

it('uses only the conditions that load the file, not the ones inside it or its loops', function () {
    // The file loads under `config()` (the command line can satisfy it); its own `request()` check is no reason to report it.
    $inner = "if (request()->getHost() === 'panel.shop.test') {\n    Route::view('/dashboard', 'panel.dashboard');\n}\nforeach (['a'] as \$x) {\n    Route::view('/' . \$x, 'x');\n}";
    expect(conditionalFileProblemsOfTemp(conditionalFileApp("config('shop.panel')", $inner)))->toBe([]);

    // The file loads under the request host; a `config()` check inside it changes neither the kind nor the text.
    $problems = conditionalFileProblemsOfTemp(conditionalFileApp("request()->getHost() === 'panel.shop.test'", "if (config('shop.x')) {\n    Route::view('/dashboard', 'panel.dashboard');\n}"));
    expect($problems)->toHaveCount(1)
        ->and($problems[0]['message'])->toContain("loaded only when request()->getHost() === 'panel.shop.test' (")
        ->and($problems[0]['message'])->not->toContain('shop.x');
});

it('reports a file only when every guarded read of it asks about the host or the console', function () {
    $twice = static fn (string $second): array => [
        ...conditionalFileApp("request()->getHost() === 'panel.shop.test'"),
        'app/Providers/RouteServiceProvider.php' => str_replace(
            "Route::group([], base_path('routes/panel.php'));\n            }",
            "Route::group([], base_path('routes/panel.php'));\n            }\n            if ({$second}) {\n                Route::prefix('again')->group(base_path('routes/panel.php'));\n            }",
            conditionalFileApp("request()->getHost() === 'panel.shop.test'")['app/Providers/RouteServiceProvider.php'],
        ),
    ];

    // Another read under `config()` can load the file under the command line: not reported, whatever the order.
    expect(conditionalFileProblemsOfTemp($twice("config('shop.panel')")))->toBe([])
        // Two reads that both need a web request: reported once.
        ->and(conditionalFileProblemsOfTemp($twice('! app()->runningInConsole()')))->toHaveCount(1);
});
