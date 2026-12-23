<?php

use Mapit\Controllers\ChainWalker;
use Mapit\Controllers\Finding;
use Mapit\Graph\Graph;
use Mapit\Support\ProjectFiles;

/**
 * Analyses `App\Services\Probe::run()` with the given body.
 *
 * @return list<string> `type table method operation role confidence`, sorted
 */
function queriesIn(string $body, string $extra = ''): array
{
    $root = sys_get_temp_dir().'/mapit-queries-'.bin2hex(random_bytes(6));
    mkdir($root.'/app/Services', 0777, true);
    file_put_contents($root.'/composer.json', '{"autoload":{"psr-4":{"App\\\\":"app/"}}}');
    file_put_contents($root.'/app/Services/Probe.php', <<<PHP
    <?php

    namespace App\Services;

    use App\Models\Order;
    use Illuminate\Database\ConnectionInterface;
    use Illuminate\Database\ConnectionResolverInterface;
    use Illuminate\Database\DatabaseManager;
    use Illuminate\Database\Query\Builder;
    use Illuminate\Support\Facades\DB;

    class Probe
    {
        {$extra}

        public function run(ConnectionInterface \$db, DatabaseManager \$manager, ConnectionResolverInterface \$resolver, \$unknown, Builder \$hinted, string \$name): mixed
        {
            {$body}
        }
    }
    PHP);

    try {
        $analyzer = (new ChainWalker(ProjectFiles::for($root), new Graph, 'ControllerExtractor'))->analyzer;
        $rows = array_map(
            static fn (Finding $f): string => implode(' ', [
                $f->type->value, substr($f->target, strlen('table:')), $f->meta['method'],
                $f->meta['operation'], $f->meta['role'], $f->confidence->value,
            ]),
            array_values(array_filter(
                $analyzer->method('App\Services\Probe', 'run'),
                static fn (Finding $f): bool => str_starts_with($f->target, 'table:'),
            )),
        );
    } finally {
        unlink($root.'/app/Services/Probe.php');
        unlink($root.'/composer.json');
        rmdir($root.'/app/Services');
        rmdir($root.'/app');
        rmdir($root);
    }
    $rows = array_values(array_unique($rows));
    sort($rows);

    return $rows;
}

it('reads the queries inside a transaction and afterCommit closure', function () {
    expect(queriesIn("DB::transaction(function () { DB::table('a')->insert([]); DB::afterCommit(fn () => DB::table('b')->delete()); });"))->toBe([
        'writes a insert insert target certain',
        'writes b delete delete target certain',
    ]);
});

it('reads an injected connection of every accepted type, and the global DB alias', function () {
    expect(queriesIn('$db->table(\'a\')->get(); $manager->table(\'b\')->get(); $resolver->connection()->table(\'c\')->get(); \DB::table(\'d\')->get();'))->toBe([
        'reads a get select target certain',
        'reads b get select target certain',
        'reads c get select target certain',
        'reads d get select target certain',
    ]);
});

it('takes no query from a variable or builder of unknown origin', function () {
    expect(queriesIn('$unknown->table(\'a\')->delete(); $unknown->delete(); $hinted->update([]); $hinted->from(\'b\')->get();'))->toBe([]);
});

it('takes no query from a class of the app called DB', function () {
    expect(queriesIn('\App\Support\DB::table(\'a\')->delete();'))->toBe([]);
});

it('prefixes the connection, and draws nothing for one it cannot read', function () {
    expect(queriesIn(<<<'PHP'
        DB::connection('reporting')->table('a')->join('b', 'x', 'y')->get();
        $reporting = $manager->connection('reporting');
        $reporting->table('c')->delete();
        DB::connection()->table('d')->get();
        DB::connection($name)->table('e')->join('f', 'x', 'y')->get();
        $other = DB::connection(config('db.other'));
        $other->table('g')->delete();
        PHP))->toBe([
        'reads d get select target certain',
        'reads reporting.a join select target certain',
        'reads reporting.b join select join certain',
        'writes reporting.c delete delete target certain',
    ]);
});

it('keeps the connection a constructor gives a property', function () {
    $property = <<<'PHP'
        private ConnectionInterface $reporting;
        private ConnectionInterface $unreadable;
        public function __construct(DatabaseManager $manager) {
            $this->reporting = $manager->connection('reporting');
            $this->unreadable = $manager->connection(config('db.other'));
        }
        PHP;

    expect(queriesIn('$this->reporting->table(\'a\')->get(); $this->unreadable->table(\'b\')->get();', $property))->toBe([
        'reads reporting.a get select target certain',
    ]);
});

it('follows a builder kept in a variable until it runs', function () {
    expect(queriesIn('$q = DB::table(\'a\')->where(\'x\', 1); $q->where(\'y\', 2); $q->delete();'))->toBe([
        'writes a delete delete target certain',
    ])->and(queriesIn('$q = DB::table(\'a\'); $q->join(\'b\', \'x\', \'y\'); (clone $q)->count(); $q->latest()->get();'))->toBe([
        'reads a join select target certain',
        'reads b join select join certain',
    ])->and(queriesIn('$q = DB::table(\'a\')->join(\'b\', \'x\', \'y\');'))->toBe([]);
});

it('marks a builder that is returned without being run', function () {
    expect(queriesIn('$q = DB::table(\'a\')->where(\'x\', 1)->join(\'b\', \'x\', \'y\'); return $q;'))->toBe([
        'reads a where unknown target inferred',
        'reads b join select join inferred',
    ])->and(queriesIn('return DB::table(\'a\');'))->toBe([
        'reads a table unknown target inferred',
    ]);
});

it('keeps the certain read when the same builder is also run', function () {
    expect(queriesIn('$q = DB::table(\'a\')->latest(); if ($name) { return $q; } return $q->get();'))->toBe([
        'reads a latest select target certain',
    ]);
});

it('draws nothing for a builder that is only held or printed', function () {
    expect(queriesIn('DB::table(\'a\')->where(\'x\', 1); $sql = DB::table(\'b\')->toSql(); return DB::table(\'c\')->toRawSql();'))->toBe([]);
});

it('stops at the method that runs the query', function () {
    expect(queriesIn('DB::table(\'a\')->pluck(\'x\')->join(\'b\'); DB::table(\'c\')->get()->each(fn ($row) => $row->from(\'d\'));'))->toBe([
        'reads a pluck select target certain',
        'reads c get select target certain',
    ]);
});

it('walks an inner builder on its own, whatever the outer table is', function () {
    expect(queriesIn('DB::table($name)->whereIn(\'id\', DB::table(\'a\')->select(\'x\'))->get();'))->toBe([
        'reads a select select subquery certain',
    ])->and(queriesIn('$sub = DB::table(\'a\')->where(\'x\', 1); DB::table(\'b\')->joinSub($sub, \'s\', \'x\', \'y\')->update([]);'))->toBe([
        'reads a where select subquery certain',
        'writes b update update target certain',
    ])->and(queriesIn('DB::query()->fromSub(fn ($q) => $q->from(\'a\'), \'s\')->get();'))->toBe([
        'reads a from select subquery certain',
    ])->and(queriesIn('DB::table(\'a\')->select([\'last\' => DB::table(\'b\')->select(\'x\')])->get();'))->toBe([
        'reads a select select target certain',
        'reads b select select subquery certain',
    ])->and(queriesIn('DB::table(\'a\')->insertUsing([\'x\'], DB::table(\'b\')->select(\'x\'));'))->toBe([
        'reads b select select subquery certain',
        'writes a insertUsing insert target certain',
    ])->and(queriesIn('DB::table(\'a\')->whereIn(\'id\', function ($q) { $q->select(\'x\')->from(\'b\')->join(\'c\', \'x\', \'y\'); })->delete();'))->toBe([
        'reads b from select subquery certain',
        'reads c join select join certain',
        'writes a delete delete target certain',
    ]);
});

it('takes the join of a when closure as a join of the same query', function () {
    expect(queriesIn('DB::table(\'a\')->when($name, fn ($q) => $q->join(\'b\', \'x\', \'y\'))->get();'))->toBe([
        'reads a when select target certain',
        'reads b join select join certain',
    ]);
});

it('gives no edge to a table name that is not a literal', function () {
    expect(queriesIn('DB::table($name)->get(); DB::table(self::TABLE)->delete(); DB::table(\'a\')->join($name, \'x\', \'y\')->get();', "private const TABLE = 'b';"))->toBe([
        'reads a join select target certain',
    ]);
});

it('reads a from() on a builder without a table, and writes nothing through it', function () {
    expect(queriesIn('DB::query()->from(\'a\')->get(); DB::query()->from(\'b\')->delete();'))->toBe([
        'reads a from select join certain',
    ]);
});

it('still knows a builder is returned when its table is a query', function () {
    expect(queriesIn('return DB::table(DB::table(\'a\')->select(\'x\'), \'t\')->latest();'))->toBe([
        'reads a select select subquery inferred',
    ]);
});

it('takes no connection from a class of the app called DB', function () {
    expect(queriesIn('$c = \App\Support\DB::connection(\'x\'); $c->table(\'a\')->delete();'))->toBe([]);
});
