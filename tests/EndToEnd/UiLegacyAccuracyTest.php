<?php

use Mapit\Graph\Confidence;
use Mapit\Graph\Graph;
use Mapit\Scanner;
use Mapit\Tests\Support\AccuracyReport;
use Mapit\Tests\Support\ExpectedGraph;

const E2E_UI_LEGACY = __DIR__.'/../Fixtures/apps/ui-legacy';

/** The layers EXPECTED.md states in full: `submits_to` is checked by id in its own test, the rest of the graph is left out. */
const UI_LEGACY_EDGE_TYPES = ['includes', 'triggers', 'navigates_to'];

const UI_LEGACY_NODE_TYPES = ['page', 'ui_element'];

/** @return array{graph: Graph, unresolved: list<array<string, mixed>>} */
function uiLegacyScan(): array
{
    static $scan = null;
    if ($scan === null) {
        $result = Scanner::staticOnly()->scan(E2E_UI_LEGACY);
        $scan = ['graph' => $result->graph, 'unresolved' => $result->metadata['unresolved']];
    }

    return $scan;
}

/**
 * EXPECTED.md states the legacy component edges in their own table (`legacy_includes`). They are `includes` edges, so
 * for scoring they join that table; `order-row` is in both, and is counted once.
 */
function uiLegacyExpected(): ExpectedGraph
{
    $markdown = file_get_contents(E2E_UI_LEGACY.'/EXPECTED.md');
    [$head, $legacy] = explode('### `legacy_includes`', $markdown, 2);
    $legacy = preg_replace('/^\| `page:orders\.show` \| `page:components\.order-row` \|.*\R/m', '', $legacy, 1, $removed);
    expect($removed)->toBe(1);

    return new ExpectedGraph($head."### `includes`\n".$legacy);
}

function uiLegacyAccuracy(): AccuracyReport
{
    return AccuracyReport::compare(uiLegacyExpected(), uiLegacyScan()['graph']);
}

/** @return list<array{expected: list<string>, actual: list<string>, inferred: int}> */
function uiLegacyGroups(AccuracyReport $report): array
{
    return [
        ...array_values(array_intersect_key($report->edges, array_flip(UI_LEGACY_EDGE_TYPES))),
        ...array_values(array_intersect_key($report->nodes, array_flip(UI_LEGACY_NODE_TYPES))),
    ];
}

/** @return array<string, string> `from|to` => confidence of every edge of a type */
function uiLegacyConfidences(string $type): array
{
    $found = [];
    foreach (uiLegacyScan()['graph']->edges() as $edge) {
        if ($edge->type->value === $type) {
            $found["{$edge->from}|{$edge->to}"] = $edge->confidence->value;
        }
    }
    ksort($found);

    return $found;
}

/** @return list<string> */
function uiLegacyIds(): array
{
    return array_map(fn ($n): string => $n->id, uiLegacyScan()['graph']->nodes());
}

it('reads every expected edge and node from EXPECTED.md', function () {
    $report = uiLegacyAccuracy();

    $edges = array_intersect_key($report->edges, array_flip(UI_LEGACY_EDGE_TYPES));
    $nodes = array_intersect_key($report->nodes, array_flip(UI_LEGACY_NODE_TYPES));
    // 11 `includes` (7 stated, 4 more legacy ones), 4 `triggers`, 4 `navigates_to`; 13 pages and 38 elements.
    expect(array_map(fn (array $g): int => count($g['expected']), $edges))->toBe(['includes' => 11, 'navigates_to' => 4, 'triggers' => 4])
        ->and(array_map(fn (array $g): int => count($g['expected']), $nodes))->toBe(['page' => 13, 'ui_element' => 38]);
});

it('emits no edge or node the ground truth does not have', function () {
    foreach (uiLegacyGroups(uiLegacyAccuracy()) as ['expected' => $expected, 'actual' => $actual]) {
        expect(array_values(array_diff($actual, $expected)))->toBe([]);
    }
});

it('misses no expected edge or node', function () {
    foreach (uiLegacyGroups(uiLegacyAccuracy()) as ['expected' => $expected, 'actual' => $actual]) {
        expect(array_values(array_diff($expected, $actual)))->toBe([]);
    }
});

it('gives every `includes` edge the confidence, directive and via EXPECTED.md states', function () {
    $expected = [];
    foreach (uiLegacyExpected()->rows('includes') as $row) {
        $expected["{$row[0]}|{$row[1]}"] = [
            'directive' => $row[2],
            'via' => $row[2] === 'livewire' && $row[3] !== '—' ? $row[3] : null,
            'confidence' => array_values(array_intersect($row, ['certain', 'inferred']))[0],
        ];
    }

    $actual = [];
    foreach (uiLegacyScan()['graph']->edges() as $edge) {
        if ($edge->type->value === 'includes') {
            $actual["{$edge->from}|{$edge->to}"] = [
                'directive' => $edge->meta['directive'],
                'via' => $edge->meta['directive'] === 'livewire' ? ($edge->meta['via'] ?? null) : null,
                'confidence' => $edge->confidence->value,
            ];
        }
    }
    ksort($expected);
    ksort($actual);

    expect($actual)->toBe($expected)
        ->and(count(array_filter($actual, fn (array $e): bool => $e['confidence'] === 'inferred')))->toBe(2);
});

it('gives every `triggers` and `navigates_to` edge the confidence EXPECTED.md states', function () {
    $expected = ExpectedGraph::fromFile(E2E_UI_LEGACY.'/EXPECTED.md');

    $navigates = [];
    foreach ($expected->rows('navigates_to') as [$from, $to, $confidence]) {
        $navigates["{$from}|{$to}"] = $confidence;
    }
    ksort($navigates);
    expect(uiLegacyConfidences('navigates_to'))->toBe($navigates);

    // "All are `certain`" is the prose under the `triggers` table.
    $triggers = [];
    foreach ($expected->rows('triggers') as [$from, $to]) {
        $triggers["{$from}|{$to}"] = 'certain';
    }
    ksort($triggers);
    expect(uiLegacyConfidences('triggers'))->toBe($triggers);
});

it('submits exactly the buttons and forms that name the approve route, all certain', function () {
    $expected = [];
    foreach (ExpectedGraph::fromFile(E2E_UI_LEGACY.'/EXPECTED.md')->nodeIds('ui_element') as $id) {
        if (str_contains($id, ':POST:orders.approve')) {
            $expected["{$id}|route:POST:/orders/{order}/approve"] = 'certain';
        }
    }
    ksort($expected);

    expect(uiLegacyConfidences('submits_to'))->toBe($expected)->and($expected)->toHaveCount(18);
});

it('gives every element the label and confidence EXPECTED.md states', function () {
    $graph = uiLegacyScan()['graph'];
    foreach (ExpectedGraph::fromFile(E2E_UI_LEGACY.'/EXPECTED.md')->rows('ui_element') as [$id, $label]) {
        expect($graph->node($id)?->label)->toBe($label, $id)
            ->and($graph->node($id)?->confidence)->toBe(Confidence::Certain, $id);
    }
});

it('reports the embeds it cannot name, with the reason and the line', function () {
    $expected = [];
    foreach (ExpectedGraph::fromFile(E2E_UI_LEGACY.'/EXPECTED.md')->rows('unresolved') as [$name, $reason, $at]) {
        $expected[$name] = [$reason, [$at]];
    }
    $actual = [];
    foreach (uiLegacyScan()['unresolved'] as $entry) {
        if ($entry['kind'] === 'livewire') {
            $actual[$entry['target']['value']] = [$entry['target']['reason'], $entry['evidence']];
        }
    }
    ksort($expected);
    ksort($actual);

    expect($actual)->toBe($expected)->and($expected)->toHaveCount(4);
});

it('honours the "must not be emitted" list of EXPECTED.md', function () {
    $graph = uiLegacyScan()['graph'];
    $ids = uiLegacyIds();
    $edges = $graph->edges();

    // 1: no embed edge for a component that has no class or a name only known at run time.
    foreach ($edges as $edge) {
        expect($edge->to)->not->toContain('legacy-widget')->not->toContain('dynamic-component')->not->toContain('$widget');
    }
    $embeds = array_values(array_filter($edges, fn ($e): bool => ($e->meta['directive'] ?? null) === 'livewire'));
    expect($embeds)->toHaveCount(5);

    // 2: the component found only under the other default namespace is never `certain`.
    $legacy = array_values(array_filter($embeds, fn ($e): bool => ($e->meta['via'] ?? null) === 'legacy-namespace'));
    expect($legacy)->toHaveCount(1)
        ->and($legacy[0]->confidence)->toBe(Confidence::Inferred)
        ->and(array_filter($embeds, fn ($e): bool => $e->to === 'page:livewire.order-search' && $e->confidence === Confidence::Certain))->toBe([]);

    // 3: no `triggers` edge for a magic action or for a method the class does not declare, and no node for them.
    foreach ($edges as $edge) {
        if ($edge->type->value === 'triggers') {
            expect($edge->from)->not->toContain('$toggle')->not->toContain(':archive');
            expect($edge->to)->not->toContain('@archive')->not->toContain('@$toggle');
        }
    }
    expect(array_filter($ids, fn (string $id): bool => str_contains($id, 'OrderNotes@archive') || str_contains($id, 'OrderNotes@$toggle')))->toBe([]);

    // 4, 5: no label keeps markup from an attribute, the `name` attribute, a raw plural string or a raw call.
    foreach ($graph->nodes() as $node) {
        if ($node->type->value === 'ui_element') {
            expect($node->label)->not->toContain('Processing')->not->toContain('spinner')->not->toContain('<span')
                ->not->toContain('btn-assign')->not->toContain('{{')->not->toContain('__(')->not->toContain('@lang')
                ->not->toContain('{1}')->not->toContain('[2,*]')->not->toContain(':count');
        }
    }

    // 6: a script button never reaches a route; none exists for a reset, icon-only, dismiss, `wire:`, `formaction`,
    // `$attributes` or in-link button (checked by line, so a button of that shape cannot be listed under any other id).
    foreach ($edges as $edge) {
        if (str_contains($edge->from, ':button:JS:')) {
            expect($edge->type->value)->toBeIn(['contains', 'authorized_by', 'protected_by']);
        }
    }
    $forbidden = [
        'resources/views/orders/actions.blade.php' => [5, 15, 16, 17, 18, 19, 20],
        'resources/views/orders/show.blade.php' => [46],
    ];
    foreach ($graph->nodes() as $node) {
        if ($node->type->value === 'ui_element' && str_contains($node->id, ':button:')) {
            expect(in_array($node->line, $forbidden[$node->file] ?? [], true))->toBeFalse("{$node->id} is at a line EXPECTED.md says has no button element");
        }
    }
    $scripts = array_filter($ids, fn (string $id): bool => str_contains($id, ':button:JS:'));
    expect($scripts)->toHaveCount(11);

    // 7b: no node or `contains` edge of the component's page has evidence in the host view, whatever its id.
    foreach ($graph->nodes() as $node) {
        if (($node->meta['page'] ?? null) === 'components.order-row') {
            expect($node->file)->not->toBe('resources/views/orders/show.blade.php');
        }
    }
    foreach ($edges as $edge) {
        if ($edge->from === 'page:components.order-row' && $edge->type->value === 'contains') {
            expect(array_map(fn ($e): string => $e->file, $edge->evidence))->not->toContain('resources/views/orders/show.blade.php');
        }
    }

    // 7: nothing written inside a `@slot` of orders.show is copied into the component's page.
    $inRow = array_values(array_map(fn ($e): string => $e->to, array_filter($edges, fn ($e): bool => $e->type->value === 'contains' && $e->from === 'page:components.order-row')));
    sort($inRow);
    expect($inRow)->toBe(['ui_element:components.order-row:button:JS:#copy-row', 'ui_element:components.order-row:link:GET:orders.show'])
        ->and(array_values(array_map(fn ($e): string => $e->to, array_filter($edges, fn ($e): bool => $e->type->value === 'contains' && $e->from === 'page:orders.show' && str_contains($e->to, ':link:')))))
        ->toContain('ui_element:orders.show:link:GET:orders.show');
});
