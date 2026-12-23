<?php

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Mapit\Doctor\Doctor;
use Mapit\Extractors\RouteExtractor;
use Mapit\Graph\Confidence;
use Mapit\Graph\Evidence;
use Mapit\Graph\Graph;
use Mapit\Graph\Node;
use Mapit\Graph\NodeType;
use Mapit\Routes\RuntimeRouteReader;
use Mapit\Scanner;

/*
 * `route_conditions_conflict` (ADR 0032, amendment): a route read under a condition and under its negation is
 * reported as a possibility, `low`, once per cause. Invented `shop` app only, in small temporary apps.
 */

/** The provider calls the mapper under `$outer` (line 13); the mapper's own `if` is line 22. */
function conflictProvider(string $outer, string $mapper, string $extra = ''): string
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
    {$extra}
    }
    PHP;
}

/** The shape this check exists for: the provider guards the mapper with `$outer`, and the mapper's own `if` assigns the group variable again. */
function conflictApp(string $outer = 'shop_enabled()', string $inner = 'shop_enabled()', string $extra = ''): array
{
    return [
        'app/Providers/RouteServiceProvider.php' => conflictProvider($outer, <<<PHP
                \$r = Route::middleware('web')->prefix('shop');
                if ({$inner}) {
                    \$r = Route::domain('shop.test')->prefix('s');
                }
                \$r->group(base_path('routes/shop.php'));
        PHP, $extra),
        'routes/shop.php' => "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::view('/x', 'x');\nRoute::view('/y', 'y');\nRoute::post('/orders/{order}/approve', fn () => 1);\n",
    ];
}

/** @param  array<string, string>  $files */
function conflictTemp(array $files): string
{
    $root = sys_get_temp_dir().'/mapit-conflict-'.uniqid();
    foreach ($files as $path => $contents) {
        @mkdir(dirname("{$root}/{$path}"), 0777, true);
        file_put_contents("{$root}/{$path}", $contents);
    }

    return $root;
}

/** @return list<array<string, mixed>> */
function conflictProblems(array $files, bool $runtime = false): array
{
    $root = conflictTemp($files);
    try {
        $scanner = $runtime
            ? new Scanner([new RouteExtractor(new RuntimeRouteReader(app()->make('router'), $root))])
            : Scanner::staticOnly();
        $problems = $scanner->scan($root)->metadata['problems'];
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }

    return array_values(array_filter($problems, static fn (array $p): bool => $p['code'] === 'route_conditions_conflict'));
}

/** A route node read under a conflict, as the extractor writes it. */
function conflictNode(string $uri, int $line, array $meta = []): Node
{
    $conflict = ['condition' => 'shop_enabled()', 'site' => ['file' => 'app/Providers/RouteServiceProvider.php', 'line' => 13], 'negation' => '! (shop_enabled())', 'negation_site' => ['file' => 'app/Providers/RouteServiceProvider.php', 'line' => 22]];

    return new Node("route:GET:{$uri}", NodeType::Route, "GET {$uri}", 'routes/shop.php', $line, ['methods' => ['GET'], 'uri' => $uri, 'condition_conflict' => $conflict, ...$meta], Confidence::Certain, [new Evidence('routes/shop.php', 1, 'RouteExtractor', 'Route::get()')]);
}

/** @param  list<Node>  $nodes @return list<array<string, mixed>> */
function conflictDiagnose(array $nodes, ?string $scanMode = 'static'): array
{
    $graph = new Graph;
    foreach ($nodes as $node) {
        $graph->addNode($node);
    }

    return array_values(array_filter(array_map(
        static fn ($problem): array => $problem->toArray(),
        (new Doctor)->diagnose($graph, scanMode: $scanMode),
    ), static fn (array $p): bool => $p['code'] === 'route_conditions_conflict'));
}

it('says once, as a possibility, that the routes of a file are read under a condition and its negation', function () {
    $problems = conflictProblems(conflictApp());

    // Three routes in `routes/shop.php`, read twice: under `shop_enabled() && ! (shop_enabled())` and under the `shop.test` prefix. One cause: one problem.
    expect($problems)->toHaveCount(1)
        ->and($problems[0]['severity'])->toBe('low')
        ->and($problems[0]['file'])->toBe('routes/shop.php')
        ->and($problems[0]['line'])->toBe(5)
        ->and($problems[0]['node'])->toBe('route:GET:/shop/x')
        ->and($problems[0]['message'])->toBe(
            'GET /shop/x (routes/shop.php:5) and 2 more routes in routes/shop.php are read under shop_enabled() (app/Providers/RouteServiceProvider.php:13) '
            .'and under ! (shop_enabled()) (app/Providers/RouteServiceProvider.php:22) at once. If shop_enabled() gives the same answer both times, '
            .'these routes can never be registered. Mapit read this from the code without running it and may be wrong.'
        )
        ->and($problems[0]['fix'])->toStartWith('Check app/Providers/RouteServiceProvider.php:22.')
        ->and($problems[0]['fix'])->toContain('If shop_enabled() can answer differently the second time')
        ->and($problems[0]['fix'])->toContain('Mapit keeps these routes on the map either way.');
});

it('keeps every route on the map and does not fail mapit:doctor for it', function () {
    $root = conflictTemp(conflictApp());
    $this->app->bind(Scanner::class, fn () => Scanner::staticOnly());
    $this->app->setBasePath($root);

    try {
        $exit = Artisan::call('mapit:doctor');
        $output = Artisan::output();
        $scan = Scanner::staticOnly()->scan($root);
        $ids = array_values(array_filter(array_map(static fn (Node $n): string => $n->id, $scan->graph->nodes()), static fn (string $id): bool => str_starts_with($id, 'route:')));

        // `--severity=medium` hides it, `--json` lists it as low, and the exit code counts only high ones.
        $hidden = Artisan::call('mapit:doctor', ['--json' => true, '--severity' => 'medium']);
        $none = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        Artisan::call('mapit:doctor', ['--json' => true]);
        $listed = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }

    expect($exit)->toBe(0)
        ->and($output)->toContain('LOW', 'route_conditions_conflict')
        ->and($hidden)->toBe(0)
        ->and(array_column($none['problems'], 'code'))->not->toContain('route_conditions_conflict')
        ->and(array_column($listed['problems'], 'code'))->toContain('route_conditions_conflict')
        ->and($ids)->toHaveCount(6);
});

it('counts a route that is one definition read several times once, and says so', function () {
    $nodes = [
        conflictNode('/shop/x', 5, ['variants' => 3, 'variant_of' => 'route:GET:/shop/x']),
        conflictNode('/a/shop/x', 5, ['variants' => 3, 'variant_of' => 'route:GET:/shop/x']),
        conflictNode('/b/shop/x', 5, ['variants' => 3, 'variant_of' => 'route:GET:/shop/x']),
    ];

    $problems = conflictDiagnose($nodes);

    expect($problems)->toHaveCount(1)
        ->and($problems[0]['message'])->toStartWith('GET /shop/x (routes/shop.php:5) is read under shop_enabled()')
        ->and($problems[0]['message'])->toContain('(one of 3 readings of this route)')
        ->and($problems[0]['message'])->not->toContain('more route');
});

it('gives one problem per cause: another pair of conditions or another file is another problem', function () {
    $other = conflictNode('/shop/z', 9, ['condition_conflict' => ['condition' => "config('a')", 'site' => ['file' => 'app/Providers/RouteServiceProvider.php', 'line' => 30], 'negation' => "! (config('a'))", 'negation_site' => ['file' => 'app/Providers/RouteServiceProvider.php', 'line' => 40]]]);

    $elsewhere = new Node('route:GET:/admin/x', NodeType::Route, 'GET /admin/x', 'routes/admin.php', 4, ['methods' => ['GET'], 'uri' => '/admin/x', 'condition_conflict' => conflictNode('/x', 1)->meta['condition_conflict']], Confidence::Certain, [new Evidence('routes/admin.php', 4, 'RouteExtractor', 'Route::get()')]);

    expect(conflictDiagnose([conflictNode('/shop/x', 5), conflictNode('/shop/y', 6), $other]))->toHaveCount(2)
        ->and(conflictDiagnose([conflictNode('/shop/x', 5), $elsewhere]))->toHaveCount(2);
});

it('reports nothing for a route with no conflict, a vendor route or a route that is not the app\'s', function () {
    $plain = new Node('route:GET:/plain', NodeType::Route, 'GET /plain', 'routes/web.php', 3, ['methods' => ['GET'], 'uri' => '/plain'], Confidence::Certain, [new Evidence('routes/shop.php', 1, 'RouteExtractor', 'Route::get()')]);

    expect(conflictDiagnose([$plain, conflictNode('/vendor/x', 3, ['vendor' => true])]))->toBe([]);
});

it('reports a route a runtime scan did not register, and never one the router registered', function () {
    $registered = conflictNode('/shop/x', 5);
    $fromCode = conflictNode('/shop/y', 6, ['not_registered_at_runtime' => true]);

    expect(conflictDiagnose([$registered], 'runtime'))->toBe([])
        ->and(conflictDiagnose([$fromCode], 'runtime'))->toHaveCount(1)
        // A static scan reads every route from the code: all of them count.
        ->and(conflictDiagnose([$registered], 'static'))->toHaveCount(1);
});

it('reads the route from the code in a runtime scan, marked, and reports it', function () {
    // Under the command line the router registered nothing from `routes/shop.php`.
    Route::view('/', 'home');

    $problems = conflictProblems(conflictApp(), runtime: true);

    expect($problems)->toHaveCount(1)
        ->and($problems[0]['severity'])->toBe('low')
        ->and($problems[0]['file'])->toBe('routes/shop.php');
});

it('leaves out a config() condition whose key the code sets, which can differ between the two reads', function () {
    $set = "private function flip(): void { config(['shop.on' => false]); }";

    expect(conflictProblems(conflictApp("config('shop.on')", "config('shop.on')")))->toHaveCount(1)
        ->and(conflictProblems(conflictApp("config('shop.on')", "config('shop.on')", $set)))->toBe([])
        ->and(conflictProblems(conflictApp("config('shop.on')", "config('shop.on')", 'private function flip(): void { \Illuminate\Support\Facades\Config::set("shop.on", false); }')))->toBe([])
        // Another key is not the one set.
        ->and(conflictProblems(conflictApp("config('shop.other')", "config('shop.other')", $set)))->toHaveCount(1);
});

it('says the negated form once when the outer condition is the negated one', function () {
    $problems = conflictProblems(conflictApp('! shop_enabled()', 'shop_enabled()'));

    expect($problems)->toHaveCount(1)
        ->and($problems[0]['message'])->toContain('If shop_enabled() gives the same answer both times')
        ->and($problems[0]['message'])->toContain('read under ! shop_enabled()');
});

it('reports nothing for conditions Mapit cannot say answer the same each time', function (string $outer, string $inner) {
    expect(conflictProblems(conflictApp($outer, $inner)))->toBe([]);
})->with([
    'now' => ['now()', 'now()'],
    'a call on a call' => ["session()->pull('x')", "session()->pull('x')"],
    'a variable' => ['$a', '$a'],
    'another key' => ["config('a')", "config('b')"],
    'another literal' => ["config('m') === 'live'", "config('m') === 'beta'"],
]);

it('leaves out a conflict whose two conditions are on the same line', function () {
    $same = ['condition' => 'shop_enabled()', 'site' => ['file' => 'routes/shop.php', 'line' => 3], 'negation' => '! (shop_enabled())', 'negation_site' => ['file' => 'routes/shop.php', 'line' => 3]];

    expect(conflictDiagnose([conflictNode('/shop/x', 5, ['condition_conflict' => $same])]))->toBe([])
        ->and(conflictDiagnose([conflictNode('/shop/x', 5)]))->toHaveCount(1);
});
