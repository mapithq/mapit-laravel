<?php

use Illuminate\Routing\Router;
use Mapit\Doctor\Doctor;
use Mapit\Extractors\BladeExtractor;
use Mapit\Extractors\ControllerExtractor;
use Mapit\Extractors\RouteExtractor;
use Mapit\Routes\RuntimeRouteReader;
use Mapit\Scanner;
use Mapit\Support\ProjectFiles;

/*
 * A route name with no route in an app that generates routes (ADR 0042, "Names that may be generated").
 * The app is invented and written to a temporary directory for each case.
 */

const GENERATED_DATABASE = "foreach (\\App\\Models\\MenuItem::all() as \$item) {\n    Route::view(\$item->url, 'home')->name(\$item->route_name);\n}\n";

const GENERATED_VIEW = "<a href=\"{{ route('home') }}\">Home</a>\n<a href=\"{{ route('admin.orders.export') }}\">Export</a>\n";

const GENERATED_CONTROLLER = <<<'PHP'
<?php

namespace App\Http\Controllers;

class OrderController
{
    public function store()
    {
        return redirect()->route('admin.orders.done');
    }
}
PHP;

/** @param  array<string, string>  $files  path => contents, over the base app */
function generatedRoutesApp(string $sites, array $files = []): string
{
    $root = sys_get_temp_dir().'/mapit-generated-'.bin2hex(random_bytes(6));
    $files += [
        'composer.json' => json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]]),
        'routes/web.php' => "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::view('/', 'home')->name('home');\nRoute::post('orders', [\\App\\Http\\Controllers\\OrderController::class, 'store'])->name('orders.store');\n".$sites,
        'app/Models/MenuItem.php' => "<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nclass MenuItem extends Model {}\n",
        'app/Http/Controllers/OrderController.php' => GENERATED_CONTROLLER,
        'resources/views/home.blade.php' => GENERATED_VIEW,
    ];
    foreach ($files as $path => $contents) {
        is_dir(dirname("{$root}/{$path}")) || mkdir(dirname("{$root}/{$path}"), 0755, true);
        file_put_contents("{$root}/{$path}", $contents);
    }

    return $root;
}

/** @return array{metadata: array, targets: array<string, array>, root: string} */
function generatedScan(string $sites, array $files = [], ?Scanner $scanner = null): array
{
    $root = generatedRoutesApp($sites, $files);
    test()->generated = [...test()->generated, $root];
    $metadata = ($scanner ?? Scanner::staticOnly())->scan($root, 'shop')->metadata;

    return ['metadata' => $metadata, 'targets' => array_column($metadata['unresolved'], 'target', 'id'), 'root' => $root];
}

/**
 * The doctor on a static graph, told how the routes were read.
 *
 * @return array<string, array> problems about a route name, by file
 */
function generatedProblems(array $scan, ?string $scanMode = null, ?array $sites = null, bool $cached = false): array
{
    $result = Scanner::staticOnly()->scan($scan['root'], 'shop');
    $problems = (new Doctor)->diagnose(
        $result->graph, $result->metadata['unresolved'], ProjectFiles::for($scan['root']),
        $scanMode ?? 'static', $sites ?? $result->metadata['route_sites'] ?? [], $cached,
    );

    return generatedNameProblems(array_map(static fn ($p): array => $p->toArray(), $problems));
}

/** @return array<string, array> */
function generatedNameProblems(array $problems): array
{
    $named = array_filter($problems, static fn (array $p): bool => str_contains($p['message'], "route('"));

    return array_column($named, null, 'file');
}

beforeEach(function () {
    $this->generated = [];
});

afterEach(function () {
    foreach ($this->generated as $root) {
        removeTree($root);
    }
});

const GENERATED_PAGE = 'resources/views/home.blade.php';
const GENERATED_ACTION = 'app/Http/Controllers/OrderController.php';

it('leaves an app with no generating site as it was', function () {
    $scan = generatedScan('');

    expect($scan['metadata'])->not->toHaveKey('route_sites')
        ->and($scan['targets']['route:?:admin.orders.export'])->toBe(['by' => 'name', 'value' => 'admin.orders.export']);

    foreach (['static', 'runtime'] as $mode) {
        $problems = generatedProblems($scan, $mode);
        expect($problems[GENERATED_PAGE])->toMatchArray([
            'code' => 'broken_link', 'severity' => 'high',
            'message' => "\"Export\" points to route('admin.orders.export'), which does not exist: the page fails to render.",
        ])->and($problems[GENERATED_ACTION])->toMatchArray([
            'code' => 'unresolved', 'severity' => 'medium',
            'message' => "route('admin.orders.done') has no route with this name: it throws when this line runs.",
        ]);
    }
});

it('gives a missing name the generating site as its reason', function () {
    $scan = generatedScan(GENERATED_DATABASE);

    foreach (['admin.orders.export', 'admin.orders.done'] as $name) {
        expect($scan['targets']["route:?:{$name}"])->toBe([
            'by' => 'name', 'value' => $name, 'reason' => 'may_be_generated',
            'site' => ['file' => 'routes/web.php', 'line' => 8, 'kind' => 'database'],
        ]);
    }
});

it('is medium in a static scan, since Mapit cannot check', function () {
    $scan = generatedScan(GENERATED_DATABASE);
    $problems = generatedNameProblems($scan['metadata']['problems']);

    expect($problems[GENERATED_PAGE])->toMatchArray(['code' => 'unresolved', 'severity' => 'medium', 'line' => 2])
        ->and($problems[GENERATED_PAGE]['message'])->toBe("\"Export\" points to route('admin.orders.export'), which none of the routes read from the code has. This app registers routes from the `menu_items` table (routes/web.php:8); the name may be one of them, and Mapit cannot check it from the code.")
        ->and($problems[GENERATED_PAGE]['fix'])->toContain('Check that the source has this entry in your environment, or fix the name.')
        ->and($problems[GENERATED_ACTION])->toMatchArray(['code' => 'unresolved', 'severity' => 'medium']);
});

it('keeps the severity when the app was booted, and says to check the data', function () {
    $problems = generatedProblems(generatedScan(GENERATED_DATABASE), 'runtime');

    expect($problems[GENERATED_PAGE])->toMatchArray(['code' => 'broken_link', 'severity' => 'high'])
        ->and($problems[GENERATED_PAGE]['message'])->toBe("\"Export\" points to route('admin.orders.export'), which has no route in this scan: the page fails to render. This app registers routes from the `menu_items` table (routes/web.php:8); the name may come from a row that is missing in this environment.")
        ->and($problems[GENERATED_PAGE]['fix'])->toBe('Check that the data exists in this environment (the `menu_items` table), or fix the name.')
        ->and($problems[GENERATED_ACTION])->toMatchArray(['code' => 'unresolved', 'severity' => 'medium'])
        ->and($problems[GENERATED_ACTION]['message'])->toContain('it throws when this line runs', 'may come from a row');
});

it('reports each missing name once, whoever asks for it', function (bool $booted, string $sites) {
    $controller = str_replace('admin.orders.done', 'admin.orders.export', GENERATED_CONTROLLER);
    $scan = generatedScan($sites, ['app/Http/Controllers/OrderController.php' => $controller]);
    $result = Scanner::staticOnly()->scan($scan['root'], 'shop');

    $problems = (new Doctor)->diagnose(
        $result->graph, $result->metadata['unresolved'], ProjectFiles::for($scan['root']),
        $booted ? 'runtime' : 'static', $result->metadata['route_sites'] ?? [],
    );

    // The link and the redirect ask for one name: the link reports it, the unresolved check stays silent.
    expect(array_values(array_filter($problems, static fn ($p): bool => str_contains($p->message, "route('admin.orders.export')"))))->toHaveCount(1);
})->with(['code only' => [false], 'booted' => [true]])->with(['with a site' => [GENERATED_DATABASE], 'without one' => ['']]);

it('words each kind of site', function (array $site, string $source, bool $data) {
    $scan = generatedScan(GENERATED_DATABASE);
    $sites = [['file' => 'routes/web.php', 'line' => 8, ...$site]];

    $static = generatedProblems($scan, 'static', $sites)[GENERATED_PAGE];
    $booted = generatedProblems($scan, 'runtime', $sites)[GENERATED_PAGE];

    expect($static['severity'])->toBe('medium')
        ->and($static['message'])->toContain($source, '(routes/web.php:8)')
        ->and($booted['severity'])->toBe('high')
        ->and($booted['message'])->toContain($source)
        ->and(str_contains($booted['fix'], 'data exists in this environment'))->toBe($data);
})->with([
    'database' => [['kind' => 'database', 'table' => 'menu_items'], 'from the `menu_items` table', true],
    'database, table not known' => [['kind' => 'database'], 'from the database', true],
    'config' => [['kind' => 'config', 'key' => 'shop.reports'], 'from config key shop.reports', true],
    'config, key not known' => [['kind' => 'config'], 'from configuration', true],
    'data file' => [['kind' => 'data_file', 'path' => "base_path('pages.json')"], "from the data file base_path('pages.json')", true],
    'data file, path not known' => [['kind' => 'data_file'], 'from a data file', true],
    'array' => [['kind' => 'array', 'count' => 3], 'from an array in the code', false],
    'files' => [['kind' => 'files', 'pattern' => "base_path('routes/modules/*.php')"], "from route files matched by base_path('routes/modules/*.php')", false],
    'files, pattern not known' => [['kind' => 'files'], 'from files it finds at run time', false],
    'macro' => [['kind' => 'macro', 'macro' => 'shopResource'], 'with the route macro `shopResource`', false],
    'package' => [['kind' => 'package', 'provider' => 'App\\Providers\\ModuleServiceProvider'], 'from route files that App\\Providers\\ModuleServiceProvider loads', false],
    'attributes' => [['kind' => 'attributes', 'classes' => 4], 'from route attributes', false],
    'folio' => [['kind' => 'folio', 'paths' => ["resource_path('views/pages')"]], 'from Folio pages', false],
]);

it('says only that routes are generated there for an unknown site', function () {
    $scan = generatedScan(GENERATED_DATABASE);
    $sites = [['file' => 'routes/web.php', 'line' => 8, 'kind' => 'unknown']];

    foreach (['static', 'runtime'] as $mode) {
        $problem = generatedProblems($scan, $mode, $sites)[GENERATED_PAGE];
        expect($problem['message'])->toContain('Routes are generated at routes/web.php:8')
            ->not->toContain('may ')->not->toContain('data');
    }
});

it('reads the kinds of a scanned app into the message', function (string $code, array $files, string $source) {
    $problem = generatedNameProblems(generatedScan($code, $files)['metadata']['problems'])[GENERATED_PAGE];

    expect($problem['severity'])->toBe('medium')->and($problem['message'])->toContain($source);
})->with([
    'config' => ["foreach (config('shop.reports') as \$key) {\n    Route::view(\"reports/{\$key}\", 'home');\n}\n", [], 'from config key shop.reports (routes/web.php:8)'],
    'files' => ["foreach (glob(base_path('routes/modules/*.php')) as \$file) {\n    require \$file;\n}\n", [], "from route files matched by base_path('routes/modules/*.php') (routes/web.php:8)"],
    'unknown' => ["foreach (app('menu')->all() as \$page) {\n    Route::view(\$page, 'home');\n}\n", [], 'Routes are generated at routes/web.php:8'],
]);

it('names the first site of route_sites that has a kind, and counts the others', function () {
    $scan = generatedScan(GENERATED_DATABASE);
    $sites = [
        ['file' => 'routes/admin.php', 'line' => 3, 'routes' => 9],
        ['file' => 'routes/web.php', 'line' => 20, 'routes' => 4, 'kind' => 'macro', 'macro' => 'shopResource'],
        ['file' => 'routes/menu.php', 'line' => 9, 'routes' => 0, 'kind' => 'database', 'table' => 'menu_items'],
    ];

    $problem = generatedProblems($scan, 'runtime', $sites)[GENERATED_PAGE];

    expect($problem['message'])->toContain('`shopResource` (routes/web.php:20) and has 1 other place that generates routes')
        // The named site reads no data, but another one does.
        ->toContain('Some routes come from data (routes/menu.php:9): check that it exists in this environment.')
        ->not->toContain('routes/admin.php');
});

it('replaces computed_no_route for a name an app wrapper built', function () {
    $files = [
        'composer.json' => json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/'], 'files' => ['app/helpers.php']]]),
        'app/helpers.php' => "<?php\n\nfunction shopRoute(\$name)\n{\n    return route('admin.'.\$name);\n}\n\nfunction shopGuardedRoute(\$name)\n{\n    return Route::has('admin.'.\$name) ? route('admin.'.\$name) : '';\n}\n",
        'resources/views/home.blade.php' => "<a href=\"{{ shopRoute('orders.export') }}\">Export</a>\n<a href=\"{{ shopGuardedRoute('orders.print') }}\">Print</a>\n",
    ];

    $without = generatedScan('', $files);
    $with = generatedScan(GENERATED_DATABASE, $files);

    expect($without['targets']['route:?:admin.orders.export']['reason'])->toBe('computed_no_route')
        ->and($with['targets']['route:?:admin.orders.export']['reason'])->toBe('may_be_generated')
        ->and($with['targets']['route:?:admin.orders.print']['reason'])->toBe('may_be_generated')
        ->and(generatedProblems($with, 'runtime')[GENERATED_PAGE])->toMatchArray(['severity' => 'high', 'line' => 1]);

    // A guarded link is an empty link, not an exception: a site adds no problem for it, as before.
    $names = static fn (array $scan): array => array_values(array_filter(
        $scan['metadata']['problems'], static fn (array $p): bool => str_contains($p['message'], 'admin.orders.print'),
    ));
    expect($names($with))->toBe([])->and($names($without))->toBe([]);
});

it('gives the route cache hint instead, at the same severity', function (string $sites) {
    $scan = generatedScan($sites);

    $problems = generatedProblems($scan, 'runtime', null, cached: true);

    expect($problems[GENERATED_PAGE])->toMatchArray(['code' => 'broken_link', 'severity' => 'high'])
        ->and($problems[GENERATED_PAGE]['message'])->toContain("route('admin.orders.export')", 'Routes are cached')
        ->not->toContain('menu_items')
        ->and($problems[GENERATED_PAGE]['fix'])->toStartWith('Run php artisan route:clear and scan again.')
        ->and($problems[GENERATED_ACTION])->toMatchArray(['code' => 'unresolved', 'severity' => 'medium'])
        ->and($problems[GENERATED_ACTION]['fix'])->toStartWith('Run php artisan route:clear and scan again.');
})->with(['with a site' => [GENERATED_DATABASE], 'without one' => ['']]);

it('is medium when the app could not boot', function () {
    $router = Mockery::mock(Router::class);
    $router->shouldReceive('getMiddlewareGroups')->andThrow(new RuntimeException('no database'));
    $root = generatedRoutesApp(GENERATED_DATABASE);
    $this->generated = [...$this->generated, $root];
    $scanner = new Scanner([new RouteExtractor(new RuntimeRouteReader($router, $root)), new ControllerExtractor, new BladeExtractor]);

    $metadata = $scanner->scan($root)->metadata;

    expect($metadata['scan_mode'])->toBe('static')
        ->and(generatedNameProblems($metadata['problems'])[GENERATED_PAGE]['severity'])->toBe('medium');
});

it('leaves a name built at run time, and a name that has a route, as they were', function () {
    $view = "<script>axios.get(route(`admin.\${kind}.index`))</script>\n<form method=\"POST\" action=\"{{ route('orders.item') }}\">@csrf @method('DELETE')</form>\n";
    $routes = "Route::view('item', 'home')->name('orders.item');\nRoute::post('items', [\\App\\Http\\Controllers\\OrderController::class, 'store'])->name('orders.item');\n";

    $scan = generatedScan($routes.GENERATED_DATABASE, ['resources/views/home.blade.php' => $view]);
    $others = array_diff_key($scan['targets'], ['route:?:admin.orders.done' => true]);

    expect($others)->not->toBe([]);
    foreach ($others as $id => $target) {
        expect($target)->not->toHaveKey('reason', message: $id);
    }
});

// No route name is low without a site (a link is high, another reference medium); a link by URI is, and stays so.
it('raises nothing that is low without a site', function (string $sites) {
    $scan = generatedScan($sites, ['resources/views/home.blade.php' => "<a href=\"/nowhere\">Nowhere</a>\n"]);

    $problems = array_values(array_filter($scan['metadata']['problems'], static fn (array $p): bool => str_contains($p['message'], '/nowhere')));

    expect(array_column($problems, 'severity'))->toBe(['low'])
        ->and($scan['targets']['route:?:/nowhere'])->not->toHaveKey('reason');
})->with(['with a site' => [GENERATED_DATABASE], 'without one' => ['']]);
