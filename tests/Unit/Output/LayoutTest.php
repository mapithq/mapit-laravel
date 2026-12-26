<?php

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** Calls a function of the viewer's layout in Node: it is plain JavaScript with no page around it. */
function viewerLayout(string $function, mixed ...$arguments): mixed
{
    $process = new Process([(new ExecutableFinder)->find('node')]);
    // The script goes in on stdin, so that no shell or command line limit touches it on any system.
    $process->setInput(file_get_contents(__DIR__.'/../../../resources/viewer/layout.js')
        ."\nprocess.stdout.write(JSON.stringify({$function}(...".json_encode($arguments, JSON_THROW_ON_ERROR).')));');
    $process->mustRun();

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @param  array<string, string>  $nodes  id => type
 * @param  list<array{string, string, string}>  $edges  from, type, to
 * @param  array<string, array{width?: int, height?: int}>  $sizes  drawn size of a node with its label, by id
 * @return array<string, array{x: int|float, y: int|float}>
 */
function layeredLayout(array $nodes, array $edges, string $focus, array $sizes = []): array
{
    return viewerLayout(
        'layeredPositions',
        array_map(static fn (string $id, string $type): array => ['id' => $id, 'type' => $type] + ($sizes[$id] ?? []) + ['width' => 80, 'height' => 40], array_keys($nodes), $nodes),
        array_map(static fn (array $e): array => ['from' => $e[0], 'type' => $e[1], 'to' => $e[2]], $edges),
        $focus,
    );
}

/** True when no two nodes share a place. */
function placedApart(array $positions): bool
{
    return count(array_unique(array_map(static fn (array $p): string => $p['x'].' '.$p['y'], $positions))) === count($positions);
}

$withoutNode = fn (): bool => (new ExecutableFinder)->find('node') === null;

it('puts the chain in layers from the page to the table', function () {
    $ids = ['page', 'button', 'route', 'action', 'service', 'model', 'table'];
    $at = layeredLayout(
        array_combine($ids, ['page', 'ui_element', 'route', 'controller_action', 'service', 'model', 'table']),
        [['page', 'contains', 'button'], ['button', 'submits_to', 'route'], ['route', 'handled_by', 'action'], ['action', 'calls', 'service'], ['service', 'writes', 'model'], ['model', 'maps_to_table', 'table']],
        'action',
    );
    $x = array_map(static fn (string $id) => $at[$id]['x'], $ids);
    $sorted = $x;
    sort($sorted);

    expect($x)->toBe($sorted)->and(array_unique($x))->toHaveCount(7);
})->skip($withoutNode, 'Node is not installed');

it('keeps the callers of the selected node on the other side from what it calls, whatever their type', function () {
    $at = layeredLayout(
        ['before' => 'service', 'selected' => 'service', 'after' => 'service'],
        [['before', 'calls', 'selected'], ['selected', 'calls', 'after']],
        'selected',
    );

    expect($at['before']['x'])->toBeLessThan($at['selected']['x'])
        ->and($at['after']['x'])->toBeGreaterThan($at['selected']['x']);
})->skip($withoutNode, 'Node is not installed');

it('puts the action that renders a selected page before it, and its own chain after it', function () {
    $at = layeredLayout(
        ['show' => 'controller_action', 'page' => 'page', 'button' => 'ui_element', 'route' => 'route', 'update' => 'controller_action'],
        [['show', 'renders', 'page'], ['page', 'contains', 'button'], ['button', 'submits_to', 'route'], ['route', 'handled_by', 'update'], ['update', 'navigates_to', 'route']],
        'page',
    );

    expect($at['show']['x'])->toBeLessThan($at['page']['x'])
        ->and($at['page']['x'])->toBeLessThan($at['button']['x'])
        ->and($at['route']['x'])->toBeLessThan($at['update']['x']);
})->skip($withoutNode, 'Node is not installed');

it('draws an event before its listener, although the edge is stored the other way', function () {
    $at = layeredLayout(
        ['action' => 'controller_action', 'event' => 'event', 'listener' => 'listener'],
        [['action', 'dispatches', 'event'], ['listener', 'listens', 'event']],
        'action',
    );

    expect($at['event']['x'])->toBeLessThan($at['listener']['x']);
})->skip($withoutNode, 'Node is not installed');

it('places every node apart through cycles, several roots and nodes the selected one cannot reach', function () {
    $at = layeredLayout(
        ['a' => 'service', 'b' => 'service', 'c' => 'service', 'root' => 'page', 'alone' => 'table', 'other' => 'table'],
        [['a', 'calls', 'b'], ['b', 'calls', 'c'], ['c', 'calls', 'a'], ['root', 'includes', 'root'], ['other', 'references', 'alone']],
        'a',
    );

    expect($at)->toHaveCount(6)->and(placedApart($at))->toBeTrue();
})->skip($withoutNode, 'Node is not installed');

it('wraps a layer with many nodes into columns beside each other', function () {
    $nodes = ['service' => 'service'];
    $edges = [];
    for ($i = 0; $i < 40; $i++) {
        $nodes["t{$i}"] = 'table';
        $edges[] = ['service', 'reads', "t{$i}"];
    }
    $at = layeredLayout($nodes, $edges, 'service');
    unset($at['service']);
    $perColumn = array_count_values(array_map(static fn (array $p): string => (string) $p['x'], $at));

    expect(max($perColumn))->toBeLessThanOrEqual(12)->and($perColumn)->toHaveCount(4)->and(placedApart($at))->toBeTrue();
})->skip($withoutNode, 'Node is not installed');

it('keeps the rows apart when labels wrap over many lines', function (?float $aspect) {
    $nodes = ['action' => 'controller_action', 'a' => 'route', 'b' => 'route', 'c' => 'route'];
    $edges = [['a', 'handled_by', 'action'], ['b', 'handled_by', 'action'], ['c', 'handled_by', 'action']];
    $at = layeredLayout($nodes, $edges, 'action', array_fill_keys(['a', 'b', 'c'], ['width' => 180, 'height' => 190]));

    $rows = [$at['a']['y'], $at['b']['y'], $at['c']['y']];
    sort($rows);

    expect($rows[1] - $rows[0])->toBeGreaterThanOrEqual(190)->and($rows[2] - $rows[1])->toBeGreaterThanOrEqual(190);
})->with([null, 1.2])->skip($withoutNode, 'Node is not installed');

it('keeps the columns apart when labels are wide', function () {
    $at = layeredLayout(
        ['route' => 'route', 'action' => 'controller_action'],
        [['route', 'handled_by', 'action']],
        'action',
        array_fill_keys(['route', 'action'], ['width' => 320]),
    );

    expect($at['action']['x'] - $at['route']['x'])->toBeGreaterThanOrEqual(320);
})->skip($withoutNode, 'Node is not installed');

it('uses the layers under 20 drawn nodes until a layout is chosen by hand', function (int $nodes, ?bool $chosen, bool $layers) {
    expect(viewerLayout('useLayers', $nodes, $chosen))->toBe($layers);
})->with([
    [19, null, true],
    [20, null, false],
    [19, false, false],
    [20, true, true],
])->skip($withoutNode, 'Node is not installed');

/** How many pairs of edges with no node in common cross, drawn as straight lines. */
function crossedLines(array $at, array $edges): int
{
    $side = static fn (array $a, array $b, array $c): int => (($b['x'] - $a['x']) * ($c['y'] - $a['y']) - ($b['y'] - $a['y']) * ($c['x'] - $a['x'])) <=> 0;
    $crossed = 0;
    foreach ($edges as $i => [$from, , $to]) {
        foreach (array_slice($edges, $i + 1) as [$other, , $end]) {
            if (array_intersect([$from, $to], [$other, $end]) !== []) {
                continue;
            }
            [$a, $b, $c, $d] = [$at[$from], $at[$to], $at[$other], $at[$end]];
            $crossed += (int) ($side($a, $b, $c) * $side($a, $b, $d) < 0 && $side($c, $d, $a) * $side($c, $d, $b) < 0);
        }
    }

    return $crossed;
}

/** True when the straight line between two nodes keeps clear of a third one's circle. */
function passesBy(array $at, string $from, string $to, string $node): bool
{
    [$a, $b, $p] = [$at[$from], $at[$to], $at[$node]];
    [$dx, $dy] = [$b['x'] - $a['x'], $b['y'] - $a['y']];
    $t = max(0, min(1, (($p['x'] - $a['x']) * $dx + ($p['y'] - $a['y']) * $dy) / ($dx * $dx + $dy * $dy)));

    return hypot($p['x'] - $a['x'] - $t * $dx, $p['y'] - $a['y'] - $t * $dy) > 11;
}

it('crosses no lines where an order of the layers crosses none', function () {
    $nodes = ['s' => 'controller_action', 'm0' => 'service', 'm1' => 'service', 'm2' => 'service', 't0' => 'table', 't1' => 'table', 't2' => 'table'];
    $edges = [['s', 'calls', 'm0'], ['s', 'calls', 'm1'], ['s', 'calls', 'm2'], ['m0', 'reads', 't0'], ['m2', 'reads', 't0'], ['m1', 'reads', 't1'], ['m2', 'reads', 't2']];

    expect(crossedLines(layeredLayout($nodes, $edges, 's'), $edges))->toBe(0);
})->skip($withoutNode, 'Node is not installed');

it('does not run a line through a node that is not at its ends', function (array $nodes, array $edges, string $focus, array $clear) {
    $at = layeredLayout($nodes, $edges, $focus);

    expect(passesBy($at, ...$clear))->toBeTrue();
})->with([
    'past a layer it skips' => [
        ['page' => 'page', 'route' => 'route', 'action' => 'controller_action'],
        [['page', 'navigates_to', 'route'], ['route', 'handled_by', 'action'], ['action', 'renders', 'page']],
        'page', ['action', 'page', 'route'],
    ],
    'within one layer' => [
        ['s' => 'service', 'a' => 'table', 'b' => 'table', 'c' => 'table'],
        [['s', 'reads', 'a'], ['s', 'reads', 'b'], ['s', 'reads', 'c'], ['a', 'references', 'c']],
        's', ['a', 'c', 'b'],
    ],
])->skip($withoutNode, 'Node is not installed');

it('draws the same graph the same way in whatever order it is given', function () {
    $nodes = ['s' => 'service', 'a' => 'table', 'b' => 'table', 'c' => 'model', 'd' => 'job'];
    $edges = [['s', 'reads', 'a'], ['s', 'writes', 'b'], ['s', 'calls', 'c'], ['s', 'dispatches', 'd'], ['c', 'maps_to_table', 'a'], ['d', 'writes', 'b']];

    expect(layeredLayout(array_reverse($nodes), array_reverse($edges), 's'))->toEqualCanonicalizing(layeredLayout($nodes, $edges, 's'));
})->skip($withoutNode, 'Node is not installed');
