<?php

use Mapit\Doctor\Doctor;
use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Scanner;
use Mapit\ScanResult;
use Mapit\Support\ProjectFiles;

/*
 * Relative hrefs, and root paths on a page of a known domain (ADR 0034). The `multi-domain` fixture is
 * the ground truth; other cases are small invented apps written to a temporary folder.
 */

afterEach(function () {
    if (! isset($this->root) || ! is_dir($this->root)) {
        return;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($this->root);
});

/**
 * @param  string  $routes  the body of `routes/web.php`
 * @param  array<string, string>  $files  path => contents
 */
function relativeApp(object $test, string $routes, array $files): ScanResult
{
    $test->root = sys_get_temp_dir().'/mapit-relative-'.bin2hex(random_bytes(6));
    $files['routes/web.php'] = "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n{$routes}\n";
    foreach ($files as $path => $contents) {
        @mkdir(dirname("{$test->root}/{$path}"), 0777, true);
        file_put_contents("{$test->root}/{$path}", $contents);
    }

    return Scanner::staticOnly()->scan($test->root);
}

/** @return array<string, string> `from|to` => `confidence via` */
function relativeLinks(ScanResult $scan): array
{
    $links = [];
    foreach ($scan->graph->edges() as $edge) {
        if ($edge->type === EdgeType::NavigatesTo || $edge->type === EdgeType::SubmitsTo) {
            $links["{$edge->from}|{$edge->to}"] = trim($edge->confidence->value.' '.($edge->meta['via'] ?? ''));
        }
    }
    ksort($links);

    return $links;
}

it('links the multi-domain fixture exactly as its ground truth says', function () {
    $scan = Scanner::staticOnly()->scan(__DIR__.'/../../Fixtures/apps/multi-domain');

    // A Windows checkout has CRLF line endings.
    $expected = str_replace("\r\n", "\n", file_get_contents(__DIR__.'/../../Fixtures/apps/multi-domain/EXPECTED.md'));
    preg_match('/^### `navigates_to`(.*?)^Why each row/ms', $expected, $section);
    preg_match_all('/^\| `(ui_element:[^`]+)` \| `([^`]+)` \| (certain|inferred) \| (.*) \|$/m', $section[1], $rows, PREG_SET_ORDER);

    $want = $got = [];
    foreach ($rows as [, $from, $to, $confidence, $meta]) {
        preg_match('/`via` ([a-z-]+)/', $meta, $via);
        preg_match('/`base_route` `([^`]+)`/', $meta, $base);
        preg_match('/`href` ([^ ,]+)/', $meta, $href);
        $want["{$from}|{$to}"] = [$confidence, $via[1] ?? null, $base[1] ?? null, str_contains($meta, '`relative` true'), $href[1] ?? null];
    }
    foreach ($scan->graph->edges() as $edge) {
        if ($edge->type === EdgeType::NavigatesTo) {
            $key = "{$edge->from}|{$edge->to}";
            // The table names `href` only on the rows where it says something.
            $got[$key] = [$edge->confidence->value, $edge->meta['via'] ?? null, $edge->meta['base_route'] ?? null, $edge->meta['relative'] ?? false,
                isset($want[$key][4]) ? ($edge->meta['href'] ?? null) : null];
        }
    }
    ksort($want);
    ksort($got);
    expect($rows)->toHaveCount(16)->and($got)->toBe($want);

    $placeholder = $scan->graph->node('route:?:/pricing');
    expect($placeholder->meta['domain'])->toBe('shop.example.test')
        ->and($placeholder->meta['base'])->toBe('/{locale}/v2/products')
        ->and($scan->graph->node('route:?:/login')->meta)->not->toHaveKey('domain')
        ->and($scan->graph->node('route:?:/login')->meta['base'])->toBe('/');

    $targets = array_column(array_filter($scan->metadata['unresolved'], static fn (array $u): bool => $u['kind'] === 'placeholder'), 'target', 'id');
    expect($targets['route:?:/pricing'])->toBe(['by' => 'uri', 'value' => '/pricing', 'domain' => 'shop.example.test', 'base' => '/{locale}/v2/products', 'relative' => true, 'path' => '/{locale}/v2/pricing'])
        ->and($targets['route:?:/login'])->toBe(['by' => 'uri', 'value' => '/login', 'base' => '/', 'relative' => true]);
});

it('is certain for one base, from a view a controller renders through a layout, three levels up', function () {
    $scan = relativeApp($this, "Route::get('/admin/orders', [App\\Http\\Controllers\\OrderController::class, 'index']);\nRoute::view('/admin/help', 'help');\nRoute::post('/admin/orders/approve', fn () => 'x');", [
        'app/Http/Controllers/OrderController.php' => "<?php\nnamespace App\\Http\\Controllers;\nclass OrderController { public function index() { return view('orders/index'); } }\n",
        'resources/views/orders/index.blade.php' => "@include('a')",
        'resources/views/a.blade.php' => "@include('b')",
        'resources/views/b.blade.php' => "@include('c')",
        'resources/views/c.blade.php' => "<a href=\"help\">x</a>\n<form method=\"POST\" action=\"orders/approve\"><button>Approve</button></form>",
        'resources/views/help.blade.php' => '',
    ]);

    expect(relativeLinks($scan))->toBe([
        'ui_element:c:button:POST:/orders/approve|route:POST:/admin/orders/approve' => 'certain relative',
        'ui_element:c:link:GET:/help|route:GET:/admin/help' => 'certain relative',
    ]);
});

it('is certain when several bases give one route, and unresolved past three routes', function () {
    $routes = '';
    $views = ['resources/views/nav.blade.php' => "<a href=\"/faq\">x</a>\n<a href=\"faq\">y</a>\n<a href=\"/up\">z</a>"];
    foreach (['a', 'b', 'c', 'd'] as $section) {
        $routes .= "Route::view('/{$section}/page', '{$section}');\nRoute::view('/{$section}/faq', 'faq');\n";
        $views["resources/views/{$section}.blade.php"] = "@include('nav')";
    }
    $scan = relativeApp($this, $routes."Route::view('/faq', 'faq');\nRoute::view('/up', 'faq');", $views + ['resources/views/faq.blade.php' => '<a href="up">x</a>']);

    expect(relativeLinks($scan))->toBe([
        // the faq page is served under five folders, each with another `up`: only the root has one
        'ui_element:faq:link:GET:/up|route:GET:/up' => 'inferred relative',
        'ui_element:nav:link:GET:/faq|route:GET:/faq' => 'certain',
        'ui_element:nav:link:GET:/faq~2|route:?:/faq' => 'inferred',
        'ui_element:nav:link:GET:/up|route:GET:/up' => 'certain',
    ]);
});

it('leaves url() and route() alone: they make root URLs', function () {
    $scan = relativeApp($this, "Route::view('/shop/home', 'a');\nRoute::view('/faq', 'b')->name('faq');", [
        'resources/views/a.blade.php' => "<a href=\"{{ url('faq') }}\">x</a>\n<a href=\"{{ route('faq') }}\">y</a>",
    ]);

    expect(array_values(relativeLinks($scan)))->toBe(['certain', 'certain']);
});

it('resolves the written branches of a ternary against the page', function () {
    $scan = relativeApp($this, "Route::view('/shop/home', 'a');\nRoute::view('/shop/faq', 'b');", [
        'resources/views/a.blade.php' => "<a href=\"{{ \$x ? 'faq' : 'home' }}\">x</a>",
    ]);

    expect(array_values(relativeLinks($scan)))->toBe(['inferred ternary', 'inferred ternary']);
});

it('leaves relative links unresolved on a document with a base tag', function () {
    $scan = relativeApp($this, "Route::view('/shop/home', 'home');\nRoute::view('/shop/faq', 'faq');", [
        'resources/views/layout.blade.php' => "@include('head')\n@include('nav')",
        'resources/views/head.blade.php' => '<base href="/app/">',
        'resources/views/nav.blade.php' => "<a href=\"faq\">x</a>\n<a href=\"/shop/faq\">y</a>",
        'resources/views/home.blade.php' => "@extends('layout')",
        'resources/views/faq.blade.php' => '<!-- <base href="/app/"> --><a href="home">x</a>',
    ]);

    expect(relativeLinks($scan))->toBe([
        'ui_element:faq:link:GET:/home|route:GET:/shop/home' => 'certain relative',
        'ui_element:nav:link:GET:/faq|route:?:/faq' => 'inferred',
        'ui_element:nav:link:GET:/shop/faq|route:GET:/shop/faq' => 'certain',
    ]);
    $targets = array_column($scan->metadata['unresolved'], 'target', 'id');
    expect($targets['route:?:/faq'])->toBe(['by' => 'uri', 'value' => '/faq', 'reason' => 'base-tag', 'relative' => true]);
});

it('serves a page with and without an optional last parameter', function () {
    $scan = relativeApp($this, "Route::view('/shop/list/{page?}', 'a');\nRoute::view('/shop/faq', 'b');\nRoute::view('/shop/list/faq', 'b');", [
        'resources/views/a.blade.php' => '<a href="faq">x</a>',
    ]);

    expect(array_values(relativeLinks($scan)))->toBe(['inferred relative', 'inferred relative']);
});

it('takes no base from a route whose prefix cannot be read', function () {
    $scan = relativeApp($this, "Route::prefix(app_prefix())->group(fn () => Route::view('/offers', 'a'));\nRoute::view('/{locale}/faq', 'b');", [
        'resources/views/a.blade.php' => '<a href="faq">x</a>',
    ]);

    expect(array_values(relativeLinks($scan)))->toBe(['inferred'])
        ->and(array_keys(relativeLinks($scan)))->toBe(['ui_element:a:link:GET:/faq|route:?:/faq']);
});

it('resolves a relative redirect against its own route', function () {
    $scan = relativeApp($this, "Route::domain('admin.example.test')->group(function () {\n    Route::redirect('/panel/start', 'home');\n    Route::view('/panel/home', 'a');\n});\nRoute::view('/home', 'a');\nRoute::redirect('/panel/gone', 'nothing');", []);

    $from = 'route:DELETE|GET|OPTIONS|PATCH|POST|PUT';
    expect(relativeLinks($scan))->toBe([
        "{$from}:/panel/gone|route:?:/nothing" => 'inferred redirect',
        "{$from}:admin.example.test/panel/start|route:GET:admin.example.test/panel/home" => 'certain redirect',
    ]);
    $edge = array_values(array_filter($scan->graph->edges(), static fn (Edge $e): bool => str_ends_with($e->to, '/panel/home') && $e->type === EdgeType::NavigatesTo))[0];
    expect($edge->meta)->toMatchArray(['href' => 'home', 'relative' => true, 'base_route' => "{$from}:admin.example.test/panel/start"]);
});

it('keeps an Inertia link of a page on one domain off another', function () {
    $scan = relativeApp($this, "Route::domain('shop.example.test')->group(fn () => Route::inertia('/', 'Home'));\nRoute::domain('admin.example.test')->group(function () {\n    Route::view('/users', 'a');\n    Route::view('/orders', 'a');\n});", [
        'composer.json' => '{"require":{"inertiajs/inertia-laravel":"^2.0"}}',
        'package.json' => '{"dependencies":{"@inertiajs/vue3":"^2.0","vue":"^3.0"}}',
        'resources/js/Pages/Home.vue' => "<script setup>\nimport Nav from '../Components/Nav.vue'\n</script>\n<template>\n  <Nav />\n</template>\n",
        'resources/js/Components/Nav.vue' => "<script setup>\nimport { Link } from '@inertiajs/vue3'\n</script>\n<template>\n  <Link href=\"/users\">A</Link>\n  <Link :href=\"`/orders?tab=\${tab}`\">B</Link>\n</template>\n",
    ]);

    expect(array_keys(relativeLinks($scan)))->toBe(['ui_element:inertia::@/Components/Nav.vue:link:GET:/users|route:?:/users']);
});

/** A Vue page at `$url` that holds one `<Link>` or script visit: `confidence via` of the edge it gets. */
function inertiaRelative(object $test, string $url, string $markup, string $to): ?string
{
    $scan = relativeApp($test, <<<PHP
        Route::inertia('{$url}', 'Page');
        Route::get('/settings', fn () => 'ok');
        Route::get('/admin/settings', fn () => 'ok');
        Route::get('/admin/reports/{id}', fn () => 'ok');
        PHP, [
        'composer.json' => '{"require": {"laravel/framework": "^12.0", "inertiajs/inertia-laravel": "^2.0"}}',
        'package.json' => '{"dependencies": {"@inertiajs/vue3": "^2.0"}}',
        'resources/js/Pages/Page.vue' => "<script setup>\nimport { Link, router } from '@inertiajs/vue3'\n</script>\n\n<template>\n    {$markup}\n</template>\n",
    ]);
    $links = [];
    foreach (relativeLinks($scan) as $edge => $how) {
        $links[explode('|', $edge)[1]] = $how;
    }

    return $links[$to] ?? null;
}

it('is certain about a rewritten relative href only when every Inertia version agrees', function (string $url, string $markup, string $to, string $how) {
    expect(inertiaRelative($this, $url, $markup, $to))->toBe($how);
})->with([
    'bare, nested page' => ['/admin/users', '<Link href="settings">S</Link>', 'route:GET:/admin/settings', 'inferred relative'],
    'bare, page at the root' => ['/users', '<Link href="settings">S</Link>', 'route:GET:/settings', 'certain relative'],
    'dot slash, nested page' => ['/admin/users', '<Link href="./settings">S</Link>', 'route:GET:/admin/settings', 'certain relative'],
    'dot slash that climbs' => ['/admin/users', '<Link href="./../settings">S</Link>', 'route:GET:/settings', 'inferred relative'],
    'parent, nested page' => ['/admin/users', '<Link href="../settings">S</Link>', 'route:GET:/settings', 'inferred relative'],
    'parent, page at the root' => ['/users', '<Link href="../settings">S</Link>', 'route:GET:/settings', 'certain relative'],
    'script visit' => ['/admin/users', '<button @click="router.visit(\'settings\')">S</button>', 'route:GET:/admin/settings', 'certain relative'],
]);

it('matches a relative pattern against the base of the page, and only when one route fits', function (string $url, string $markup, ?string $how) {
    expect(inertiaRelative($this, $url, $markup, 'route:GET:/admin/reports/{id}'))->toBe($how);
})->with([
    'one route under the base' => ['/admin/users', '<Link :href="`reports/${id}`">R</Link>', 'inferred url-pattern'],
    'parent of a nested page' => ['/admin/users/list', '<Link :href="`../reports/${id}`">R</Link>', 'inferred url-pattern'],
    'no route under the base' => ['/users', '<Link :href="`reports/${id}`">R</Link>', null],
    'a leading hole may be a whole URL' => ['/admin/users', '<Link :href="`${base}/${id}`">R</Link>', null],
    'only a query' => ['/admin/users', '<Link :href="`?page=${id}`">R</Link>', null],
]);

/**
 * A Vue page at `/admin/users` whose template is `$markup`.
 *
 * @param  array<string, string>  $files  more files
 */
function anchorApp(object $test, string $markup, array $files = []): ScanResult
{
    return relativeApp($test, <<<'PHP'
        Route::inertia('/admin/users', 'Page');
        Route::get('/admin/settings', fn () => 'ok')->name('admin.settings');
        Route::get('/admin/reports/{id}', fn () => 'ok');
        PHP, $files + [
        'composer.json' => '{"require": {"laravel/framework": "^12.0", "inertiajs/inertia-laravel": "^2.0"}}',
        'package.json' => '{"dependencies": {"@inertiajs/vue3": "^2.0"}}',
        'resources/js/Pages/Page.vue' => "<script setup>\nimport { Link } from '@inertiajs/vue3'\nfunction track() {}\n</script>\n\n<template>\n    {$markup}\n</template>\n",
    ]);
}

it('keeps the edge of an anchor with an unread click handler inferred, however its route is found', function (string $markup) {
    $scan = anchorApp($this, $markup);
    $links = relativeLinks($scan);

    expect($links)->toHaveCount(1)
        ->and(reset($links))->toStartWith('inferred')
        ->and(array_key_first($links))->toEndWith('|route:GET:/admin/settings');
    foreach ($scan->graph->edges() as $edge) {
        expect($edge->meta)->not->toHaveKey('unfollowed')->not->toHaveKey('anchor');
    }
    $elements = array_values(array_filter($scan->graph->nodes(), static fn ($node): bool => str_starts_with($node->id, 'ui_element:')));
    expect($elements[0]->meta['handler'])->toBe('script');
})->with([
    'a root path' => ['<a href="/admin/settings" @click="track">S</a>'],
    'a route name' => ['<a :href="route(\'admin.settings\')" @click="track">S</a>'],
    'a relative href' => ['<a href="settings" @click="track">S</a>'],
]);

it('numbers anchors after the other elements, so no id changes', function () {
    $scan = anchorApp($this, "<a href=\"/admin/settings\">A</a>\n    <Link href=\"/admin/settings\">L</Link>");
    $labels = [];
    foreach ($scan->graph->nodes() as $node) {
        if (str_starts_with($node->id, 'ui_element:')) {
            $labels[$node->id] = $node->label;
        }
    }

    expect($labels)->toBe([
        'ui_element:inertia::Page:link:GET:/admin/settings' => 'L',
        'ui_element:inertia::Page:link:GET:/admin/settings~2' => 'A',
    ]);
});

it('no longer reports a route that only a plain anchor reaches as orphaned', function () {
    $orphans = fn (ScanResult $scan): string => implode("\n", array_map(
        fn ($p): string => $p->message,
        array_filter((new Doctor)->diagnose($scan->graph, $scan->metadata['unresolved'], ProjectFiles::for($this->root)), fn ($p): bool => $p->code === 'orphaned_route'),
    ));

    expect($orphans(anchorApp($this, '<a href="/admin/settings">S</a>')))->not->toContain('/admin/settings');
});

it('reports an orphaned route when nothing links to it, anchor or not', function () {
    $scan = anchorApp($this, '<p>Nothing to click</p>');
    $orphans = array_filter((new Doctor)->diagnose($scan->graph, $scan->metadata['unresolved'], ProjectFiles::for($this->root)), fn ($p): bool => $p->code === 'orphaned_route');

    expect(implode("\n", array_map(fn ($p): string => $p->message, $orphans)))->toContain('/admin/settings');
});

it('takes `<base href>` of the Inertia root view from anchors only', function (string $view, array $more, bool $based) {
    $scan = anchorApp($this, implode("\n    ", [
        '<a href="settings">A</a>',
        '<a :href="`reports/${id}`">P</a>',
        '<a href="/admin/settings">R</a>',
        '<Link href="./settings">L</Link>',
    ]), ['resources/views/app.blade.php' => $view] + $more);
    $from = [];
    foreach (array_keys(relativeLinks($scan)) as $edge) {
        if (! str_contains($edge, '|route:?:')) {
            $from[] = str_replace('ui_element:inertia::Page:link:GET:', '', explode('|', $edge)[0]);
        }
    }
    sort($from);
    $reasons = array_column(array_column($scan->metadata['unresolved'], 'target'), 'reason');

    expect($from)->toBe($based ? ['./settings', '/admin/settings'] : ['./settings', '/admin/settings', 'reports/{}', 'settings'])
        ->and($reasons)->toBe($based ? ['base-tag'] : []);
})->with([
    'the directive' => ['<head><base href="/app/">@inertiaHead</head><body>@inertia</body>', [], true],
    'the component' => ['<head><base href="/app/"></head><body><x-inertia::app /></body>', [], true],
    'a parent layout' => [
        "@extends('layouts.base')\n@section('body') @inertia @endsection",
        ['resources/views/layouts/base.blade.php' => '<head><base href="/app/"></head><body>@yield(\'body\')</body>'],
        true,
    ],
    'no base' => ['<head>@inertiaHead</head><body>@inertia</body>', [], false],
    'a commented base' => ['<head>{{-- <base href="/app/"> --}}</head><body>@inertia</body>', [], false],
    'only the head directive' => ['<head><base href="/app/">@inertiaHead</head>', [], false],
    'a base in another document' => ['<body>@inertia</body>', ['resources/views/mail.blade.php' => '<base href="/app/">'], false],
]);

/** @return list<string> the doctor's "No route for" messages of a scan */
function noRouteMessages(ScanResult $scan): array
{
    return array_values(array_map(static fn (array $p): string => $p['message'], array_filter($scan->metadata['problems'], static fn (array $p): bool => $p['code'] === 'unresolved')));
}

it('says a document with a base tag is why a relative link is unresolved', function () {
    $scan = relativeApp($this, "Route::view('/shop/home', 'home');", [
        'resources/views/home.blade.php' => "<base href=\"/app/\">\n<a href=\"faq\">x</a>",
    ]);

    expect(noRouteMessages($scan))->toBe(['No route for GET /faq (relative link on a page with <base href>, which Mapit does not follow).']);
});

it('keeps the plain message for a page whose only route has an unreadable prefix', function () {
    $scan = relativeApp($this, "Route::prefix(app_locale())->group(function () {\n    Route::view('/shop/home', 'home');\n});", [
        'resources/views/home.blade.php' => '<a href="faq">x</a>',
    ]);
    $target = array_column($scan->metadata['unresolved'], 'target', 'id')['route:?:/faq'];

    expect($target)->not->toHaveKey('several_bases')
        ->and(noRouteMessages($scan))->toBe(['No route for GET /faq.']);
});

it('says the links have several bases when they ask for different paths', function () {
    $scan = relativeApp($this, "Route::view('/one/x', 'a');\nRoute::view('/two/x', 'b');", [
        'resources/views/a.blade.php' => "@include('nav')",
        'resources/views/b.blade.php' => "@include('nav')",
        'resources/views/nav.blade.php' => '<a href="pricing">x</a>',
    ]);
    $target = array_column($scan->metadata['unresolved'], 'target', 'id')['route:?:/pricing'];

    expect($target['several_bases'])->toBeTrue()
        ->and($target)->not->toHaveKey('base')
        ->and(noRouteMessages($scan))->toBe(['No route for GET /pricing (relative link; the links have several bases).']);
});

it('prints the one path when every base asks for the same', function () {
    $scan = relativeApp($this, "Route::view('/one/x', 'a');\nRoute::view('/two/x', 'b');", [
        'resources/views/a.blade.php' => "@include('nav')",
        'resources/views/b.blade.php' => "@include('nav')",
        'resources/views/nav.blade.php' => '<a href="../pricing">x</a>',
    ]);
    $target = array_values(array_column($scan->metadata['unresolved'], 'target', 'id'))[0];

    expect($target)->not->toHaveKey('several_bases')
        ->and(noRouteMessages($scan))->toBe(['No route for GET /pricing.']);
});

it('does not say a relative link is missing when its route exists under the page base', function () {
    $scan = relativeApp($this, "Route::view('/admin/users', 'users');\nRoute::view('/reports', 'reports');", [
        'resources/views/users.blade.php' => '<a href="reports">x</a>',
        'resources/views/reports.blade.php' => '<p>r</p>',
    ]);
    $messages = noRouteMessages($scan);

    // The link asks /admin/reports, which is not /reports: it is unresolved, and the message must say which path was asked.
    expect($messages)->toBe(['No route for GET /admin/reports (relative to /admin/users).'])
        ->and($messages)->not->toContain('No route for GET /reports.');
});

it('says the base tag of an Inertia root view is why a relative link is unknown', function () {
    $scan = anchorApp($this, '<a href="settings">A</a>', [
        'resources/views/app.blade.php' => '<head><base href="/">@inertiaHead</head><body>@inertia</body>',
    ]);

    expect(noRouteMessages($scan))->toBe(['No route for GET /settings (relative link on a page with <base href>, which Mapit does not follow).']);
});
