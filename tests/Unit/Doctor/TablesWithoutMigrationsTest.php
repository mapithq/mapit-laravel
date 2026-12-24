<?php

use Mapit\Doctor\Doctor;
use Mapit\Doctor\Problem;
use Mapit\Graph\Confidence;
use Mapit\Graph\EdgeType;
use Mapit\Graph\Graph;
use Mapit\Graph\NodeType;
use Mapit\Support\ProjectFiles;

const ORDER_JOB = 'job:App\Jobs\PruneOrdersJob';

/** A graph with one migrated table, `orders`, and a job that queries `$table`. */
function queriedTable(
    string $table = 'order_archive',
    array $meta = ['via' => 'query-builder'],
    Confidence $confidence = Confidence::Certain,
    EdgeType $type = EdgeType::Writes,
    bool $migrated = true,
): Graph {
    $graph = new Graph;
    if ($migrated) {
        $graph->addNode(makeNode('table:orders', NodeType::Table, 'database/migrations/2026_create_orders_table.php', 9, 'orders'));
    }
    $graph->addNode(makeNode(ORDER_JOB, NodeType::Job));
    $graph->addNode(makeNode("table:{$table}", NodeType::Table, null, null, $table));
    $graph->addEdge(makeEdge(ORDER_JOB, "table:{$table}", $type, $meta, $confidence, [ev('app/Jobs/PruneOrdersJob.php', 15)]));

    return $graph;
}

/** @return list<Problem> */
function withoutMigration(Graph $graph, ?ProjectFiles $files = null): array
{
    return array_values(array_filter(
        (new Doctor)->diagnose($graph, files: $files),
        static fn (Problem $p): bool => $p->code === 'table_without_migration',
    ));
}

/** @param  array<string, string>  $files  relative path => contents */
function appWith(array $files): ProjectFiles
{
    $root = sys_get_temp_dir().'/mapit-doctor-'.bin2hex(random_bytes(6));
    foreach (['app/.keep' => ''] + $files as $path => $contents) {
        $full = "{$root}/{$path}";
        if (! is_dir(dirname($full))) {
            mkdir(dirname($full), 0777, true);
        }
        file_put_contents($full, $contents);
    }
    $GLOBALS['mapit_doctor_apps'][] = $root;

    return ProjectFiles::for($root);
}

afterEach(function () {
    foreach ($GLOBALS['mapit_doctor_apps'] ?? [] as $root) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($root);
    }
    unset($GLOBALS['mapit_doctor_apps']);
});

it('reports a queried table that no migration creates, at the query', function (string $via, EdgeType $type) {
    $problems = withoutMigration(queriedTable(meta: ['via' => $via], type: $type), appWith([]));

    expect($problems)->toHaveCount(1)
        ->and($problems[0]->severity->value)->toBe('low')
        ->and($problems[0]->node)->toBe('table:order_archive')
        ->and("{$problems[0]->file}:{$problems[0]->line}")->toBe('app/Jobs/PruneOrdersJob.php:15')
        ->and($problems[0]->message)->toContain('order_archive', 'no migration creates it')
        ->and($problems[0]->fix)->toContain('create_order_archive_table');
})->with(['query-builder', 'raw-sql'])->with([EdgeType::Writes, EdgeType::Reads]);

it('reports a table once, at the first query by file and line', function () {
    $graph = queriedTable();
    $graph->addEdge(makeEdge(ORDER_JOB, 'table:order_archive', EdgeType::Reads, ['via' => 'raw-sql'], evidence: [ev('app/Jobs/PruneOrdersJob.php', 12)]));

    expect(array_column(withoutMigration($graph), 'line'))->toBe([12]);
});

it('says nothing without a certain query that bypasses a model', function (Graph $graph) {
    expect(withoutMigration($graph))->toBe([]);
})->with([
    'inferred' => fn () => queriedTable(confidence: Confidence::Inferred),
    'not a query edge' => fn () => queriedTable(meta: []),
    'no migrations at all' => fn () => queriedTable(migrated: false),
    'a connection prefix' => fn () => queriedTable('reporting.order_stats'),
    'a framework table' => fn () => queriedTable('sessions'),
    'a package table' => fn () => queriedTable('activity_log'),
    'a PostgreSQL catalog' => fn () => queriedTable('pg_indexes'),
    'a SQLite catalog' => fn () => queriedTable('sqlite_master'),
]);

it('leaves a table with a model to model_without_migration', function () {
    $graph = queriedTable();
    $graph->addNode(makeNode('model:App\Models\Archive', NodeType::Model));
    $graph->addEdge(makeEdge('model:App\Models\Archive', 'table:order_archive', EdgeType::MapsToTable));

    expect(withoutMigration($graph))->toBe([]);
});

it('says nothing when the schema is dumped', function () {
    expect(withoutMigration(queriedTable(), appWith(['database/schema/mysql-schema.sql' => 'create table x (id int);'])))->toBe([])
        ->and(withoutMigration(queriedTable(), appWith(['database/schema/.gitignore' => '*'])))->toHaveCount(1);
});

it('says nothing about a table a migration names in a way Mapit does not read', function (string $path, string $source) {
    expect(withoutMigration(queriedTable(), appWith([$path => "<?php\n{$source}\n"])))->toBe([]);
})->with([
    'a view' => ['database/migrations/2026_views.php', 'DB::statement("CREATE OR REPLACE VIEW order_archive AS SELECT 1");'],
    'raw DDL' => ['database/migrations/2026_raw.php', 'DB::statement(\'create table if not exists `order_archive` (id int)\');'],
    'a constant' => ['database/migrations/2026_const.php', "const TABLE = 'order_archive';\nSchema::create(self::TABLE, fn () => null);"],
    'an altered table' => ['database/migrations/2026_alter.php', "Schema::table('order_archive', fn () => null);"],
    'another case' => ['database/migrations/2026_case.php', 'Schema::create("Order_Archive", fn () => null);'],
    'a vendor migration' => ['vendor/acme/archive/database/migrations/create_archive.php', "Schema::create('order_archive', fn () => null);"],
    'a vendor stub' => ['vendor/acme/archive/database/migrations/create_archive.php.stub', "Schema::create('order_archive', fn () => null);"],
    'a vendor migration at the package root' => ['vendor/acme/archive/migrations/create_archive.php', "Schema::create('order_archive', fn () => null);"],
]);

it('is not silenced by a longer or unrelated name', function () {
    $files = appWith([
        'database/migrations/2026_other.php' => "<?php Schema::create('order_archive_lines', fn () => null); // order_archive",
        'vendor/acme/archive/database/migrations/create.php' => "<?php Schema::create('order_archives', fn () => null);",
    ]);

    expect(withoutMigration(queriedTable(), $files))->toHaveCount(1);
});

it('does not ask for a model for a table that is read or written', function (EdgeType $type) {
    $graph = new Graph;
    $graph->addNode(makeNode('table:order_notes', NodeType::Table, 'database/migrations/2026_notes.php', 9, 'order_notes'));
    $graph->addNode(makeNode(ORDER_JOB, NodeType::Job));
    $unused = static fn () => array_values(array_filter((new Doctor)->diagnose($graph), static fn (Problem $p): bool => $p->code === 'table_without_model'));

    expect($unused())->toHaveCount(1);

    $graph->addEdge(makeEdge(ORDER_JOB, 'table:order_notes', $type, ['via' => 'query-builder'], Confidence::Inferred));

    expect($unused())->toBe([]);
})->with([EdgeType::Reads, EdgeType::Writes]);
