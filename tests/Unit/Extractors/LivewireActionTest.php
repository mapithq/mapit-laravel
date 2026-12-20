<?php

use Illuminate\Filesystem\Filesystem;
use Mapit\Graph\Graph;
use Mapit\Scanner;

/** @param  array<string, string>  $files */
function scanActionsApp(array $files, bool $installed = true): array
{
    $root = sys_get_temp_dir().'/mapit-actions-'.bin2hex(random_bytes(6));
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

/** A component in `App\Livewire` that renders `shared` unless the body says otherwise. */
function actionComponent(string $name, string $body, string $extends = '\\Livewire\\Component', string $render = 'shared'): array
{
    $view = $render === '' ? '' : "public function render() { return view('{$render}'); }";

    return ["app/Livewire/{$name}.php" => "<?php\nnamespace App\\Livewire;\nclass {$name} extends {$extends} { {$view} {$body} }\n"];
}

function actionView(string $blade): array
{
    return ['resources/views/shared.blade.php' => $blade];
}

/** @return array<string, string> target => confidence */
function triggered(Graph $graph): array
{
    $found = [];
    foreach ($graph->edges() as $edge) {
        if ($edge->type->value === 'triggers') {
            $found[$edge->to] = $edge->confidence->value;
        }
    }

    return $found;
}

const SAVE_BUTTON = '<button wire:click="save">Save</button>';

it('is certain with one component and inferred with several', function () {
    [$graph] = scanActionsApp(actionView(SAVE_BUTTON) + actionComponent('A', 'public function save() {}'));
    expect(triggered($graph))->toBe(['controller_action:App\\Livewire\\A@save' => 'certain']);

    [$graph, $unresolved] = scanActionsApp(actionView(SAVE_BUTTON) + actionComponent('A', 'public function save() {}') + actionComponent('B', 'public function save() {}') + actionComponent('C', ''));
    expect(triggered($graph))->toBe(['controller_action:App\\Livewire\\A@save' => 'inferred', 'controller_action:App\\Livewire\\B@save' => 'inferred'])
        ->and($unresolved)->toBe([]);
});

it('finds a public method in the class, a parent or a trait, and no other', function (array $classes, bool $found) {
    [$graph, $unresolved] = scanActionsApp(actionView(SAVE_BUTTON) + $classes);

    expect(triggered($graph) !== [])->toBe($found)
        ->and($unresolved === [])->toBe($found);
})->with([
    'own' => [actionComponent('A', 'public function save() {}'), true],
    'protected' => [actionComponent('A', 'protected function save() {}'), false],
    'missing' => [actionComponent('A', ''), false],
    'from an app parent' => [
        actionComponent('A', '', 'Base') + ['app/Livewire/Base.php' => "<?php\nnamespace App\\Livewire;\nabstract class Base extends \\Livewire\\Component { public function save() {} }\n"], true,
    ],
    'from an app trait' => [
        actionComponent('A', 'use Saves;') + ['app/Livewire/Saves.php' => "<?php\nnamespace App\\Livewire;\ntrait Saves { public function save() {} }\n"], true,
    ],
    'over a package base class' => [actionComponent('A', 'public function save() {}', '\\Vendor\\Modal'), true],
]);

it('gives no edge and no entry for what Livewire handles itself or a name built at run time', function (string $blade, bool $magic) {
    [$graph, $unresolved] = scanActionsApp(actionView($blade) + actionComponent('A', 'public function save() {}'));
    $element = array_values(array_filter($graph->nodes(), static fn ($n): bool => $n->type->value === 'ui_element'))[0];

    expect(triggered($graph))->toBe([])->and($unresolved)->toBe([])
        ->and($element->meta['livewire']['magic'] ?? false)->toBe($magic);
})->with([
    'refresh' => ['<button wire:click="$refresh">R</button>', true],
    'parent' => ['<button wire:click="$parent.save">R</button>', true],
    'computed name' => ['<button wire:click="save{{ $kind }}">R</button>', false],
    'computed submit' => ['<form wire:submit="save{{ $kind }}"><button>R</button></form>', false],
]);

it('reports nothing for a view that no component renders', function () {
    [$graph, $unresolved] = scanActionsApp(actionView(SAVE_BUTTON) + actionComponent('A', 'public function save() {}', render: 'other'));

    expect(triggered($graph))->toBe([])->and($unresolved)->toBe([]);
});

it('does not take another kind of class that renders a view for a component', function () {
    [$graph] = scanActionsApp(actionView(SAVE_BUTTON) + [
        'app/View/Components/A.php' => "<?php\nnamespace App\\View\\Components;\nclass A extends \\Illuminate\\View\\Component { public function render() { return view('shared'); } public function save() {} }\n",
    ]);

    expect(triggered($graph))->toBe([]);
});

it('follows what the method does, and leaves an app without Livewire alone', function () {
    $files = actionView('<form wire:submit="save"><button>Go</button></form>')
        + actionComponent('A', 'public function save() { \\App\\Models\\Order::create([]); }')
        + ['app/Models/Order.php' => "<?php\nnamespace App\\Models;\nclass Order extends \\Illuminate\\Database\\Eloquent\\Model {}\n"];

    [$graph] = scanActionsApp($files);
    $writes = array_filter($graph->edges(), static fn ($e): bool => $e->type->value === 'writes' && $e->from === 'controller_action:App\\Livewire\\A@save');
    expect($writes)->toHaveCount(1);

    [$graph] = scanActionsApp($files, installed: false);
    expect(triggered($graph))->toBe([]);
});

it('does not count an abstract parent as a component of the view', function () {
    [$graph] = scanActionsApp(actionView(SAVE_BUTTON) + actionComponent('A', '', 'Base', render: '') + [
        'app/Livewire/Base.php' => "<?php\nnamespace App\\Livewire;\nabstract class Base extends \\Livewire\\Component { public function render() { return view('shared'); } public function save() {} }\n",
    ]);

    expect(triggered($graph))->toBe(['controller_action:App\\Livewire\\A@save' => 'certain']);
});
