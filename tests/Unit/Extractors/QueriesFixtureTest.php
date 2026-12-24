<?php

use Mapit\Graph\Graph;
use Mapit\Scanner;
use Mapit\Tests\Support\ExpectedGraph;

const QUERIES_SCAN_FIXTURE = __DIR__.'/../../Fixtures/apps/queries';

function scanQueries(): Graph
{
    static $graph = null;

    return $graph ??= Scanner::staticOnly()->scan(QUERIES_SCAN_FIXTURE)->graph;
}

/** @return list<string> `id confidence operation via table_via role file:line` */
function expectedQueryEdges(string $type): array
{
    $rows = [];
    foreach (ExpectedGraph::fromFile(QUERIES_SCAN_FIXTURE.'/EXPECTED.md')->rows($type) as $row) {
        $rows[] = implode(' ', $row);
    }
    sort($rows);

    return $rows;
}

/** @return list<string> */
function actualQueryEdges(string $type): array
{
    $rows = [];
    foreach (scanQueries()->edges() as $edge) {
        if ($edge->type->value !== $type || ! str_starts_with($edge->to, 'table:')) {
            continue;
        }
        $rows[] = implode(' ', [
            $edge->id(), $edge->confidence->value, $edge->meta['operation'] ?? '-', $edge->meta['via'] ?? '-',
            $edge->meta['table_via'] ?? '-', $edge->meta['role'] ?? '-', "{$edge->evidence[0]->file}:{$edge->evidence[0]->line}",
        ]);
    }
    sort($rows);

    return $rows;
}

/** Exact equality, so every "must NOT be emitted" edge would show up as extra. */
it('emits exactly the expected edges', function (string $type, int $count) {
    $expected = expectedQueryEdges($type);
    expect($expected)->toHaveCount($count);

    $report = ExpectedGraph::diff($type, $expected, actualQueryEdges($type));
    expect($report)->toBe('', "\n".$report);
})->with([['writes', 9], ['reads', 17]]);

it('emits exactly the expected calls, and no service for the connection', function () {
    $expected = array_map(
        static fn (array $row): string => "{$row[0]} {$row[1]} {$row[2]}",
        ExpectedGraph::fromFile(QUERIES_SCAN_FIXTURE.'/EXPECTED.md')->rows('calls'),
    );
    $actual = [];
    foreach (scanQueries()->edges() as $edge) {
        if ($edge->type->value === 'calls') {
            $actual[] = "{$edge->id()} {$edge->confidence->value} {$edge->evidence[0]->file}:{$edge->evidence[0]->line}";
        }
    }
    sort($expected);
    sort($actual);

    $report = ExpectedGraph::diff('calls', $expected, $actual);
    expect($report)->toBe('', "\n".$report)
        ->and(scanQueries()->node('service:Illuminate\Database\ConnectionInterface'))->toBeNull();
});

it('gives each table one node, defined by its migration when it has one', function () {
    $actual = [];
    foreach (scanQueries()->nodes() as $node) {
        if ($node->type->value === 'table') {
            $actual[$node->id] = $node->file === null ? null : "{$node->file}:{$node->line}";
        }
    }
    ksort($actual);

    expect($actual)->toBe([
        'table:order_archive' => null,
        'table:order_notes' => 'database/migrations/2026_01_01_000002_create_order_notes_table.php:11',
        'table:orders' => 'database/migrations/2026_01_01_000001_create_orders_table.php:11',
        'table:reporting.order_stats' => null,
    ]);
});

it('draws nothing from the service whose queries cannot be read', function () {
    $from = array_filter(
        scanQueries()->edges(),
        static fn ($edge): bool => $edge->from === 'service:App\Services\OrderNoteExports',
    );

    expect($from)->toBe([]);
});

it('notes the queries whose table cannot be read', function () {
    $actor = 'service:App\Services\OrderNoteExports';
    $file = 'app/Services/OrderNoteExports.php';
    $unread = static fn (string $operation, string $reason): array => ['from_method' => 'run', 'operation' => $operation, 'reason' => $reason];

    expect(scanQueries()->node($actor)->meta['unresolved_queries'])->toEqual([
        "{$file}:16" => $unread('select', 'variable'),
        "{$file}:17" => $unread('select', 'config'),
        "{$file}:18" => $unread('delete', 'property'),
        "{$file}:19" => $unread('select', 'expression'),
        "{$file}:20" => $unread('select', 'raw-sql'),
        "{$file}:21" => $unread('select', 'raw-sql'),
        "{$file}:22" => $unread('select', 'raw-sql'),
    ]);

    $entries = array_values(array_filter(
        Scanner::staticOnly()->scan(QUERIES_SCAN_FIXTURE)->metadata['unresolved'],
        static fn (array $entry): bool => $entry['kind'] === 'query',
    ));
    $entry = static fn (string $reason, int ...$lines): array => [
        'kind' => 'query', 'id' => $actor, 'target' => ['by' => 'table', 'value' => $reason],
        'evidence' => array_map(static fn (int $line): string => "{$file}:{$line}", $lines),
    ];

    expect($entries)->toBe([
        $entry('config', 17), $entry('expression', 19), $entry('property', 18), $entry('raw-sql', 20, 21, 22), $entry('variable', 16),
    ]);
});

it('never copies the SQL text into meta', function () {
    $meta = [];
    foreach ([...scanQueries()->edges(), ...scanQueries()->nodes()] as $item) {
        $meta[] = $item->meta;
    }

    expect(json_encode($meta))->not->toContain('count(n.id)')->not->toContain('created_at < ?')->not->toContain('with recent');
});

it('reports the table no migration creates, and no used table as lacking a model', function () {
    $problems = array_values(array_filter(
        Scanner::staticOnly()->scan(QUERIES_SCAN_FIXTURE)->metadata['problems'],
        static fn (array $p): bool => str_starts_with($p['code'], 'table_'),
    ));

    expect(array_map(static fn (array $p): string => "{$p['code']} {$p['severity']} {$p['node']} {$p['file']}:{$p['line']}", $problems))
        ->toBe(['table_without_migration low table:order_archive app/Jobs/PruneOrderNotesJob.php:15']);
});
