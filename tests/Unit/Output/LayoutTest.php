<?php

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the viewer's layout in Node: it is plain JavaScript with no page around it.
 *
 * @param  array<string, string>  $nodes  id => type
 * @param  list<array{string, string, string}>  $edges  from, type, to
 * @return array<string, array{x: int|float, y: int|float}>
 */
function layeredLayout(array $nodes, array $edges, string $focus): array
{
    $script = file_get_contents(__DIR__.'/../../../resources/viewer/layout.js')
        .'process.stdout.write(JSON.stringify(layeredPositions(...JSON.parse(require("fs").readFileSync(0, "utf8")))));';
    $process = new Process([(new ExecutableFinder)->find('node'), '-e', $script]);
    $process->setInput(json_encode([
        array_map(static fn (string $id, string $type): array => ['id' => $id, 'type' => $type, 'lines' => 1], array_keys($nodes), $nodes),
        array_map(static fn (array $e): array => ['from' => $e[0], 'type' => $e[1], 'to' => $e[2]], $edges),
        $focus,
    ]));
    $process->mustRun();

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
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
