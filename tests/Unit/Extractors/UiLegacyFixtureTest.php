<?php

use Mapit\Graph\Confidence;
use Mapit\Graph\Graph;
use Mapit\Impact\ImpactAnalyzer;
use Mapit\Scanner;
use Mapit\Tests\Support\ExpectedGraph;

const UI_LEGACY_APP = __DIR__.'/../../Fixtures/apps/ui-legacy';

function scanUiLegacy(): Graph
{
    static $graph;

    return $graph ??= Scanner::staticOnly()->scan(UI_LEGACY_APP)->graph;
}

it('has exactly the elements of EXPECTED.md, with their labels and lines', function () {
    $expected = ExpectedGraph::fromFile(UI_LEGACY_APP.'/EXPECTED.md');
    $graph = scanUiLegacy();

    $report = ExpectedGraph::diff('ui_element', $expected->nodeIds('ui_element'), ExpectedGraph::actualNodeIds($graph, 'ui_element'))
        .$expected->locationReport($graph, 'ui_element');

    expect($report)->toBe('', "\n".$report);
    foreach ($expected->rows('ui_element') as [$id, $label]) {
        expect($graph->node($id)?->label)->toBe($label, $id)
            ->and($graph->node($id)?->confidence)->toBe(Confidence::Certain, $id);
    }
});

it('says what a script button opens and which data it carries', function () {
    $rows = ExpectedGraph::fromFile(UI_LEGACY_APP.'/EXPECTED.md')->rows('script');
    $graph = scanUiLegacy();

    foreach ($rows as [$id, $opens, $data]) {
        $meta = $graph->node($id)?->meta ?? [];
        expect($meta['handler'] ?? null)->toBe('script', $id)
            ->and($meta['opens'] ?? null)->toBe($opens === '—' ? null : $opens, $id)
            ->and($meta['data'] ?? [])->toBe($data === '—' ? [] : explode(',', $data), $id);
    }

    $scripted = array_filter($graph->nodes(), static fn ($n): bool => ($n->meta['handler'] ?? null) === 'script');
    expect($scripted)->toHaveCount(count($rows));
});

it('never sends a script button to a route', function () {
    $sent = array_filter(scanUiLegacy()->edges(), static fn ($e): bool => str_contains($e->from, ':button:JS:')
        && in_array($e->type->value, ['navigates_to', 'submits_to'], true));

    expect($sent)->toBe([]);
});

it('submits every form button, the one outside its form included, to the approve route', function () {
    $from = [];
    foreach (scanUiLegacy()->edges() as $edge) {
        if ($edge->type->value === 'submits_to' && $edge->to === 'route:POST:/orders/{order}/approve') {
            $from[] = $edge->from;
        }
    }

    expect($from)->toHaveCount(18)->toContain('ui_element:orders.actions:form:POST:orders.approve');
});

it('reads legacy components with what they pass and whether they are looped', function () {
    $rows = ExpectedGraph::fromFile(UI_LEGACY_APP.'/EXPECTED.md')->rows('legacy_includes');
    $edges = [];
    foreach (scanUiLegacy()->edges() as $edge) {
        if (in_array($edge->meta['directive'] ?? null, ['component', 'componentFirst'], true)) {
            $edges["{$edge->from}|{$edge->to}"] = $edge;
        }
    }

    expect(array_keys($edges))->toEqualCanonicalizing(array_map(static fn (array $r): string => "{$r[0]}|{$r[1]}", $rows));
    foreach ($rows as [$from, $to, $directive, $component, $passes, $inLoop, $confidence, $at]) {
        $edge = $edges["{$from}|{$to}"];
        expect($edge->meta['directive'])->toBe($directive, $to)
            ->and($edge->meta['component'] ?? null)->toBe($component === '—' ? null : $component, $to)
            ->and($edge->meta['passes'] ?? null)->toBe($passes === '—' ? null : explode(',', $passes), $to)
            ->and($edge->meta['in_loop'] ?? null)->toBe($inLoop === '—' ? null : true, $to)
            ->and($edge->confidence->value)->toBe($confidence, $to)
            ->and(array_map(static fn ($e): string => "{$e->file}:{$e->line}", $edge->evidence))->toContain($at);
    }
});

it('includes the view of every Livewire component it can name, as EXPECTED.md says', function () {
    $rows = ExpectedGraph::fromFile(UI_LEGACY_APP.'/EXPECTED.md')->rows('includes');
    $expected = [];
    foreach ($rows as [$from, $to, $directive, $via, $confidence]) {
        if ($directive === 'livewire') {
            $expected["{$from}|{$to}"] = [$via === '—' ? null : $via, $confidence];
        }
    }
    $actual = [];
    foreach (scanUiLegacy()->edges() as $edge) {
        if (($edge->meta['directive'] ?? null) === 'livewire') {
            $actual["{$edge->from}|{$edge->to}"] = [$edge->meta['via'] ?? null, $edge->confidence->value];
        }
    }
    ksort($expected);
    ksort($actual);

    expect($actual)->toBe($expected);
});

it('reports the embeds it cannot name, and nothing for Livewire\'s own tags', function () {
    $rows = ExpectedGraph::fromFile(UI_LEGACY_APP.'/EXPECTED.md')->rows('unresolved');
    $result = Scanner::staticOnly()->scan(UI_LEGACY_APP);

    $expected = [];
    foreach ($rows as [$name, $reason, $at]) {
        $expected[$name] = [$reason, [$at]];
    }
    $actual = [];
    foreach ($result->metadata['unresolved'] as $entry) {
        if ($entry['kind'] === 'livewire') {
            $actual[$entry['target']['value']] = [$entry['target']['reason'], $entry['evidence']];
        }
    }
    ksort($expected);
    ksort($actual);

    expect($actual)->toBe($expected)
        ->and(array_filter($result->graph->nodes(), static fn ($n): bool => isset($n->meta['livewire_unresolved'])))->toBe([])
        ->and(array_column(array_filter($result->metadata['problems'], static fn (array $p): bool => str_contains($p['message'], 'Livewire')), 'severity'))->toBe(['low', 'low', 'low', 'low']);
});

it('runs the component method each wire element names', function () {
    $rows = ExpectedGraph::fromFile(UI_LEGACY_APP.'/EXPECTED.md')->rows('triggers');
    $graph = scanUiLegacy();

    $report = ExpectedGraph::diff('triggers', array_map(static fn (array $r): string => "{$r[0]}|triggers|{$r[1]}", $rows), ExpectedGraph::actualEdgeIds($graph, 'triggers'));
    expect($report)->toBe('', "\n".$report);
    foreach ($graph->edges() as $edge) {
        if ($edge->type->value === 'triggers') {
            expect($edge->confidence)->toBe(Confidence::Certain, $edge->from)
                ->and($graph->node($edge->to)?->file)->not->toBeNull($edge->to);
        }
    }
    expect($graph->node('ui_element:livewire.order-notes:livewire:POST:$toggle')?->meta['livewire']['magic'] ?? null)->toBeTrue();
});

it('reaches the page that embeds a component from the table its method writes', function () {
    $graph = scanUiLegacy();
    $report = (new ImpactAnalyzer)->analyze($graph, [['id' => 'table:order_notes', 'method' => null]])->toArray();

    expect(array_column($report['pages'], 'id'))->toContain('page:livewire.order-notes', 'page:orders.show');
});
