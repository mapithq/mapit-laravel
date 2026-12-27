<?php

use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Scanner;

/*
 * Which `renders` edges a controller body gives, and what they say about the view becoming a
 * string (ADR 0037). Each case is one action of a throwaway app.
 */

/** @return array<string, array{confidence: string, meta: array<string, mixed>}> page name => edge */
function rendersOf(string $body, string $route = "[ShopController::class, 'run']"): array
{
    $root = sys_get_temp_dir().'/mapit-renders-'.bin2hex(random_bytes(6));
    $files = [
        'composer.json' => '{"autoload":{"psr-4":{"App\\\\":"app/"},"files":["app/helpers.php"]}}',
        'app/helpers.php' => "<?php\n\nfunction shopView(string \$view)\n{\n    return view('shop.'.\$view);\n}\n",
        'routes/web.php' => "<?php\n\nuse App\\Http\\Controllers\\ShopController;\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::get('/', {$route});\n",
        'app/Http/Controllers/ShopController.php' => "<?php\n\nnamespace App\\Http\\Controllers;\n\nuse Illuminate\\Support\\Facades\\View;\n\nclass ShopController\n{\n    public function run(\$a, \$e, \$component, \$paginator)\n    {\n        {$body}\n    }\n}\n",
        'resources/views/cart.blade.php' => '<p></p>',
        'resources/views/row.blade.php' => '<p></p>',
        'resources/views/shop/cart.blade.php' => '<p></p>',
    ];
    foreach ($files as $path => $source) {
        if (! is_dir(dirname("{$root}/{$path}"))) {
            mkdir(dirname("{$root}/{$path}"), 0777, true);
        }
        file_put_contents("{$root}/{$path}", $source);
    }

    try {
        $edges = array_filter(Scanner::staticOnly()->scan($root)->graph->edges(), static fn (Edge $e): bool => $e->type === EdgeType::Renders);
        $found = [];
        foreach ($edges as $edge) {
            $meta = $edge->meta;
            ksort($meta);
            $found[substr($edge->to, strlen('page:'))] = ['confidence' => $edge->confidence->value, 'meta' => $meta];
        }
        ksort($found);

        return $found;
    } finally {
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($walk as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($root);
    }
}

function certainRender(array $meta = []): array
{
    return ['confidence' => 'certain', 'meta' => $meta];
}

it('marks a view that becomes a string in the same expression', function (string $body) {
    expect(rendersOf($body))->toBe(['cart' => certainRender(['fragment' => true])]);
})->with([
    'render' => "return view('cart')->render();",
    'render with a callback' => "return view('cart')->render(fn () => null);",
    'toHtml' => "return view('cart')->toHtml();",
    'renderSections' => "return view('cart')->renderSections()['body'];",
    'fragments' => "return view('cart')->fragments(['a', 'b']);",
    'all fragments' => "return view('cart')->fragments();",
    'fragment with a variable name' => "return view('cart')->fragment(\$a);",
    'View::make' => "return View::make('cart')->render();",
    'through with and nest' => "return view('cart')->with('a', 1)->withTitle('x')->nest('row', \$a)->render();",
    'cast' => "return (string) view('cart');",
    'cast of a chain' => "return (string) view('cart')->with('a', 1);",
    'cast of View::make' => "return (string) View::make('cart');",
    'concatenation on the right' => "return '<div>'.view('cart');",
    'concatenation on the left' => "return view('cart').'</div>';",
    'concatenating assignment' => "\$html = ''; \$html .= view('cart'); return \$html;",
    'cast of a ternary' => "return (string) (\$a ? view('cart') : '');",
    'render of a ternary' => "return (\$a ? view('cart') : null)->render();",
    'concatenation of a coalesce' => "return 'x'.(\$a ?? view('cart'));",
    'inside a closure' => "return collect(\$a)->map(fn () => view('cart')->render());",
]);

it('leaves a full response, or a view it cannot follow to a string, unmarked', function (string $body) {
    expect(rendersOf($body))->toBe(['cart' => certainRender()]);
})->with([
    'returned' => "return view('cart');",
    'returned with data' => "return view('cart')->with('a', 1);",
    'response()->view' => "return response()->view('cart');",
    'held and rendered later' => "\$v = view('cart'); return \$v->render();",
    'held and cast later' => "\$v = view('cart'); return (string) \$v;",
    'a call that does not return the view' => "return view('cart')->getData()->render();",
    'a method of the view that is not a string' => "return view('cart')->name().'x';",
    'fragmentIf' => "return view('cart')->fragmentIf(\$a, 'row');",
    'fragmentsIf' => "return view('cart')->fragmentsIf(\$a, ['row']);",
    'cast of fragmentIf' => "return (string) view('cart')->fragmentIf(\$a, 'row');",
    'an argument of a string' => "return 'x'.strlen(view('cart'));",
    'the condition of a ternary' => "return 'x'.(view('cart') ? 'a' : 'b');",
]);

it('gives nothing new for render() on something that is not a view', function (string $body) {
    expect(rendersOf($body))->toBe([]);
})->with([
    'a component' => 'return $component->render();',
    'a paginator' => 'return $paginator->render();',
    'an exception handler' => 'return $e->render($a);',
    'a method of the controller' => "return \$this->view('cart')->render();",
    'a static call' => 'return \\App\\Models\\Order::paginate()->render();',
]);

it('writes the name of a literal @fragment', function () {
    expect(rendersOf("return view('cart')->fragment('rows');"))
        ->toBe(['cart' => certainRender(['blade_fragment' => 'rows', 'fragment' => true])]);
});

it('keeps the helper of an app view wrapper', function () {
    expect(rendersOf("return shopView('cart')->render();"))
        ->toBe(['shop.cart' => certainRender(['fragment' => true, 'via' => 'helper:shopView'])])
        ->and(rendersOf("return (string) shopView('cart');"))
        ->toBe(['shop.cart' => certainRender(['fragment' => true, 'via' => 'helper:shopView'])])
        ->and(rendersOf("return shopView('cart');"))
        ->toBe(['shop.cart' => certainRender(['via' => 'helper:shopView'])]);
});

it('gives each existing view of view()->first() an inferred edge', function (string $call) {
    $first = ['confidence' => 'inferred', 'meta' => ['via' => 'view()->first']];

    expect(rendersOf("return {$call}(['missing', 'cart', \$a, 'row']);"))->toBe(['cart' => $first, 'row' => $first]);
})->with(['view()->first', 'View::first']);

it('marks view()->first() that becomes a string', function () {
    expect(rendersOf("return view()->first(['cart'])->render();"))
        ->toBe(['cart' => ['confidence' => 'inferred', 'meta' => ['fragment' => true, 'via' => 'view()->first']]]);
});

it('gives no edge for a first() list that names no view of the app', function (string $body) {
    expect(rendersOf($body))->toBe([]);
})->with([
    'all missing' => "return view()->first(['missing']);",
    'a variable' => 'return view()->first($a);',
    'a package view' => "return view()->first(['pkg::cart']);",
]);

it('writes on a shared edge only what every render of the view agrees on', function (string $body, array $meta) {
    expect(rendersOf($body))->toBe(['cart' => certainRender($meta)]);
})->with([
    'string and response' => ["if (\$a) { return view('cart')->render(); } return view('cart');", []],
    'response and string' => ["if (\$a) { return view('cart'); } return view('cart')->render();", []],
    'two fragments' => ["\$x = view('cart')->fragment('a'); return view('cart')->fragment('b');", ['fragment' => true]],
    'fragment and whole view' => ["\$x = view('cart')->fragment('a'); return view('cart')->render();", ['fragment' => true]],
    'the same fragment twice' => ["\$x = view('cart')->fragment('a'); return view('cart')->fragment('a');", ['blade_fragment' => 'a', 'fragment' => true]],
    'first() and a plain render' => ["\$x = view()->first(['cart']); return view('cart');", []],
]);

it('reads a route closure as it reads an action', function () {
    expect(rendersOf('', "fn () => view('cart')->render()"))->toBe(['cart' => certainRender(['fragment' => true])])
        ->and(rendersOf('', "function () { return view('cart'); }"))->toBe(['cart' => certainRender()]);
});
