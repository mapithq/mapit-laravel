<?php

use Illuminate\Support\Facades\Artisan;
use Mapit\Scanner;
use Mapit\ScanResult;

const COMMANDS_FIXTURE = __DIR__.'/../../Fixtures/apps/commands';

function scanCommands(): ScanResult
{
    static $result = null;

    return $result ??= Scanner::staticOnly()->scan(COMMANDS_FIXTURE);
}

/** @return list<string> `type target`, with the operation of a query */
function commandEdges(string $from): array
{
    $edges = [];
    foreach (scanCommands()->graph->edges() as $edge) {
        if ($edge->from === $from) {
            $edges[] = trim("{$edge->type->value} {$edge->to} ".($edge->meta['operation'] ?? ''));
        }
    }
    sort($edges);

    return $edges;
}

it('has one node for each command whose name can be read', function () {
    $commands = [];
    foreach (scanCommands()->graph->nodes() as $node) {
        if ($node->type->value === 'command') {
            $commands[$node->id] = $node->meta['class'] ?? 'closure';
        }
    }
    ksort($commands);

    expect($commands)->toBe([
        'command:orders:archive' => 'App\Console\Commands\ArchiveOrders',
        'command:orders:check' => 'App\Tools\CheckOrders',
        'command:orders:count' => 'App\Console\Commands\CountOrders',
        'command:orders:flush' => 'closure',
        'command:orders:import' => 'App\Tools\ImportOrders',
        'command:orders:ping' => 'App\Console\Commands\PingOrders',
        'command:orders:prune' => 'App\Console\Commands\PruneOrderNotes',
        'command:orders:report' => 'App\Console\Commands\ReportOrders',
        'command:orders:sync' => 'App\Console\Commands\SyncOrders',
    ]);
});

it('draws what the command does', function (string $command, array $edges) {
    expect(commandEdges("command:{$command}"))->toBe($edges);
})->with([
    'scheduled, a service, a query and a job' => ['orders:prune', [
        'calls service:App\Services\OrderExporter',
        'dispatches job:App\Jobs\RebuildOrderTotals',
        'writes table:order_notes delete',
    ]],
    'a signature attribute, a model write and raw SQL' => ['orders:archive', [
        'reads table:order_notes select',
        'writes model:App\Models\Order',
    ]],
    'a name property and an external API' => ['orders:sync', ['requests_external external_api:api.example.com']],
    'AsCommand with an alias, run by __invoke' => ['orders:report', ['reads table:order_notes select']],
    'handle() of an abstract base' => ['orders:count', ['reads table:orders select']],
    'outside the Console namespace' => ['orders:import', ['writes table:order_imports insert']],
    'a plain Symfony command' => ['orders:check', ['reads table:orders select']],
    'a closure in the route files' => ['orders:flush', ['writes table:order_drafts truncate']],
    'nothing to draw' => ['orders:ping', []],
]);

it('follows the services a command calls', function () {
    expect(commandEdges('service:App\Services\OrderExporter'))->toBe(['writes table:order_exports insert']);
});

it('keeps one node for a scheduled command, with the schedule edge', function () {
    $node = scanCommands()->graph->node('command:orders:prune');

    expect(commandEdges('scheduler:schedule'))->toBe(['schedules command:orders:prune'])
        ->and("{$node->file}:{$node->line}")->toBe('app/Console/Commands/PruneOrderNotes.php:10')
        ->and(array_map(static fn ($e): string => $e->extractor, $node->evidence))->toContain('CommandExtractor', 'ScheduleExtractor');
});

it('notes an unreadable table on the command', function () {
    $node = scanCommands()->graph->node('command:orders:archive');

    expect(array_values($node->meta['unresolved_queries']))->toBe([['from_method' => 'handle', 'operation' => 'select', 'reason' => 'expression']]);
});

it('lists the commands whose name cannot be read, and gives them no node or edge', function () {
    $entries = array_values(array_filter(scanCommands()->metadata['unresolved'], static fn (array $e): bool => $e['kind'] === 'command'));

    expect(array_map(static fn (array $e): string => "{$e['id']} {$e['evidence'][0]}", $entries))->toBe([
        'command:?:App\Console\Commands\TenantOrders app/Console/Commands/TenantOrders.php:8',
        'command:?:closure@routes/console.php:13 routes/console.php:13',
    ]);

    $problems = array_values(array_filter(
        scanCommands()->metadata['problems'],
        static fn (array $p): bool => str_contains($p['message'], 'artisan command'),
    ));
    expect($problems)->toHaveCount(2)
        ->and($problems[0]['severity'])->toBe('low')
        ->and($problems[0])->not->toHaveKey('node');
});

it('counts a table only commands use as used', function () {
    $problems = array_values(array_filter(
        scanCommands()->metadata['problems'],
        static fn (array $p): bool => str_starts_with($p['code'], 'table_'),
    ));

    // `order_exports` has no migration, and only the command's service writes it.
    expect(array_map(static fn (array $p): string => "{$p['code']} {$p['node']}", $problems))
        ->toBe(['table_without_migration table:order_exports']);
});

it('reaches the command and its schedule from a table', function (string $table, array $background) {
    $this->app->bind(Scanner::class, fn () => Scanner::staticOnly());
    $this->app->setBasePath(COMMANDS_FIXTURE);
    expect(Artisan::call('mapit:impact', ['target' => $table, '--json' => true]))->toBe(0);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect(array_column($report['background'], 'id'))->toBe($background);
})->with([
    'only a command' => ['order_imports', ['command:orders:import']],
    'a scheduled command, through its service' => ['order_exports', ['scheduler:schedule']],
]);
