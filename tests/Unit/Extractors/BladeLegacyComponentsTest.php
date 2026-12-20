<?php

use Mapit\Blade\BladeSource;
use Mapit\Blade\ViewScanner;

function legacyIncludes(string $blade): array
{
    return (new ViewScanner(new BladeSource($blade)))->includes;
}

it('reads what a legacy component is given', function (string $blade, array $passes) {
    expect(legacyIncludes($blade)[0]['passes'])->toBe($passes);
})->with([
    'slots and literal keys, sorted and unique' => [
        "@component('a', ['id' => 1, 'b' => 2])\n@slot('name')\n@endslot\n@slot('id', 1)\n@endcomponent", ['b', 'id', 'name'],
    ],
    'computed keys, list items and computed data' => ["@component('a', [\$k => 1, 'x', ...\$rest])\n@endcomponent", []],
    'data in a variable' => ["@component('a', \$data)\n@endcomponent", []],
    'a computed slot name' => ["@component('a')\n@slot(\$name)\n@endslot\n@endcomponent", []],
    'class form takes its data third' => [
        "@component(\\App\\View\\Components\\Badge::class, 'badge', ['n' => 1])\n@endComponentClass", ['n'],
    ],
]);

it('gives each slot to the component it is written in', function () {
    [$outer, $inner] = legacyIncludes(<<<'BLADE'
    @component('outer')
        @component('inner')
            @slot('a')
            @endslot
        @endcomponent
        @slot('b')
        @endslot
    @endcomponent
    @slot('c')
    BLADE);

    expect($outer['passes'])->toBe(['b'])->and($inner['passes'])->toBe(['a']);
});

it('keeps the outer slots when the inner component has a computed name', function () {
    $includes = legacyIncludes("@component('outer')\n@component(\$name)\n@slot('a')\n@endslot\n@endcomponent\n@endcomponent");

    expect($includes)->toHaveCount(1)->and($includes[0]['passes'])->toBe([]);
});

it('knows whether a use is inside a loop', function (string $blade, bool $inLoop) {
    expect(legacyIncludes($blade)[0]['in_loop'])->toBe($inLoop);
})->with([
    'foreach' => ["@foreach(\$a as \$b) @component('a') @endcomponent @endforeach", true],
    'forelse' => ["@forelse(\$a as \$b) @component('a') @endcomponent @empty @endforelse", true],
    'the empty branch of forelse' => ["@forelse(\$a as \$b) @empty @component('a') @endcomponent @endforelse", false],
    'for' => ["@for(;;) @component('a') @endcomponent @endfor", true],
    'while' => ["@while(true) @component('a') @endcomponent @endwhile", true],
    'after a loop' => ["@foreach(\$a as \$b) @endforeach @component('a') @endcomponent", false],
    'inside @empty($x) in a loop' => ["@foreach(\$a as \$b) @empty(\$b) @component('a') @endcomponent @endempty @endforeach", true],
]);

it('reads @componentFirst as optional views', function () {
    $includes = legacyIncludes("@componentFirst(['a.b', \$c, 'd']) @endComponentFirst");

    expect(array_column($includes, 'view'))->toBe(['a.b', 'd'])
        ->and(array_column($includes, 'optional'))->toBe([true, true])
        ->and(array_column($includes, 'inferred'))->toBe([true, true]);
});
