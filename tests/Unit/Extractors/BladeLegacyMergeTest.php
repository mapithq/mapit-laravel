<?php

use Illuminate\Filesystem\Filesystem;
use Mapit\Graph\Graph;
use Mapit\Scanner;

/** @param  array<string, string>  $files */
function scanLegacyApp(array $files): Graph
{
    $root = sys_get_temp_dir().'/mapit-legacy-'.bin2hex(random_bytes(6));
    $files += ['composer.json' => '{"autoload":{"psr-4":{"App\\\\":"app/"}}}'];
    foreach ($files as $path => $content) {
        is_dir(dirname("{$root}/{$path}")) || mkdir(dirname("{$root}/{$path}"), 0777, true);
        file_put_contents("{$root}/{$path}", $content);
    }
    try {
        return Scanner::staticOnly()->scan($root)->graph;
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
}

function legacyEdgeMeta(Graph $graph, string $to): array
{
    foreach ($graph->edges() as $edge) {
        if ($edge->to === $to) {
            return $edge->meta;
        }
    }

    return [];
}

it('writes passes and in_loop only when every use of the edge agrees', function (string $page, ?array $passes, ?bool $inLoop) {
    $meta = legacyEdgeMeta(scanLegacyApp([
        'resources/views/page.blade.php' => $page,
        'resources/views/card.blade.php' => '<p></p>',
    ]), 'page:card');

    expect($meta['passes'] ?? null)->toBe($passes)->and($meta['in_loop'] ?? null)->toBe($inLoop);
})->with([
    'agreeing uses' => [
        "@for(;;) @component('card', ['a' => 1]) @endcomponent @component('card', ['a' => 2]) @endcomponent @endfor", ['a'], true,
    ],
    'different keys' => ["@component('card', ['a' => 1]) @endcomponent @component('card') @endcomponent", null, null],
    'one outside the loop' => [
        "@for(;;) @component('card', ['a' => 1]) @endcomponent @endfor @component('card', ['a' => 1]) @endcomponent", ['a'], null,
    ],
    'also included' => ["@for(;;) @component('card', ['a' => 1]) @endcomponent @include('card') @endfor", null, null],
]);

it('agrees per included view, whichever way the view was named', function () {
    $graph = scanLegacyApp([
        'app/View/Components/Card.php' => "<?php\nnamespace App\\View\\Components;\nclass Card { public function render() { return view('card'); } }\n",
        'resources/views/page.blade.php' => "@for(;;) @component(\\App\\View\\Components\\Card::class, 'card', ['a' => 1]) @endComponentClass @endfor\n@include('card')",
        'resources/views/card.blade.php' => '<p></p>',
    ]);

    expect(legacyEdgeMeta($graph, 'page:card'))->not->toHaveKeys(['passes', 'in_loop']);
});

it('adds no edge for a class component that is not in the app', function () {
    $graph = scanLegacyApp(['resources/views/page.blade.php' => "@component(\\Vendor\\Pkg\\Card::class, 'card') @endComponentClass"]);

    expect($graph->edges())->toBe([]);
});

it('names an inline template of a class component as its tag does', function () {
    $graph = scanLegacyApp([
        'app/View/Components/Forms/TextBox.php' => "<?php\nnamespace App\\View\\Components\\Forms;\nclass TextBox { public function render() { return '<a href=\"/x\">X</a>'; } }\n",
        'resources/views/page.blade.php' => "@component(\\App\\View\\Components\\Forms\\TextBox::class, 'box') @endComponentClass",
    ]);

    expect($graph->node('page:component::forms.text-box'))->not->toBeNull()
        ->and($graph->node('ui_element:component::forms.text-box:link:GET:/x'))->not->toBeNull();
});

it('guards a class component edge only when its tag uses are guarded too', function () {
    $graph = scanLegacyApp([
        'app/View/Components/Card.php' => "<?php\nnamespace App\\View\\Components;\nclass Card { public function render() { return view('card'); } }\n",
        'resources/views/page.blade.php' => "@role('admin') @component(\\App\\View\\Components\\Card::class, 'card') @endComponentClass @endrole\n<x-card />",
        'resources/views/card.blade.php' => '<p></p>',
    ]);

    expect(legacyEdgeMeta($graph, 'page:card'))->not->toHaveKey('access');
});
