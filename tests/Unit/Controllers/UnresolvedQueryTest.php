<?php

use Mapit\Controllers\ChainWalker;
use Mapit\Doctor\Checks\UnresolvedReferences;
use Mapit\Doctor\GraphIndex;
use Mapit\Doctor\Severity;
use Mapit\Graph\Graph;
use Mapit\Scanner;
use Mapit\ScanResult;
use Mapit\Support\ProjectFiles;

/**
 * A temporary invented app; `$files` maps a path under `app/` to the body after the namespace.
 *
 * @param  array<string, string>  $files
 * @param  callable(string): mixed  $use
 */
function withQueryApp(array $files, callable $use, string $eol = "\n"): mixed
{
    $root = sys_get_temp_dir().'/mapit-unread-'.bin2hex(random_bytes(6));
    mkdir($root.'/app', 0777, true);
    file_put_contents($root.'/composer.json', '{"autoload":{"psr-4":{"App\\\\":"app/"}}}');
    $written = [];
    foreach ($files as $path => $source) {
        $file = "{$root}/app/{$path}";
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        $namespace = rtrim('App\\'.str_replace('/', '\\', dirname($path)), '\\.');
        file_put_contents($file, str_replace("\n", $eol, "<?php\n\nnamespace {$namespace};\n\n{$source}\n"));
        $written[] = $file;
    }

    try {
        return $use($root);
    } finally {
        array_map(unlink(...), $written);
        unlink($root.'/composer.json');
        $dirs = array_unique(array_map(dirname(...), $written));
        rsort($dirs);
        foreach ($dirs as $dir) {
            if ($dir !== "{$root}/app") {
                rmdir($dir);
            }
        }
        rmdir($root.'/app');
        rmdir($root);
    }
}

/** `App\Services\Probe::run()` with the given body; `extra` goes in the class, `more` are other files. */
function probeFiles(string $body, string $extra = '', array $more = [], string $header = 'class Probe'): array
{
    $source = <<<PHP
    use App\Models\Order;
    use App\Support\Tables;
    use Illuminate\Database\ConnectionInterface;
    use Illuminate\Database\DatabaseManager;
    use Illuminate\Support\Facades\Config;
    use Illuminate\Support\Facades\DB;

    {$header}
    {
        {$extra}

        public function run(ConnectionInterface \$db, DatabaseManager \$manager, string \$name, array \$options, \$unknown): mixed
        {
            {$body}
        }
    }
    PHP;

    return ['Services/Probe.php' => $source] + $more;
}

/** @return list<string> `table operation table_via role confidence` for edges, `? reason operation confidence` for the rest */
function probed(string $body, string $extra = '', array $more = [], string $header = 'class Probe', string $class = 'App\Services\Probe'): array
{
    return withQueryApp(probeFiles($body, $extra, $more, $header), function (string $root) use ($class): array {
        $analyzer = (new ChainWalker(ProjectFiles::for($root), new Graph, 'ControllerExtractor'))->analyzer;
        $rows = [];
        foreach ($analyzer->method($class, 'run') as $finding) {
            if ($finding->unresolved) {
                $rows[] = "? {$finding->meta['reason']} {$finding->meta['operation']} {$finding->confidence->value}";
            } elseif (str_starts_with($finding->target, 'table:')) {
                $rows[] = implode(' ', [
                    substr($finding->target, 6), $finding->meta['operation'], $finding->meta['table_via'],
                    $finding->meta['role'], $finding->confidence->value,
                ]);
            }
        }
        $rows = array_values(array_unique($rows));
        sort($rows);

        return $rows;
    });
}

it('records why a table name cannot be read', function (string $table, string $reason) {
    expect(probed("DB::table({$table})->get();", 'protected string $table = \'order_notes\'; private static $other = \'x\';'))
        ->toBe(["? {$reason} select certain"]);
})->with([
    ['$name', 'variable'],
    ['$unknown', 'variable'],
    ['$options[\'table\']', 'variable'],
    ['$this->table', 'property'],
    ['self::$other', 'property'],
    ['(new Order)->table', 'property'],
    ['config(\'notes.table\')', 'config'],
    ['config(\'notes.table\', \'order_notes\')', 'config'],
    ['env(\'TABLE\')', 'config'],
    ['config()->get(\'notes.table\')', 'config'],
    ['Config::get(\'notes.table\')', 'config'],
    ['\'order_\'.$name', 'expression'],
    ['"order_{$name}"', 'expression'],
    ['(new Order)->getTable()', 'expression'],
    ['$this->tableName()', 'expression'],
    ['$name ?: \'order_notes\'', 'expression'],
    ['DB::raw(\'order_notes n\')', 'expression'],
    ['Order::class', 'expression'],
]);

it('takes the operation from the call that runs the query', function () {
    expect(probed('DB::table($name)->where(\'id\', 1)->delete(); $db->table($name)->insert([]);'))->toBe([
        '? variable delete certain',
        '? variable insert certain',
    ])->and(probed('return DB::table($name)->latest();'))->toBe(['? variable unknown inferred']);
});

it('records nothing for a builder that is not run, or a name that is not a query', function () {
    expect(probed('DB::table($name); $q = $db->table($name)->where(\'x\', 1); $sql = DB::table($name)->toSql(); DB::connection($name)->table(\'a\');'))->toBe([])
        ->and(probed('$unknown->table($name)->delete(); DB::transaction($name); DB::connection($name);'))->toBe([]);
});

it('records nothing for a subquery given to table() or from()', function () {
    expect(probed('DB::table(DB::table(\'a\')->select(\'x\'), \'t\')->get();'))->toBe(['a select literal subquery certain'])
        ->and(probed('$sub = DB::table(\'a\'); DB::table($sub, \'t\')->get(); DB::query()->from(fn ($q) => $q->from(\'b\'), \'t\')->get();'))->toBe([
            'a select literal subquery certain',
            'b select literal subquery certain',
        ]);
});

it('keeps a schema.table literal silent, as a literal it cannot name', function () {
    expect(probed('DB::table(\'sales.orders\')->get(); DB::table(self::TABLE)->get();', 'const TABLE = \'sales.orders\';'))->toBe([]);
});

it('records an unreadable join or from() of a query that is run', function () {
    expect(probed('DB::table(\'a\')->join($name, \'x\', \'y\')->get();'))->toBe([
        '? variable select certain',
        'a select literal target certain',
    ])->and(probed('DB::query()->from(config(\'t\'))->get();'))->toBe(['? config select certain'])
        ->and(probed('DB::query()->from($name)->delete();'))->toBe(['? variable delete certain'])
        ->and(probed('DB::table(\'a\')->whereExists(fn ($q) => $q->from($name))->get();'))->toBe([
            '? variable select certain',
            'a select literal target certain',
        ])
        ->and(probed('DB::table(\'a\')->join($name, \'x\', \'y\');'))->toBe([]);
});

it('records an unreadable subquery only when its outer query is read', function () {
    expect(probed('DB::table(\'a\')->whereIn(\'id\', DB::table($name)->select(\'x\'))->get();'))->toBe([
        '? variable select certain',
        'a select literal target certain',
    ])->and(probed('$sub = DB::table($name); DB::table(\'a\')->joinSub($sub, \'s\', \'x\', \'y\')->update([]);'))->toBe([
        '? variable select certain',
        'a update literal target certain',
    ]);
});

it('records a connection that cannot be read, with the reason of its name', function () {
    expect(probed('DB::connection($name)->table(\'a\')->join(\'b\', \'x\', \'y\')->get();'))->toBe(['? variable select certain'])
        ->and(probed('$c = $manager->connection(config(\'db.other\')); $c->table(\'a\')->delete();'))->toBe(['? config delete certain'])
        ->and(probed('DB::connection($this->name)->table($name)->get();'))->toBe(['? property select certain'])
        ->and(probed('DB::connection(self::CONNECTION)->table(\'a\')->get();', 'const CONNECTION = \'reporting\';'))->toBe(['? expression select certain'])
        ->and(probed('DB::table(\'a\')->whereIn(\'id\', DB::connection($name)->table(\'b\')->select(\'x\'))->get();'))->toBe([
            '? variable select certain',
            'a select literal target certain',
        ])
        ->and(probed('DB::connection(null)->table(\'a\')->get();'))->toBe(['a select literal target certain']);
});

it('records a connection a constructor gives a property from something unreadable', function () {
    $property = <<<'PHP'
        private ConnectionInterface $other;
        private ConnectionInterface $made;
        public function __construct(DatabaseManager $manager, $factory) {
            $this->other = $manager->connection(config('db.other'));
            $this->made = $factory->make();
        }
        PHP;

    expect(probed('$this->other->table(\'a\')->get(); $this->made->table(\'b\')->delete();', $property))->toBe([
        '? config select certain',
        '? expression delete certain',
    ]);
});

it('reads a constant of the own class', function () {
    expect(probed('DB::table(self::TABLE)->get(); DB::table(static::TABLE)->delete(); DB::table(Probe::TABLE)->insert([]);', 'private const TABLE = \'order_notes as n\';'))->toBe([
        'order_notes delete constant target certain',
        'order_notes insert constant target certain',
        'order_notes select constant target certain',
    ]);
});

it('reads a constant of a parent, a trait, an interface and another class', function () {
    $more = [
        'Services/Base.php' => "abstract class Base\n{\n    protected const PARENT_TABLE = 'orders';\n}",
        'Support/Tables.php' => "final class Tables\n{\n    public const NOTES = 'order_notes';\n}",
        'Support/Named.php' => "interface Named\n{\n    const NAMED = 'order_named';\n}",
        'Support/HasTable.php' => "trait HasTable\n{\n    public const TRAITED = 'order_traits';\n}",
    ];

    expect(probed(
        'DB::table(self::PARENT_TABLE)->get(); DB::table(parent::PARENT_TABLE)->delete(); DB::table(Tables::NOTES)->get(); DB::table(self::NAMED)->get(); DB::table(self::TRAITED)->get();',
        'use \App\Support\HasTable;',
        $more,
        'class Probe extends Base implements \App\Support\Named',
    ))->toBe([
        'order_named select constant target certain',
        'order_notes select constant target certain',
        'order_traits select constant target certain',
        'orders delete constant target certain',
        'orders select constant target certain',
    ]);
});

it('reads a constant joined or read by from()', function () {
    expect(probed('DB::table(\'a\')->join(self::TABLE, \'x\', \'y\')->get(); DB::query()->from(self::TABLE)->get();', 'const TABLE = \'b\';'))->toBe([
        'a select literal target certain',
        'b select constant join certain',
    ]);
});

it('does not guess a constant it cannot read', function (string $constant, string $extra) {
    $more = ['Support/Tables.php' => "class Tables\n{\n    public const NOTES = 'order_'.'notes';\n    public const ALIAS = self::NOTES;\n}"];

    expect(probed("DB::table({$constant})->get();", $extra, $more))->toBe(['? expression select certain']);
})->with([
    ['self::TABLE', 'const TABLE = \'order_\'.\'notes\';'],
    ['self::TABLE', 'const TABLE = Tables::NOTES;'],
    ['self::TABLE', ''],
    ['Tables::NOTES', ''],
    ['Tables::ALIAS', ''],
    ['Tables::MISSING', ''],
    ['\Vendor\Package\Tables::NOTES', ''],
    ['$this::TABLE', 'const TABLE = \'a\';'],
]);

it('reads self:: where the method is written, and static:: only when no subclass changes it', function () {
    $base = ['Services/Base.php' => "use Illuminate\Support\Facades\DB;\n\nclass Base\n{\n    const TABLE = 'base_table';\n\n    public function selfRead()\n    {\n        DB::table(self::TABLE)->get();\n    }\n\n    public function staticRead()\n    {\n        DB::table(static::TABLE)->get();\n    }\n}"];

    // Probe overrides it: `self::` in Base still means Base, `static::` on a Probe means Probe.
    expect(probed('$this->selfRead();', 'const TABLE = \'probe_table\';', $base, 'class Probe extends Base'))->toBe(['base_table select constant target certain'])
        ->and(probed('$this->staticRead();', 'const TABLE = \'probe_table\';', $base, 'class Probe extends Base'))->toBe(['probe_table select constant target certain']);
});

it('does not read static:: in a class whose subclass redeclares the constant', function () {
    $more = ['Services/Child.php' => "class Child extends Probe\n{\n    const TABLE = 'child_table';\n}"];

    expect(probed('DB::table(static::TABLE)->get(); DB::table(self::TABLE)->delete();', 'const TABLE = \'order_notes\';', $more))->toBe([
        '? expression select certain',
        'order_notes delete constant target certain',
    ]);
});

/** Two queries of one reason, two on one line, and a service and a job as actors. */
function scanUnread(string $eol = "\n"): ScanResult
{
    $files = [
        'Jobs/PruneNotes.php' => "use App\Services\Notes;\nuse Illuminate\Contracts\Queue\ShouldQueue;\nuse Illuminate\Support\Facades\DB;\n\nclass PruneNotes implements ShouldQueue\n{\n    public function handle(Notes \$notes): void\n    {\n        DB::table(\$this->table)->delete();\n        \$notes->prune('order_notes');\n    }\n}",
        'Services/Notes.php' => "use Illuminate\Support\Facades\DB;\n\nclass Notes\n{\n    public function prune(string \$table): void\n    {\n        DB::table(\$table)->get();\n        DB::table(\$table)->delete();\n        DB::table(\$table)->get(); DB::table(config('t'))->delete();\n    }\n}",
    ];

    return withQueryApp($files, static fn (string $root): ScanResult => Scanner::staticOnly()->scan($root), $eol);
}

it('notes every unreadable query on its actor and lists one entry per actor and reason', function (string $eol) {
    $result = scanUnread($eol);
    $job = $result->graph->node('job:App\Jobs\PruneNotes');
    $service = $result->graph->node('service:App\Services\Notes');

    expect($job->meta['unresolved_queries'])->toEqual([
        'app/Jobs/PruneNotes.php:13' => ['operation' => 'delete', 'reason' => 'property', 'from_method' => 'handle'],
    ])->and($service->meta['unresolved_queries'])->toEqual([
        'app/Services/Notes.php:11' => ['operation' => 'select', 'reason' => 'variable', 'from_method' => 'prune'],
        'app/Services/Notes.php:12' => ['operation' => 'delete', 'reason' => 'variable', 'from_method' => 'prune'],
        // One entry per line: the write is kept.
        'app/Services/Notes.php:13' => ['operation' => 'delete', 'reason' => 'config', 'from_method' => 'prune'],
    ])->and($service->meta)->not->toHaveKey('unresolved_query_sites')
        ->and($service->file)->toBe('app/Services/Notes.php');

    $entries = array_values(array_filter($result->metadata['unresolved'], static fn (array $u): bool => $u['kind'] === 'query'));
    expect($entries)->toBe([
        ['kind' => 'query', 'id' => 'job:App\Jobs\PruneNotes', 'target' => ['by' => 'table', 'value' => 'property'], 'evidence' => ['app/Jobs/PruneNotes.php:13']],
        ['kind' => 'query', 'id' => 'service:App\Services\Notes', 'target' => ['by' => 'table', 'value' => 'config'], 'evidence' => ['app/Services/Notes.php:13']],
        ['kind' => 'query', 'id' => 'service:App\Services\Notes', 'target' => ['by' => 'table', 'value' => 'variable'], 'evidence' => ['app/Services/Notes.php:11', 'app/Services/Notes.php:12', 'app/Services/Notes.php:13']],
    ])->and(array_filter($result->graph->edges(), static fn ($e): bool => str_starts_with($e->to, 'table:')))->toBe([]);
})->with(["\n", "\r\n"]);

it('says in the doctor what it cannot tell', function () {
    $problems = array_values(array_filter(scanUnread()->metadata['problems'], static fn (array $p): bool => $p['code'] === 'unresolved'));

    expect(array_column($problems, 'severity'))->toBe(array_fill(0, 3, Severity::Low->value))
        ->and(array_column($problems, 'message'))->toContain(
            'A query here takes its table or connection name from a property; Mapit cannot tell which table it touches.',
            'A query here takes its table or connection name from a variable; Mapit cannot tell which table it touches. Used in 3 places.',
        )
        ->and($problems[0]['node'])->toBe('job:App\Jobs\PruneNotes')
        ->and($problems[0]['file'])->toBe('app/Jobs/PruneNotes.php');
});

it('words an unreadable query by why it could not be read', function (string $reason, string $why, string $fix) {
    $entry = ['kind' => 'query', 'id' => 'service:App\Services\Notes', 'target' => ['by' => 'table', 'value' => $reason], 'evidence' => ['app/Services/Notes.php:11']];
    [$problem] = iterator_to_array((new UnresolvedReferences)->run(new GraphIndex(new Graph, [$entry])), false);

    expect($problem->message)->toBe("A query here {$why}; Mapit cannot tell which table it touches.")
        ->and($problem->fix)->toBe($fix)
        ->and($problem->severity)->toBe(Severity::Low);
})->with(function () {
    $name = 'Nothing to do if this is intended; a literal table name or a class constant lets Mapit draw it.';

    return [
        ['variable', 'takes its table or connection name from a variable', $name],
        ['property', 'takes its table or connection name from a property', $name],
        ['config', 'takes its table or connection name from config() or env()', $name],
        ['expression', 'builds its table or connection name in code', $name],
        ['raw-sql', 'is raw SQL that Mapit cannot read', 'Nothing to do if this is intended; Mapit reads hand-written SQL only as one simple statement in a string literal.'],
    ];
});

it('reads hand-written SQL through every method that takes it', function (string $call, string $expected) {
    expect(probed($call.';'))->toBe([$expected]);
})->with([
    ["DB::select('select * from orders')", 'orders select literal target certain'],
    ["DB::selectOne('select * from orders')", 'orders select literal target certain'],
    ["DB::scalar('select count(*) from orders')", 'orders select literal target certain'],
    ["DB::cursor('select * from orders')", 'orders select literal target certain'],
    ["DB::insert('insert into orders (id) values (?)', [1])", 'orders insert literal target certain'],
    ["DB::update('update orders set n = 1')", 'orders update literal target certain'],
    ["DB::delete('delete from orders')", 'orders delete literal target certain'],
    ["DB::statement('delete from orders')", 'orders delete literal target certain'],
    ["DB::unprepared('update orders set n = 1')", 'orders update literal target certain'],
    ["DB::affectingStatement('replace into orders values (1)')", 'orders upsert literal target certain'],
    ["\DB::select('select * from orders')", 'orders select literal target certain'],
    ["DB::select(bindings: [], query: 'select * from orders')", 'orders select literal target certain'],
    ["DB::select(<<<'SQL'\n    select *\n    from orders\n    SQL)", 'orders select literal target certain'],
    ["\$db->delete('delete from orders')", 'orders delete literal target certain'],
    ["\$manager->select('select * from orders')", 'orders select literal target certain'],
    ["DB::connection('reporting')->select('select * from orders')", 'reporting.orders select literal target certain'],
    ["\$held = DB::connection('reporting'); \$held->statement('delete from orders')", 'reporting.orders delete literal target certain'],
    ["\$manager->connection('reporting')->insert('insert into orders values (1)')", 'reporting.orders insert literal target certain'],
]);

it('records SQL it cannot read, with the operation of the method', function (string $call, string $expected) {
    expect(probed($call.';', 'private const SQL = \'select * from orders\';'))->toBe([$expected]);
})->with([
    ['DB::select($name)', '? raw-sql select certain'],
    ['DB::selectOne(self::SQL)', '? raw-sql select certain'],
    ['DB::scalar(\'select count(*) from \'.$name)', '? raw-sql select certain'],
    ['DB::cursor("select * from {$name}")', '? raw-sql select certain'],
    ["DB::select(<<<SQL\n    select * from {\$name}\n    SQL)", '? raw-sql select certain'],
    ['DB::insert($name)', '? raw-sql insert certain'],
    ['DB::update($name)', '? raw-sql update certain'],
    ['DB::delete(\'delete z from orders o\')', '? raw-sql delete certain'],
    ['DB::statement($name)', '? raw-sql unknown certain'],
    ['DB::unprepared($name)', '? raw-sql unknown certain'],
    ['DB::affectingStatement($name)', '? raw-sql unknown certain'],
    ['DB::statement(DB::raw(\'delete from orders\'))', '? raw-sql unknown certain'],
    ['DB::select(...$options)', '? raw-sql select certain'],
    ['DB::statement(\'truncate table orders\')', '? raw-sql unknown certain'],
    ['DB::statement(\'update orders o join order_notes n on 1 = 1 set total = 1\')', '? raw-sql unknown certain'],
    ['DB::connection($name)->select(\'select * from orders\')', '? variable select certain'],
    ['DB::connection($name)->statement($name)', '? variable unknown certain'],
]);

it('says nothing about statements that touch no rows, or calls on anything but a connection', function (string $call) {
    expect(probed($call.';'))->toBe([]);
})->with([
    'DB::statement(\'alter table orders add column n int\')',
    'DB::unprepared(\'set foreign_key_checks = 0\')',
    'DB::select(\'select 1\')',
    'DB::connection($name)->statement(\'drop table orders\')',
    'DB::select()',
    '$unknown->select(\'select * from orders\')',
    '$unknown->delete($name)',
    '$unknown->statement(\'delete from orders\')',
]);

it('draws a joined table as a read, under the connection it is queried on', function () {
    $sql = 'select * from orders o join order_notes n on n.order_id = o.id';

    expect(probed("DB::select('{$sql}'); DB::connection('x')->select('{$sql}');"))->toBe([
        'order_notes select literal join certain', 'orders select literal target certain',
        'x.order_notes select literal join certain', 'x.orders select literal target certain',
    ]);
});

it('gives each table of a hand-written statement its own edge and operation', function () {
    expect(probed("DB::statement('insert into order_notes (order_id) select id from orders');"))->toBe([
        'order_notes insert literal target certain', 'orders select literal subquery certain',
    ])->and(probed("DB::connection('x')->delete('delete n from order_notes n join orders o on o.id = n.order_id');"))->toBe([
        'x.order_notes delete literal target certain', 'x.orders select literal join certain',
    ]);
});
