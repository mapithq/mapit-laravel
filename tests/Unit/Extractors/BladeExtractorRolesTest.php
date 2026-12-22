<?php

use Mapit\Extractors\BladeExtractor;
use Mapit\Graph\Graph;
use Mapit\Support\ProjectFiles;

function scanBladeRoles(): Graph
{
    $graph = new Graph;
    (new BladeExtractor)->extract(ProjectFiles::for(__DIR__.'/../../Fixtures/apps/blade-roles'), $graph);

    return $graph;
}

/** Each rule as `[!]mode:names:match:confidence`. */
function elementRules(string $path): array
{
    $node = scanBladeRoles()->node("ui_element:home:link:GET:/{$path}");
    expect($node)->not->toBeNull($path);

    return array_map(
        fn (array $r): string => (($r['negated'] ?? false) ? '!' : '').$r['mode'].':'.implode('|', [...$r['roles'], ...$r['abilities']]).":{$r['match']}:{$r['confidence']}",
        $node->meta['access'] ?? [],
    );
}

it('puts the requirement of the enclosing Spatie directives on an element', function (string $path, array $rules) {
    expect(elementRules($path))->toBe($rules);
})->with([
    ['open', []],
    ['role', ['role:admin:any:certain']],
    ['hasrole', ['role:editor:any:certain']],
    ['elsehasrole', ['!role:editor:any:certain', 'role:author:any:certain']],
    ['otherwise', ['!role:editor:any:certain', '!role:author:any:certain']],
    ['any', ['role:admin|editor:any:certain']],
    ['all', ['role:admin|editor:all:certain']],
    ['unless', ['!role:admin:any:certain']],
    ['permission', ['permission:publish:any:certain']],
    ['dynamic', ['role::any:inferred']],
    ['after', []],
]);

it('guards an include only when every include of that view agrees', function () {
    $meta = [];
    foreach (scanBladeRoles()->edges() as $edge) {
        $meta[$edge->to] = $edge->meta;
    }

    expect($meta['page:partials.admin']['access'][0]['roles'])->toBe(['admin'])
        ->and($meta['page:partials.shared'])->not->toHaveKey('access');
});

it('adds no policy or middleware edge for a role directive', function () {
    $types = array_unique(array_map(fn ($e) => $e->type->value, scanBladeRoles()->edges()));

    expect($types)->not->toContain('authorized_by')
        ->not->toContain('protected_by');
});
