<?php

use Illuminate\Filesystem\Filesystem;
use Mapit\Graph\Graph;
use Mapit\Scanner;

/** @param  array<string, string>  $files */
function scanLivewireApp(array $files, bool $installed = true): array
{
    $root = sys_get_temp_dir().'/mapit-embed-'.bin2hex(random_bytes(6));
    $require = $installed ? ',"require":{"livewire/livewire":"^3.0"}' : '';
    $files += ['composer.json' => '{"autoload":{"psr-4":{"App\\\\":"app/"}}'.$require.'}'];
    foreach ($files as $path => $content) {
        is_dir(dirname("{$root}/{$path}")) || mkdir(dirname("{$root}/{$path}"), 0777, true);
        file_put_contents("{$root}/{$path}", $content);
    }
    try {
        $result = Scanner::staticOnly()->scan($root);

        return [$result->graph, array_values(array_filter($result->metadata['unresolved'], static fn (array $u): bool => $u['kind'] === 'livewire'))];
    } finally {
        (new Filesystem)->deleteDirectory($root);
    }
}

function embedEdges(Graph $graph): array
{
    $edges = [];
    foreach ($graph->edges() as $edge) {
        if ($edge->type->value === 'includes') {
            $edges["{$edge->from}|{$edge->to}"] = $edge;
        }
    }

    return $edges;
}

function component(string $name, string $body = '', string $extends = '\\Livewire\\Component'): array
{
    return ["app/Livewire/{$name}.php" => "<?php\nnamespace App\\Livewire;\nclass {$name} extends {$extends} { {$body} }\n"];
}

const LIVEWIRE_VIEW = ['resources/views/livewire/a.blade.php' => '<p></p>'];

it('leaves an app without Livewire alone', function () {
    [$graph, $unresolved] = scanLivewireApp(['resources/views/p.blade.php' => "<livewire:a />\n@livewire(\$x)"] + component('A') + LIVEWIRE_VIEW, installed: false);

    expect(embedEdges($graph))->toBe([])->and($unresolved)->toBe([]);
});

it('skips the asset tags Livewire compiles to directives', function () {
    [, $unresolved] = scanLivewireApp(['resources/views/p.blade.php' => "<livewire:styles />\n<livewire:scripts />\n<livewire:scriptConfig />\n@livewireStyles"]);

    expect($unresolved)->toBe([]);
});

it('gives one entry to a name used on two pages', function () {
    [, $unresolved] = scanLivewireApp(['resources/views/p.blade.php' => '<livewire:gone />', 'resources/views/q.blade.php' => "@livewire('gone')"]);

    expect($unresolved)->toHaveCount(1)->and($unresolved[0]['evidence'])->toHaveCount(2);
});

it('infers every view of a component that may render several', function () {
    [$graph] = scanLivewireApp([
        'resources/views/p.blade.php' => '<livewire:a />',
        'resources/views/b.blade.php' => '<p></p>',
        'resources/views/c.blade.php' => '<p></p>',
    ] + component('A', "public function render() { if (1) { return view('b'); } return view('c'); }"));

    expect(array_map(static fn ($e) => $e->confidence->value, embedEdges($graph)))
        ->toBe(['page:p|page:b' => 'inferred', 'page:p|page:c' => 'inferred']);
});

it('keeps name and via only when every use of the view agrees', function (string $page, ?string $name, ?string $via) {
    [$graph] = scanLivewireApp(['resources/views/p.blade.php' => $page] + component('A') + LIVEWIRE_VIEW);
    $meta = embedEdges($graph)['page:p|page:livewire.a']->meta;

    expect($meta['name'] ?? null)->toBe($name)->and($meta['via'] ?? null)->toBe($via);
})->with([
    'one name' => ["<livewire:a />\n@livewire('a')", 'a', 'namespace'],
    'by name and by class' => ["<livewire:a />\n@livewire(\\App\\Livewire\\A::class)", null, null],
    'also included' => ["<livewire:a />\n@include('livewire.a')", null, null],
]);

it('guards an embed only when every use of the view is guarded alike', function () {
    [$graph] = scanLivewireApp(['resources/views/p.blade.php' => "@role('admin') <livewire:a /> @endrole\n@include('livewire.a')"] + component('A') + LIVEWIRE_VIEW);

    expect(embedEdges($graph)['page:p|page:livewire.a']->meta)->not->toHaveKey('access');
});

it('leaves a Filament component to the Filament extractor, embedded or full page', function () {
    [$graph, $unresolved] = scanLivewireApp([
        'resources/views/p.blade.php' => '<livewire:a />',
        'routes/web.php' => "<?php\nuse Illuminate\\Support\\Facades\\Route;\nRoute::get('/a', \\App\\Livewire\\A::class);\n",
    ] + component('A', "public function render() { return view('livewire.a'); }", '\\Filament\\Pages\\Page') + LIVEWIRE_VIEW);

    expect(embedEdges($graph))->toBe([])->and($unresolved)->toBe([]);
});

it('links a full-page component to its view', function () {
    [$graph] = scanLivewireApp([
        'routes/web.php' => "<?php\nuse Illuminate\\Support\\Facades\\Route;\nRoute::get('/a', \\App\\Livewire\\A::class);\n",
    ] + component('A') + LIVEWIRE_VIEW);
    $edge = embedEdges($graph)['page:livewire::App\\Livewire\\A|page:livewire.a'];

    expect($edge->meta)->toBe(['directive' => 'livewire', 'component' => 'App\\Livewire\\A', 'via' => 'class']);
});
