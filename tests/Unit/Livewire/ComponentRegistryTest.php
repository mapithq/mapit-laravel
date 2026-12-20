<?php

use Illuminate\Filesystem\Filesystem;
use Mapit\Livewire\ComponentRegistry;
use Mapit\Routes\ClassLocator;
use Mapit\Support\ProjectFiles;

/** @param  array<string, string>  $files  a class is `app/…` => its body */
function livewireRegistry(array $files, ?int $major = 3): ComponentRegistry
{
    $root = sys_get_temp_dir().'/mapit-registry-'.bin2hex(random_bytes(6));
    mkdir($root);
    foreach ($files as $path => $content) {
        is_dir(dirname("{$root}/{$path}")) || mkdir(dirname("{$root}/{$path}"), 0777, true);
        file_put_contents("{$root}/{$path}", "<?php\n{$content}\n");
    }
    $project = ProjectFiles::for($root);
    register_shutdown_function(static fn () => (new Filesystem)->deleteDirectory($root));

    return new ComponentRegistry($project, new ClassLocator($project), $major);
}

function livewireClass(string $fqcn, string $body = '', string $extends = '\\Livewire\\Component'): array
{
    $at = strrpos($fqcn, '\\');

    return ['app/'.str_replace('\\', '/', substr($fqcn, 4)).'.php' => 'namespace '.substr($fqcn, 0, $at).'; class '.substr($fqcn, $at + 1)." extends {$extends} { {$body} }"];
}

it('resolves a name by the first rule that applies', function (array $files, ?int $major, string $name, ?array $expected) {
    expect(livewireRegistry($files, $major)->resolve($name))->toBe($expected);
})->with([
    'the default namespace' => [
        livewireClass('App\\Livewire\\OrderNotes'), 3, 'order-notes',
        ['class' => 'App\\Livewire\\OrderNotes', 'via' => 'namespace', 'inferred' => false],
    ],
    'dots are folders' => [
        livewireClass('App\\Livewire\\Sales\\OrderNotes'), 3, 'sales.order-notes',
        ['class' => 'App\\Livewire\\Sales\\OrderNotes', 'via' => 'namespace', 'inferred' => false],
    ],
    'an Index class' => [
        livewireClass('App\\Livewire\\Orders\\Index'), 3, 'orders',
        ['class' => 'App\\Livewire\\Orders\\Index', 'via' => 'namespace', 'inferred' => false],
    ],
    'no Index on Livewire 2' => [livewireClass('App\\Http\\Livewire\\Orders\\Index'), 2, 'orders', null],
    'Livewire 2 default' => [
        livewireClass('App\\Http\\Livewire\\OrderNotes'), 2, 'order-notes',
        ['class' => 'App\\Http\\Livewire\\OrderNotes', 'via' => 'namespace', 'inferred' => false],
    ],
    'only under the other namespace' => [
        livewireClass('App\\Http\\Livewire\\OrderNotes'), 3, 'order-notes',
        ['class' => 'App\\Http\\Livewire\\OrderNotes', 'via' => 'legacy-namespace', 'inferred' => true],
    ],
    'a configured namespace' => [
        ['config/livewire.php' => "return ['class_namespace' => 'App\\\\Parts'];"] + livewireClass('App\\Parts\\OrderNotes'), 3, 'order-notes',
        ['class' => 'App\\Parts\\OrderNotes', 'via' => 'namespace', 'inferred' => false],
    ],
    'a configured namespace has no fallback' => [
        ['config/livewire.php' => "return ['class_namespace' => 'App\\\\Parts'];"] + livewireClass('App\\Http\\Livewire\\OrderNotes'), 3, 'order-notes', null,
    ],
    'a computed namespace makes the guess inferred' => [
        ['config/livewire.php' => "return ['class_namespace' => env('NS')];"] + livewireClass('App\\Livewire\\OrderNotes'), 3, 'order-notes',
        ['class' => 'App\\Livewire\\OrderNotes', 'via' => 'namespace', 'inferred' => true],
    ],
    'a registration wins' => [
        ['app/Providers/P.php' => "use Livewire\\Livewire; Livewire::component('order-notes', \\App\\Parts\\Notes::class);"]
        + livewireClass('App\\Parts\\Notes') + livewireClass('App\\Livewire\\OrderNotes'),
        3, 'order-notes', ['class' => 'App\\Parts\\Notes', 'via' => 'registered', 'inferred' => false],
    ],
    'a package name' => [[], 3, 'shop::order-notes', null],
    'no class' => [[], 3, 'order-notes', null],
]);

it('names a class the way Livewire does', function (array $files, string $class, string $name) {
    expect(livewireRegistry($files)->nameOf($class))->toBe($name);
})->with([
    'under the namespace' => [[], 'App\\Livewire\\Sales\\OrderNotes', 'sales.order-notes'],
    'an Index class' => [[], 'App\\Livewire\\Orders\\Index', 'orders'],
    'outside the namespace' => [[], 'App\\Parts\\Notes', 'app.parts.notes'],
    'a registered alias' => [['app/P.php' => "\\Livewire::component('n', 'App\\\\Parts\\\\Notes');"], 'App\\Parts\\Notes', 'n'],
]);

it('finds the views a component renders', function (array $files, array $expected, ?int $major = 3) {
    $views = livewireRegistry($files, $major)->views('App\\Livewire\\A', 'a', ['livewire.a' => 'x']);

    expect(array_column($views, 'view'))->toBe($expected);
})->with([
    'each literal view' => [livewireClass('App\\Livewire\\A', "public function render() { if (1) { return view('b'); } return view('c'); }"), ['b', 'c']],
    'no render()' => [livewireClass('App\\Livewire\\A'), ['livewire.a']],
    'no render() on Livewire 2' => [livewireClass('App\\Livewire\\A'), [], 2],
    'a computed view' => [livewireClass('App\\Livewire\\A', 'public function render() { return view($this->view); }'), []],
    'an inherited render()' => [
        livewireClass('App\\Livewire\\A', '', 'B') + livewireClass('App\\Livewire\\B', "public function render() { return view('b'); }"), ['b'],
    ],
    'a render() in an app trait' => [
        livewireClass('App\\Livewire\\A', 'use R;') + ['app/Livewire/R.php' => 'namespace App\\Livewire; trait R { public function render() {} }'], [],
    ],
    'a package base class' => [livewireClass('App\\Livewire\\A', '', '\\Vendor\\Base'), []],
]);
