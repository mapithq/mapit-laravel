<?php

use Mapit\Graph\Edge;
use Mapit\Graph\EdgeType;
use Mapit\Graph\NodeType;
use Mapit\Scanner;

/*
 * The `renders` rows of the `fragments` fixture that are delivered so far (ADR 0037). Rows of later
 * steps (a render in a service) are not read yet, and must not appear.
 */

const RENDERS_FIXTURE = __DIR__.'/../../Fixtures/apps/fragments';

const RENDERS_DELIVERED = ['today', '3'];

/** @return array<string, string> `from|page` => what the edge must say */
function fragmentsExpectedRenders(): array
{
    $markdown = str_replace("\r\n", "\n", file_get_contents(RENDERS_FIXTURE.'/EXPECTED.md'));
    preg_match_all('/^\| `((?:ca|service):[^`]+)` \| `([\w.-]+)` \| (\w+) \|([^|]*)\| `([^`]+)` \| (\w+) \|$/m', $markdown, $rows, PREG_SET_ORDER);

    $expected = [];
    foreach ($rows as [, $from, $page, $confidence, $meta, $evidence, $step]) {
        if (! in_array($step, RENDERS_DELIVERED, true)) {
            continue;
        }
        $from = str_replace('ca:', 'controller_action:App\Http\Controllers\\', $from);
        preg_match_all('/`([^`]+)`/', $meta, $cells);
        $says = [];
        foreach ($cells[1] as $cell) {
            [$key, $value] = array_pad(explode(': ', $cell, 2), 2, 'true');
            $says[$key] = $value;
        }
        ksort($says);
        $expected["{$from}|page:{$page}"] = "{$confidence} ".json_encode($says)." {$evidence}";
    }
    ksort($expected);

    return $expected;
}

/** @return list<Edge> `renders` edges that do not come from a `Route::view` */
function fragmentsRenders(): array
{
    $graph = Scanner::staticOnly()->scan(RENDERS_FIXTURE)->graph;

    return array_values(array_filter($graph->edges(), static fn (Edge $e): bool => $e->type === EdgeType::Renders
        && NodeType::fromId($e->from) !== NodeType::Route));
}

it('finds exactly the renders edges of the delivered steps', function () {
    $expected = fragmentsExpectedRenders();
    expect($expected)->toHaveCount(14);

    $actual = [];
    foreach (fragmentsRenders() as $edge) {
        $says = [];
        foreach ($edge->meta as $key => $value) {
            $says[$key] = $value === true ? 'true' : $value;
        }
        ksort($says);
        $where = "{$edge->evidence[0]->file}:{$edge->evidence[0]->line}";
        $actual["{$edge->from}|{$edge->to}"] = "{$edge->confidence->value} ".json_encode($says)." {$where}";
    }
    ksort($actual);

    expect($actual)->toBe($expected);
});

it('emits nothing that the fixture says must not be emitted', function () {
    $edges = fragmentsRenders();
    $targets = array_map(static fn (Edge $e): string => $e->to, $edges);

    expect($targets)->not->toContain('page:orders.partials.missing')
        ->and($targets)->not->toContain('page:orders.partials.note');

    foreach ($edges as $edge) {
        expect($edge->from)->not->toMatch('/@(viaHelper|viaCondition|dynamic)$/')
            ->and($edge->from)->not->toStartWith('job:')
            ->and($edge->from)->not->toStartWith('command:');
        if (preg_match('/@(index|modal|both|conditional|conditionals)$/', $edge->from) === 1) {
            expect($edge->meta)->not->toHaveKey('fragment');
        }
    }
});
