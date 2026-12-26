<?php

use Mapit\Graph\Graph;
use Mapit\Scanner;
use Mapit\Tests\Support\AccuracyReport;
use Mapit\Tests\Support\ExpectedGraph;

const E2E_QUERIES = __DIR__.'/../Fixtures/apps/queries';

/** The layers EXPECTED.md states in full (ADR 0038): the rest of the graph belongs to other extractors. */
const QUERIES_EDGE_TYPES = ['reads', 'writes', 'calls'];

/** @return array{graph: Graph, unresolved: list<array<string, mixed>>} */
function queriesScan(): array
{
    static $scan = null;
    if ($scan === null) {
        $result = Scanner::staticOnly()->scan(E2E_QUERIES);
        $scan = ['graph' => $result->graph, 'unresolved' => $result->metadata['unresolved']];
    }

    return $scan;
}

function queriesAccuracy(): AccuracyReport
{
    return AccuracyReport::compare(ExpectedGraph::fromFile(E2E_QUERIES.'/EXPECTED.md'), queriesScan()['graph']);
}

/** @return list<array{expected: list<string>, actual: list<string>, inferred: int}> */
function queriesGroups(AccuracyReport $report): array
{
    return [
        ...array_values(array_intersect_key($report->edges, array_flip(QUERIES_EDGE_TYPES))),
        $report->nodes['table'],
    ];
}

/**
 * The rows of a table of EXPECTED.md whose heading is not a node or edge type, so `ExpectedGraph` skips it.
 *
 * @return list<list<string>>
 */
function queriesExpectedRows(string $heading): array
{
    $markdown = str_replace("\r\n", "\n", file_get_contents(E2E_QUERIES.'/EXPECTED.md'));
    $section = explode("\n### `{$heading}`", $markdown, 2)[1] ?? throw new RuntimeException("No `{$heading}` section.");

    return (new ExpectedGraph("### `rows`\n".preg_split('/^#/m', explode("\n", $section, 2)[1])[0]))->rows('rows');
}

/** @return list<string> `key operation reason` */
function queriesExpectedUnread(): array
{
    // `ExpectedGraph` does not know this table's header row.
    $rows = array_values(array_filter(
        queriesExpectedRows('meta.unresolved_queries'),
        static fn (array $row): bool => $row[0] !== 'key',
    ));

    return array_map(static fn (array $row): string => "{$row[0]} {$row[1]} {$row[2]}", $rows);
}

it('reads every expected edge and node from EXPECTED.md', function () {
    $report = queriesAccuracy();

    // The totals EXPECTED.md states; a parsing slip would silently inflate the scores.
    expect(array_map(static fn (string $type): int => count($report->edges[$type]['expected']), QUERIES_EDGE_TYPES))->toBe([17, 9, 11])
        ->and($report->nodes['table']['expected'])->toHaveCount(4)
        ->and(queriesExpectedUnread())->toHaveCount(7)
        ->and(queriesExpectedRows('metadata.unresolved'))->toHaveCount(5);
});

it('emits no edge or table the ground truth does not have', function () {
    foreach (queriesGroups(queriesAccuracy()) as ['expected' => $expected, 'actual' => $actual]) {
        expect(array_values(array_diff($actual, $expected)))->toBe([]);
    }
});

it('gives every edge the confidence, operation, via, table name source, role and evidence EXPECTED.md states', function () {
    $expected = [];
    foreach (['reads', 'writes'] as $type) {
        foreach (ExpectedGraph::fromFile(E2E_QUERIES.'/EXPECTED.md')->rows($type) as $row) {
            $expected[$row[0]] = array_slice($row, 1);
        }
    }
    foreach (ExpectedGraph::fromFile(E2E_QUERIES.'/EXPECTED.md')->rows('calls') as $row) {
        $expected[$row[0]] = array_slice($row, 1);
    }

    $checked = 0;
    foreach (queriesScan()['graph']->edges() as $edge) {
        if (! in_array($edge->type->value, QUERIES_EDGE_TYPES, true)) {
            continue;
        }
        $query = $edge->type->value === 'calls' ? [] : [
            $edge->meta['operation'] ?? null, $edge->meta['via'] ?? null,
            $edge->meta['table_via'] ?? null, $edge->meta['role'] ?? null,
        ];
        expect([$edge->confidence->value, ...$query, "{$edge->evidence[0]->file}:{$edge->evidence[0]->line}"])
            ->toBe($expected[$edge->id()] ?? null, $edge->id());
        $checked++;
    }

    // Guards against passing on an empty graph; recall itself is only reported, in docs/accuracy.md.
    expect($checked)->toBeGreaterThan(0);
});

it('lists every unreadable query in metadata.unresolved with its reason', function () {
    $expected = [];
    foreach (queriesExpectedRows('metadata.unresolved') as $row) {
        preg_match_all('/[\w\/]+\.php:\d+/', $row[2], $evidence);
        $expected[] = ['kind' => 'query', 'id' => $row[0], 'target' => ['by' => 'table', 'value' => $row[1]], 'evidence' => $evidence[0]];
    }
    $actual = array_values(array_filter(queriesScan()['unresolved'], static fn (array $e): bool => $e['kind'] === 'query'));

    expect($expected)->toHaveCount(5)->and($actual)->toBe($expected);
});

it('notes each unreadable query on its actor with its operation and reason', function () {
    $actual = [];
    foreach (queriesScan()['graph']->nodes() as $node) {
        foreach ($node->meta['unresolved_queries'] ?? [] as $site => $query) {
            expect($node->id)->toBe('service:App\Services\OrderNoteExports')
                ->and($query['from_method'])->toBe('run');
            $actual[] = "{$site} {$query['operation']} {$query['reason']}";
        }
    }
    sort($actual);

    expect($actual)->toBe(queriesExpectedUnread());
});

it('honours the "must not be emitted" list of EXPECTED.md', function () {
    $graph = queriesScan()['graph'];
    $edges = $graph->edges();
    $ids = array_map(static fn ($n): string => $n->id, $graph->nodes());
    $queries = array_values(array_filter($edges, static fn ($e): bool => in_array($e->type->value, ['reads', 'writes'], true) && str_starts_with($e->to, 'table:')));
    $evidence = [];
    foreach ($edges as $edge) {
        foreach ($edge->evidence as $found) {
            $evidence[] = "{$found->file}:{$found->line}";
        }
    }
    foreach (queriesScan()['unresolved'] as $entry) {
        $evidence = [...$evidence, ...$entry['evidence']];
    }

    // Nothing from the service whose queries cannot be read, and nothing for its DDL or `Schema::` lines.
    expect(array_filter($edges, static fn ($e): bool => $e->from === 'service:App\Services\OrderNoteExports'))->toBe([])
        ->and($evidence)->not->toContain('app/Services/OrderNoteExports.php:23')
        ->not->toContain('app/Services/OrderNoteExports.php:24');
    // No table named after a `Schema::` argument, a CTE, an alias, or a table of another connection.
    expect($ids)->not->toContain('table:order_exports')->not->toContain('table:recent')->not->toContain('table:order_stats')
        ->not->toContain('table:n')->not->toContain('table:o');
    expect(array_filter($ids, static fn (string $id): bool => str_starts_with($id, 'table:') && str_contains($id, ' ')))->toBe([]);

    foreach ($queries as $edge) {
        // A builder kept in a variable is not a query: `purge` only deletes.
        if ($edge->from === 'service:App\Repositories\OrderNoteRepository' && ($edge->meta['from_method'] ?? null) === 'purge') {
            expect($edge->type->value)->toBe('writes', $edge->id());
        }
        // A write is only ever to the table the query writes, never to a joined one or a subquery's.
        if ($edge->type->value === 'writes') {
            expect($edge->meta['role'])->toBe('target', $edge->id());
        }
        // The caller of a returned builder may write.
        if (($edge->meta['from_method'] ?? null) === 'recentQuery') {
            expect($edge->meta['operation'])->toBe('unknown', $edge->id());
        }
        // Neither `DB::transaction` nor `DB::connection` is a query.
        expect(strtolower($edge->meta['method']))->not->toBeIn(['transaction', 'connection'], $edge->id());
    }

    // The injected connection is not a service of the app.
    expect($ids)->not->toContain('service:Illuminate\Database\ConnectionInterface');
    foreach ($edges as $edge) {
        expect($edge->to)->not->toContain('ConnectionInterface');
    }
});
