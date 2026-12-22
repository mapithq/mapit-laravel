<?php

use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Scanner;
use Mapit\ScanResult;
use Mapit\Tests\Support\ExpectedGraph;

/*
 * Links, redirects and Inertia links matched by domain (ADR 0034). The `multi-domain` fixture is the
 * ground truth (relative hrefs are in RelativeLinksTest). Other cases are small
 * invented apps written to a temporary folder.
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

/** @param  array<string, string>  $files  path => contents */
function domainApp(object $test, array $files): ScanResult
{
    $test->root = sys_get_temp_dir().'/mapit-domains-'.bin2hex(random_bytes(6));
    foreach ($files as $path => $contents) {
        @mkdir(dirname("{$test->root}/{$path}"), 0777, true);
        file_put_contents("{$test->root}/{$path}", $contents);
    }

    return Scanner::staticOnly()->scan($test->root);
}

function webRoutes(string $routes): string
{
    return "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n{$routes}\n";
}

/** @return array<string, string> `from|to` => `confidence via` of the navigates_to and submits_to edges */
function links(ScanResult $scan): array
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

function multiDomain(): ScanResult
{
    static $scan = null;

    return $scan ??= Scanner::staticOnly()->scan(__DIR__.'/../../Fixtures/apps/multi-domain');
}

it('matches the links of the multi-domain fixture by their domain', function () {
    $links = links(multiDomain());

    expect($links)->toMatchArray([
        // a full URL on a route domain: the route there, and the one that answers on any host
        'ui_element:v2.products:link:GET:/login~2|route:GET:/login' => 'inferred',
        'ui_element:v2.products:link:GET:/login~2|route:GET:admin.example.test/login' => 'inferred domain-match',
        'ui_element:v2.products:link:GET:/users|route:GET:admin.example.test/users' => 'certain domain-match',
        // a page no route renders: a lone domain route is a guess, several candidates are none
        'ui_element:orphan:link:GET:/dashboard|route:GET:{tenant}.example.test/dashboard' => 'inferred any-domain',
        'ui_element:orphan:link:GET:/reports|route:GET:env(REPORTS_DOMAIN)/reports' => 'inferred any-domain',
        'ui_element:orphan:link:GET:/login|route:?:/login' => 'inferred',
    ]);

    $href = static fn (string $from): array => array_values(array_unique(array_map(
        static fn (Edge $e): ?string => $e->meta['href'] ?? null,
        array_filter(multiDomain()->graph->edges(), static fn (Edge $e): bool => $e->from === $from && $e->type === EdgeType::NavigatesTo),
    )));
    expect($href('ui_element:v2.products:link:GET:/users'))->toBe(['https://admin.example.test/users'])
        ->and($href('ui_element:orphan:link:GET:/dashboard'))->toBe([null]);
});

it('emits none of what the multi-domain ground truth forbids', function () {
    $graph = multiDomain()->graph;
    $links = links(multiDomain());

    expect(array_keys($links))->not->toContain('ui_element:v2.products:link:GET:/login|route:GET:admin.example.test/login')
        ->not->toContain('ui_element:admin.login:link:GET:/login|route:GET:shop.example.test/help')
        ->and($links['ui_element:admin.login:link:GET:/login|route:GET:/login'] ?? 'absent')->not->toStartWith('certain')
        ->and($graph->node('route:GET:/offers'))->toBeNull()
        ->and($graph->node('route:GET:/reports'))->toBeNull()
        ->and(array_filter(ExpectedGraph::actualNodeIds($graph, 'ui_element'), static fn (string $id): bool => str_contains($id, 'other.test')))->toBe([])
        ->and(array_filter(array_keys($links), static fn (string $key): bool => str_starts_with($key, 'ui_element:v2.products:link:GET:/login~3')))->toBe([]);
});

it('keeps the evidence of each link on the route it reached', function () {
    $node = multiDomain()->graph->node('route:GET:admin.example.test/users');

    expect(array_map(static fn ($e): string => "{$e->file}:{$e->line}", $node->evidence))
        ->toContain('resources/views/v2/products.blade.php:10');
});

it('says which host it asked on when a full URL has no route there', function () {
    $scan = domainApp($this, [
        'routes/web.php' => webRoutes("Route::domain('admin.example.test')->group(fn () => Route::view('/users', 'a'));\nRoute::view('/home', 'a');"),
        'resources/views/a.blade.php' => '<a href="https://admin.example.test/nothing">x</a>',
    ]);

    $unresolved = array_values(array_filter($scan->metadata['unresolved'], static fn (array $u): bool => $u['kind'] === 'placeholder'));
    expect($unresolved[0]['target'])->toBe(['by' => 'uri', 'value' => '/nothing', 'domain' => 'admin.example.test'])
        ->and($scan->graph->node('route:?:/nothing')->meta['domain'])->toBe('admin.example.test');
});

it('keeps the links that found a route apart from the one that did not, on one URI', function () {
    $scan = domainApp($this, [
        'routes/web.php' => webRoutes("Route::domain('admin.example.test')->group(fn () => Route::view('/users', 'a'));\nRoute::domain('shop.example.test')->group(fn () => Route::view('/home', 'a'));"),
        'resources/views/a.blade.php' => "<a href=\"https://admin.example.test/users\">x</a>\n<a href=\"https://shop.example.test/users\">y</a>",
    ]);

    expect(links($scan))->toBe([
        'ui_element:a:link:GET:/users|route:GET:admin.example.test/users' => 'certain domain-match',
        'ui_element:a:link:GET:/users~2|route:?:/users' => 'inferred',
    ])->and($scan->graph->node('route:?:/users')->meta['domain'])->toBe('shop.example.test')
        ->and(array_map(static fn ($e): int => $e->line, $scan->graph->node('route:?:/users')->evidence))->toBe([2]);
});

it('knows the host of a full URL on APP_URL too', function () {
    $scan = domainApp($this, [
        '.env' => "APP_URL=http://shop.test\n",
        'routes/web.php' => webRoutes("Route::view('/login', 'a');\nRoute::domain('admin.example.test')->group(fn () => Route::view('/login', 'a'));"),
        'resources/views/a.blade.php' => '<a href="http://shop.test/login">x</a>',
    ]);

    expect(links($scan))->toBe(['ui_element:a:link:GET:/login|route:GET:/login' => 'certain']);
});

it('leaves a full URL to another host out, and one to a route domain in', function () {
    $scan = domainApp($this, [
        'routes/web.php' => webRoutes("Route::domain('{tenant}.shops.test')->group(fn () => Route::view('/home', 'a'));"),
        'resources/views/a.blade.php' => "<a href=\"https://acme.shops.test/home\">x</a>\n<a href=\"//acme.shops.test/home\">y</a>\n<a href=\"https://shops.test.evil.test/home\">z</a>\n<a href=\"https://acme.shops.test@evil.test/home\">w</a>",
    ]);

    expect(links($scan))->toBe([
        'ui_element:a:link:GET:/home|route:GET:{tenant}.shops.test/home' => 'certain domain-match',
        'ui_element:a:link:GET:/home~2|route:GET:{tenant}.shops.test/home' => 'certain domain-match',
    ]);
});

it('matches a redirect on the domain of its own route', function () {
    $scan = domainApp($this, ['routes/web.php' => webRoutes(<<<'PHP'
        Route::view('/login', 'a');
        Route::domain('admin.example.test')->group(function () {
            Route::view('/login', 'a');
            Route::view('/home', 'a');
            Route::redirect('/start', '/home');
            Route::redirect('/enter', '/login');
        });
        Route::redirect('/go', '/login');
        Route::redirect('/away', '/home');
        Route::redirect('/admin', 'https://admin.example.test/home');
        Route::redirect('/docs', 'https://docs.other.test/home');
        PHP)]);

    $any = 'route:DELETE|GET|OPTIONS|PATCH|POST|PUT';

    expect(links($scan))->toBe([
        // the host of the redirect has both
        "{$any}:/admin|route:GET:admin.example.test/home" => 'certain redirect',
        // no domain of its own: a lone domain route is a guess, two candidates are none
        "{$any}:/away|route:GET:admin.example.test/home" => 'inferred redirect',
        "{$any}:/go|route:?:/login" => 'inferred redirect',
        "{$any}:admin.example.test/enter|route:GET:/login" => 'inferred redirect',
        "{$any}:admin.example.test/enter|route:GET:admin.example.test/login" => 'inferred redirect',
        "{$any}:admin.example.test/start|route:GET:admin.example.test/home" => 'certain redirect',
    ]);
});

it('does not give a redirect to a route on another domain', function () {
    $scan = domainApp($this, ['routes/web.php' => webRoutes(<<<'PHP'
        Route::domain('admin.example.test')->group(fn () => Route::redirect('/start', '/dashboard'));
        Route::domain('shop.example.test')->group(fn () => Route::view('/dashboard', 'a'));
        PHP)]);

    expect(links($scan))->toBe(['route:DELETE|GET|OPTIONS|PATCH|POST|PUT:admin.example.test/start|route:?:/dashboard' => 'inferred redirect']);
});

it('counts the literal domains a wildcard redirect covers', function () {
    $scan = domainApp($this, ['routes/web.php' => webRoutes(<<<'PHP'
        Route::view('/z', 'a');
        Route::domain('acme.example.test')->group(function () {
            Route::view('/z', 'a');
            Route::view('/y', 'a');
        });
        Route::domain('{t}.example.test')->group(function () {
            Route::redirect('/go-z', '/z');
            Route::redirect('/go-y', '/y');
        });
        PHP)]);

    $any = 'route:DELETE|GET|OPTIONS|PATCH|POST|PUT:{t}.example.test';

    expect(links($scan))->toBe([
        "{$any}/go-y|route:GET:acme.example.test/y" => 'inferred redirect',
        "{$any}/go-z|route:GET:/z" => 'inferred redirect',
        "{$any}/go-z|route:GET:acme.example.test/z" => 'inferred redirect',
    ]);
});

it('gives a redirect no more than three routes', function () {
    $domains = ['a.example.test', '{p}.example.test', 'a.{q}.test', '{p}.{q}.test'];
    $routes = "Route::view('/x', 'a');\n".implode("\n", array_map(static fn (string $d): string => "Route::domain('{$d}')->group(fn () => Route::view('/x', 'a'));", $domains));
    $scan = domainApp($this, ['routes/web.php' => webRoutes($routes."\nRoute::domain('a.example.test')->group(fn () => Route::redirect('/go', '/x'));")]);

    expect(links($scan))->toBe(['route:DELETE|GET|OPTIONS|PATCH|POST|PUT:a.example.test/go|route:?:/x' => 'inferred redirect']);
});

it('keeps the id of a plain link when a full URL to a route domain comes first', function () {
    $scan = domainApp($this, [
        'routes/web.php' => webRoutes("Route::view('/users', 'a');\nRoute::domain('admin.example.test')->group(fn () => Route::view('/users', 'a'));"),
        'resources/views/a.blade.php' => "<a href=\"https://admin.example.test/users\">x</a>\n<a href=\"/users\">y</a>",
    ]);

    expect($scan->graph->node('ui_element:a:link:GET:/users')->line)->toBe(2)
        ->and($scan->graph->node('ui_element:a:link:GET:/users~2')->line)->toBe(1);
});

it('names no host when ternary branches ask for one path on two', function () {
    $scan = domainApp($this, [
        'routes/web.php' => webRoutes("Route::view('/users', 'a');\nRoute::domain('admin.example.test')->group(fn () => Route::view('/users', 'a'));\nRoute::domain('shop.example.test')->group(fn () => Route::view('/home', 'a'));"),
        'resources/views/a.blade.php' => "<a href=\"{{ \$x ? 'https://admin.example.test/users' : 'https://shop.example.test/users' }}\">x</a>",
    ]);

    expect(links($scan))->toBe(['ui_element:a:link:GET:?|route:?:/users' => 'inferred ternary']);
});

it('does not take another site for the app', function (string $route, string $href) {
    $scan = domainApp($this, [
        'routes/web.php' => webRoutes("Route::domain('{$route}')->group(fn () => Route::view('/home', 'a'));"),
        'resources/views/a.blade.php' => "<a href=\"{$href}\">x</a>",
    ]);

    expect(links($scan))->toBe([]);
})->with([
    'a backslash before the @' => ['admin.example.test', 'https://other.test\\@admin.example.test/home'],
    'a pattern with one literal label' => ['{sub}.{name}.com', 'https://www.other.com/home'],
]);

it('asks on the host a browser would, when the URL holds a backslash', function () {
    $scan = domainApp($this, [
        'routes/web.php' => webRoutes("Route::domain('admin.example.test')->group(fn () => Route::view('/@other.test/home', 'a'));"),
        'resources/views/a.blade.php' => '<a href="https://admin.example.test\@other.test/home">x</a>',
    ]);

    expect(array_values(links($scan)))->toBe(['certain domain-match']);
});

it('matches an Inertia link by domain', function () {
    $scan = domainApp($this, [
        'composer.json' => '{"require":{"inertiajs/inertia-laravel":"^2.0"}}',
        'package.json' => '{"dependencies":{"@inertiajs/vue3":"^2.0","vue":"^3.0"}}',
        'routes/web.php' => webRoutes("Route::inertia('/', 'Home');\nRoute::view('/users', 'a');\nRoute::domain('admin.example.test')->group(fn () => Route::view('/users', 'a'));\nRoute::domain('{tenant}.example.test')->group(fn () => Route::view('/dashboard', 'a'));"),
        'resources/js/Pages/Home.vue' => "<script setup>\nimport { Link } from '@inertiajs/vue3'\n</script>\n<template>\n  <Link href=\"/users\">A</Link>\n  <Link href=\"/dashboard\">B</Link>\n  <Link :href=\"`/dashboard?tab=\${tab}`\">C</Link>\n</template>\n",
    ]);

    expect(links($scan))->toBe([
        'ui_element:inertia::Home:link:GET:/dashboard?tab={}|route:GET:{tenant}.example.test/dashboard' => 'inferred url-pattern',
        'ui_element:inertia::Home:link:GET:/dashboard|route:GET:{tenant}.example.test/dashboard' => 'inferred any-domain',
        'ui_element:inertia::Home:link:GET:/users|route:?:/users' => 'inferred',
    ]);
});

// Laravel 11 and 12 before 12.30 give a shared name to the last route, later versions to the first.
it('keeps both routes of one name and links the name to neither', function () {
    $scan = domainApp($this, [
        'routes/web.php' => webRoutes("Route::view('/privacy', 'a')->name('legal');\nRoute::view('/terms', 'a')->name('legal');"),
        'resources/views/a.blade.php' => '<a href="{{ route(\'legal\') }}">x</a>',
    ]);

    expect($scan->graph->node('route:GET:/privacy')->meta['name'])->toBe('legal')
        ->and($scan->graph->node('route:GET:/terms')->meta['name'])->toBe('legal')
        ->and(array_keys(links($scan)))->toBe(['ui_element:a:link:GET:legal|route:?:legal']);
});
