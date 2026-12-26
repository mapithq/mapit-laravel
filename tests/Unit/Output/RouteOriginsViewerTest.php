<?php

use Mapit\Output\JsonWriter;
use Mapit\Scanner;
use Symfony\Component\Process\ExecutableFinder;

$withoutNode = fn (): bool => (new ExecutableFinder)->find('node') === null;

/** A route node as a graph holds it, for an invented shop. */
function originRoute(string $uri, array $meta = []): array
{
    return ['id' => "route:GET:/{$uri}", 'type' => 'route', 'label' => "GET /{$uri}", 'file' => null, 'line' => null, 'confidence' => 'certain', 'evidence' => [], 'meta' => $meta + ['uri' => "/{$uri}", 'methods' => ['GET']]];
}

function originGraph(array $nodes, array $sites = []): array
{
    return ['nodes' => $nodes, 'edges' => [], 'metadata' => $sites === [] ? [] : ['route_sites' => $sites]];
}

/** @return array{file: string, line: int} */
function line(string $file, int $line): array
{
    return ['file' => $file, 'line' => $line];
}

it('says where a route was registered, how many came from the line and what it reads', function () {
    $route = originRoute('admin/orders', ['registered_at' => line('routes/menu.php', 12), 'registered_via' => [line('bootstrap/app.php', 11)], 'registered_in_vendor' => false, 'dynamic' => true, 'generated_from' => ['kind' => 'database', 'table' => 'menu_items']]);
    $sites = [['file' => 'routes/menu.php', 'line' => 12, 'routes' => 120, 'kind' => 'database', 'table' => 'menu_items', 'guard' => ["Schema::hasTable('menu_items')"]]];

    ['detail' => $detail] = viewerText(originGraph([$route], $sites), $route['id']);

    expect($detail)->toContain('Registered at routes/menu.php:12 (one of 120 routes from this line)')
        ->toContain('Registered through bootstrap/app.php:11')
        ->toContain('Generated from the menu_items table.')
        ->toContain("Around it in the code: Schema::hasTable('menu_items')")
        ->toContain('Reading the code did not find this route. That does not prove that it is generated.')
        // Nothing of it is left as a raw key or as JSON.
        ->not->toContain('registered_at')->not->toContain('registered_in_vendor')->not->toContain('generated_from')->not->toContain('{"')
        ->not->toContain('package');
})->skip($withoutNode, 'Node is not installed');

it('counts a route at the classified site that reached its line, not at its own line', function () {
    $route = originRoute('blog', ['registered_at' => line('routes/modules/blog.php', 6), 'registered_via' => [line('routes/web.php', 13)], 'dynamic' => true]);
    $sites = [['file' => 'routes/web.php', 'line' => 13, 'routes' => 2, 'kind' => 'files', 'pattern' => "base_path('routes/modules/*.php')"]];

    ['detail' => $detail] = viewerText(originGraph([$route], $sites), $route['id']);

    expect($detail)->toContain("Registered at routes/modules/blog.php:6\n")
        ->toContain('One of 2 routes counted at routes/web.php:13')
        ->toContain("The code at routes/web.php:13 registers routes from files matched by base_path('routes/modules/*.php').")
        ->not->toContain('from this line');
})->skip($withoutNode, 'Node is not installed');

it('words each kind of site, and a site with no kind says nothing about a source', function (array $site, string $words) {
    $route = originRoute('a', ['registered_at' => line('routes/web.php', 9), 'dynamic' => true]);

    ['detail' => $detail] = viewerText(originGraph([$route], [['file' => 'routes/web.php', 'line' => 9, 'routes' => 1] + $site]), $route['id']);

    expect($detail)->toContain('(the only route from this line)');
    $words === ''
        ? expect($detail)->not->toContain('registers routes')
        : expect($detail)->toContain("The code at this line registers routes {$words}.");
})->with([
    'database with no table' => [['kind' => 'database'], 'from the database'],
    'config' => [['kind' => 'config', 'key' => 'shop.reports'], 'from the config key shop.reports'],
    'array' => [['kind' => 'array', 'count' => 3], 'from an array in the code (3 items)'],
    'files' => [['kind' => 'files'], 'from files it finds at run time'],
    'data file' => [['kind' => 'data_file', 'path' => 'resources/menu.json'], 'from the data file resources/menu.json'],
    'package' => [['kind' => 'package', 'provider' => 'App\\Providers\\ModuleProvider'], 'from route files that App\\Providers\\ModuleProvider loads'],
    'macro' => [['kind' => 'macro', 'macro' => 'shopResource'], 'with the route macro shopResource'],
    'attributes' => [['kind' => 'attributes', 'classes' => 2], 'from route attributes (2 classes)'],
    'folio' => [['kind' => 'folio', 'paths' => ["resource_path('pages')"]], "from Folio pages at resource_path('pages')"],
    'unknown' => [['kind' => 'unknown'], 'from a source Mapit could not identify'],
    'a kind this viewer does not know' => [['kind' => 'constructor'], '(kind: constructor)'],
    'no kind' => [[], ''],
])->skip($withoutNode, 'Node is not installed');

it('says when a package or the framework registered a route', function () {
    $shopkit = originRoute('shopkit/status', ['registered_at' => line('vendor/acme/shopkit/routes/shopkit.php', 7), 'registered_in_vendor' => true, 'registered_package' => 'acme/shopkit']);
    $up = originRoute('up', ['registered_by' => 'framework']);

    expect(viewerText(originGraph([$shopkit]), $shopkit['id'])['detail'])
        ->toContain('Registered at vendor/acme/shopkit/routes/shopkit.php:7')
        ->toContain('Registered in a package: acme/shopkit')
        ->and(viewerText(originGraph([$up]), $up['id'])['detail'])
        ->toContain('Registered by the framework: no line of the app or of a package did it.')
        ->not->toContain('Registered at');
})->skip($withoutNode, 'Node is not installed');

it('lists on a table the lines that register routes from it', function () {
    $table = ['id' => 'table:menu_items', 'type' => 'table', 'label' => 'menu_items', 'file' => null, 'line' => null, 'confidence' => 'certain', 'evidence' => [], 'meta' => ['feeds_routes' => ['routes/admin.php:4', 'routes/menu.php:12']]];
    $sites = [
        ['file' => 'routes/menu.php', 'line' => 12, 'routes' => 120, 'kind' => 'database', 'table' => 'menu_items'],
        ['file' => 'routes/admin.php', 'line' => 4, 'routes' => 0, 'kind' => 'database', 'table' => 'menu_items'],
    ];

    expect(viewerText(originGraph([$table], $sites), 'table:menu_items')['detail'])
        ->toContain("Routes registered from this table\nroutes/admin.php:4 no route counted in this run\nroutes/menu.php:12 120 routes in this run")
        ->not->toContain('feeds_routes');
})->skip($withoutNode, 'Node is not installed');

it('groups the dynamic routes by the line that registered them, the line with the most first', function () {
    $at = fn (string $uri, int $line, bool $dynamic = true): array => originRoute($uri, ['registered_at' => line('routes/web.php', $line)] + ($dynamic ? ['dynamic' => true] : []));
    $sites = [['file' => 'routes/web.php', 'line' => 30, 'routes' => 2, 'kind' => 'config', 'key' => 'shop.reports'], ['file' => 'routes/web.php', 'line' => 9, 'routes' => 1]];

    ['tree' => $tree] = viewerText(originGraph([$at('a', 9), $at('b', 30), $at('c', 30), $at('home', 2, false)], $sites));

    expect($tree)->toContain("Dynamic routes by registration site (2)\nroutes/web.php:30 from the config key shop.reports (2)\n")
        ->toContain("routes/web.php:9 (1)\n")
        ->not->toContain('routes/web.php:2 ');
})->skip($withoutNode, 'Node is not installed');

it('says nothing about origins for a graph without these keys', function () {
    $route = originRoute('admin/orders');
    $table = ['id' => 'table:orders', 'type' => 'table', 'label' => 'orders', 'file' => null, 'line' => null, 'confidence' => 'certain', 'evidence' => [], 'meta' => []];
    $graph = originGraph([$route, $table]);

    ['detail' => $detail, 'tree' => $tree] = viewerText($graph, $route['id']);

    expect($detail)->toContain('GET /admin/orders')->not->toContain('Regist')->not->toContain('did not find')
        ->and($tree)->not->toContain('registration site')
        ->and(viewerText($graph, 'table:orders')['detail'])->not->toContain('Routes registered');
})->skip($withoutNode, 'Node is not installed');

it('says for a static scan what feeds routes, with no count, no origin and no group', function () {
    $result = Scanner::staticOnly()->scan(__DIR__.'/../../Fixtures/apps/route-origins');
    $graph = json_decode((new JsonWriter)->encode($result->graph, $result->metadata), true);

    ['detail' => $table, 'tree' => $tree] = viewerText($graph, 'table:menu_items');
    $home = viewerText($graph, 'route:GET:/')['detail'];

    expect($table)->toContain("Routes registered from this table\nroutes/menu.php:9Around it in the code")
        ->toContain("Around it in the code: Schema::hasTable('menu_items')")
        ->not->toContain('in this run')
        ->and($home)->not->toContain('Regist')
        ->and($tree)->not->toContain('registration site')
        ->and(viewerText($graph)['unresolved'])->toContain("route('admin.orders.export') has no route with this name. This app registers routes from the menu_items table (routes/menu.php:9) and has 3 other places that generate routes; the name may be one of them, and Mapit cannot check it from the code.");
})->skip($withoutNode, 'Node is not installed');

/** A graph with one missing route name, and the sites of an app that generates routes. */
function missingName(array $target, array $sites = [], array $metadata = []): array
{
    $entry = ['kind' => 'placeholder', 'id' => 'route:?:shop.export', 'target' => ['by' => 'name', 'value' => 'shop.export'] + $target, 'evidence' => []];

    return ['nodes' => [], 'edges' => [], 'metadata' => $metadata + ['unresolved' => [$entry]] + ($sites === [] ? [] : ['route_sites' => $sites])];
}

const MISSING = "route('shop.export') has no route with this name.";

it('words a name that may be generated as the doctor does, by scan mode and kind of site', function (array $site, string $mode, string $words) {
    $sites = [['file' => 'routes/menu.php', 'line' => 9] + $site];
    $target = ['reason' => 'may_be_generated', 'site' => ['file' => 'routes/menu.php', 'line' => 9, 'kind' => $site['kind']]];

    expect(viewerText(missingName($target, $sites, ['scan_mode' => $mode]))['unresolved'])->toContain(MISSING.' '.$words);
})->with([
    'booted, table' => [['kind' => 'database', 'table' => 'menu_items'], 'runtime', 'This app registers routes from the menu_items table (routes/menu.php:9); the name may come from a row that is missing in this environment.'],
    'booted, config' => [['kind' => 'config', 'key' => 'shop.reports'], 'runtime', 'This app registers routes from the config key shop.reports (routes/menu.php:9); the name may come from an entry that is missing in this environment.'],
    'booted, macro' => [['kind' => 'macro', 'macro' => 'shopResource'], 'runtime', 'This app registers routes with the route macro shopResource (routes/menu.php:9); the name may be registered there.'],
    'booted, unknown' => [['kind' => 'unknown'], 'runtime', 'Routes are generated at routes/menu.php:9.'],
    'code only, table' => [['kind' => 'database', 'table' => 'menu_items'], 'static', 'This app registers routes from the menu_items table (routes/menu.php:9); the name may be one of them, and Mapit cannot check it from the code.'],
    'code only, unknown' => [['kind' => 'unknown'], 'static', 'Routes are generated at routes/menu.php:9, which Mapit cannot check from the code.'],
])->skip($withoutNode, 'Node is not installed');

it('points at the data another site reads when the site named reads none', function () {
    $sites = [['file' => 'routes/web.php', 'line' => 3, 'kind' => 'array'], ['file' => 'routes/web.php', 'line' => 8, 'kind' => 'config', 'key' => 'shop.reports']];
    $target = ['reason' => 'may_be_generated', 'site' => ['file' => 'routes/web.php', 'line' => 3, 'kind' => 'array']];

    expect(viewerText(missingName($target, $sites))['unresolved'])
        ->toContain('(routes/web.php:3) and has 1 other place that generates routes; the name may be registered there. Some routes come from data (routes/web.php:8): check that it exists in this environment.');
})->skip($withoutNode, 'Node is not installed');

it('says the routes are cached instead of naming a site', function () {
    $target = ['reason' => 'may_be_generated', 'site' => ['file' => 'routes/menu.php', 'line' => 9, 'kind' => 'database']];

    expect(viewerText(missingName($target, [], ['route_origins' => ['mode' => 'cached', 'untraced' => 0]]))['unresolved'])
        ->toContain(MISSING.' Routes are cached (php artisan route:cache), so the cache may be older than the code.')
        ->not->toContain('registers routes');
})->skip($withoutNode, 'Node is not installed');

it('reads a missing name as before without the reason or without a site', function (array $target) {
    $sites = [['file' => 'routes/menu.php', 'line' => 9, 'kind' => 'database', 'table' => 'menu_items']];

    expect(viewerText(missingName($target, $sites))['unresolved'])->toBe(MISSING." \n");
})->with([
    'an older graph' => [[]],
    'another reason' => [['reason' => 'no_route_anywhere', 'site' => ['file' => 'routes/menu.php', 'line' => 9]]],
    'no site' => [['reason' => 'may_be_generated']],
])->skip($withoutNode, 'Node is not installed');

it('writes the values of a missing name as text, never as markup', function () {
    $hostile = '<img src=x onerror=alert(1)>';
    $target = ['reason' => 'may_be_generated', 'site' => ['file' => $hostile, 'line' => 1, 'kind' => 'config']];
    $sites = [['file' => $hostile, 'line' => 1, 'kind' => 'config', 'key' => $hostile]];

    ['unresolved' => $list, 'unresolvedTags' => $tags] = viewerText(missingName($target, $sites));

    expect(substr_count($list, $hostile))->toBe(2)
        ->and($tags)->not->toContain('img');
})->skip($withoutNode, 'Node is not installed');

it('writes values from the graph as text, never as markup', function () {
    $hostile = '<img src=x onerror=alert(1)>';
    $route = originRoute('a', ['registered_at' => line($hostile, 1), 'registered_in_vendor' => true, 'registered_package' => $hostile, 'registered_by' => 'framework', 'dynamic' => true]);
    $sites = [['file' => $hostile, 'line' => 1, 'routes' => 1, 'kind' => 'config', 'key' => $hostile, 'guard' => [$hostile]]];

    ['detail' => $detail, 'detailTags' => $tags] = viewerText(originGraph([$route], $sites), $route['id']);

    expect(substr_count($detail, $hostile))->toBeGreaterThan(3)
        ->and($tags)->not->toContain('img');
})->skip($withoutNode, 'Node is not installed');
