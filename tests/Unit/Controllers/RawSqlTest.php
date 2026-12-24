<?php

use Mapit\Controllers\RawSql;

/**
 * `operation table:role table:role`, `none` for a statement with no table to report, null when
 * unreadable. A table with its own operation is `table:role:operation`.
 */
function rawSql(string $sql): ?string
{
    $read = RawSql::read($sql);
    if ($read === null) {
        return null;
    }

    return implode(' ', [$read['operation'] ?? 'none', ...array_map(
        static fn (array $table): string => "{$table['table']}:{$table['role']}"
            .($table['operation'] === $read['operation'] ? '' : ":{$table['operation']}"),
        $read['tables'],
    )]);
}

it('reads a select with aliases, comma lists and joins', function (string $sql, string $expected) {
    expect(rawSql($sql))->toBe($expected);
})->with([
    ['select * from orders', 'select orders:target'],
    ['SeLeCt * FrOm orders', 'select orders:target'],
    ['select * from orders o', 'select orders:target'],
    ['select * from orders as o where o.id = ?', 'select orders:target'],
    ['select * from `orders`', 'select orders:target'],
    ['select * from "orders" as "o"', 'select orders:target'],
    ['select * from [orders]', 'select orders:target'],
    ['select * from `order`', 'select order:target'],
    ['select * from orders, order_notes n', 'select orders:target order_notes:join'],
    ['select * from order_notes n join orders o on o.id = n.order_id', 'select order_notes:target orders:join'],
    ['select * from a left join b on b.a = a.id right join c using (a) inner join d on 1 = 1 cross join e', 'select a:target b:join c:join d:join e:join'],
    ['select * from a join b on b.x = left(a.x, 3) and b.y = right(a.y, 2)', 'select a:target b:join'],
    ['select * from a join b on b.x = a.x, c', 'select a:target b:join c:join'],
    ['select * from orders a join orders b on a.id = b.parent_id', 'select orders:target'],
    ['select o.id, count(n.id) from order_notes n join orders o on o.id = n.order_id group by o.id', 'select order_notes:target orders:join'],
    ['select * from orders where id = :id order by id desc limit 10 offset 5', 'select orders:target'],
    ['select * from orders where d between :from and :to', 'select orders:target'],
    ['select * from orders for update', 'select orders:target'],
    ['select * from orders lock in share mode', 'select orders:target'],
    ['select extract(year from created_at) from orders', 'select orders:target'],
    ["select trim(both ' ' from name), substring(name from 1 for 2) from orders", 'select orders:target'],
    ['select a is distinct from b, c is not distinct from d from orders', 'select orders:target'],
    ['select created_at::date, @rank := 1 from orders', 'select orders:target'],
    ['select * from orders;', 'select orders:target'],
    ["\r\n  select *\r\n  from orders\r\n  where id = 1\r\n", 'select orders:target'],
]);

it('reads outer joins, and never takes their words for an alias', function (string $sql, string $expected) {
    expect(rawSql($sql))->toBe($expected);
})->with([
    ...array_merge(...array_map(static fn (string $join): array => [
        ["select * from orders {$join} notes on 1 = 1", 'select orders:target notes:join'],
        ["select * from orders o {$join} notes as n on n.o = o.id", 'select orders:target notes:join'],
        ["select * from a join b on 1 = 1 {$join} c using (id)", 'select a:target b:join c:join'],
    ], ['left join', 'left outer join', 'right join', 'RIGHT OUTER JOIN', 'full join', 'full outer join'])),
    ['insert into archive select * from orders o left outer join notes n on n.o = o.id', 'insert archive:target orders:subquery:select notes:join:select'],
    ['update orders left outer join notes on notes.o = orders.id set orders.n = 1', 'update orders:target notes:join:select'],
    ['update orders o full outer join notes n on n.o = o.id set n.seen = 1', 'update notes:target orders:join:select'],
    ['update orders set n = 1 from notes right outer join lines using (id)', 'update orders:target notes:join:select lines:join:select'],
    ['delete o from orders o left outer join notes n on n.o = o.id where n.id is null', 'delete orders:target notes:join:select'],
    ['delete orders from orders right outer join notes on 1 = 1', 'delete orders:target notes:join:select'],
    ['delete from orders using notes full join lines using (id)', 'delete orders:target notes:join:select lines:join:select'],
]);

it('reads inserts, replaces, updates and deletes', function (string $sql, string $expected) {
    expect(rawSql($sql))->toBe($expected);
})->with([
    ['insert into orders (id) values (?)', 'insert orders:target'],
    ['INSERT IGNORE INTO `orders` VALUES (1)', 'insert orders:target'],
    ['insert into orders set id = 1', 'insert orders:target'],
    ['insert into orders value (1)', 'insert orders:target'],
    ['insert into orders default values', 'insert orders:target'],
    ['replace into orders (id) values (1)', 'upsert orders:target'],
    ['insert into orders (id) values (1) on duplicate key update n = n + 1', 'upsert orders:target'],
    ['insert into orders (id) values (1) on conflict (id) do update set n = excluded.n', 'upsert orders:target'],
    ['insert into orders (id) values (1) on conflict do nothing', 'insert orders:target'],
    ['update orders set total = 0', 'update orders:target'],
    ['update `orders` set total = total + 1 where id in (1, 2) order by id limit 1', 'update orders:target'],
    ['delete from orders', 'delete orders:target'],
    ['delete from orders where created_at < ?', 'delete orders:target'],
    ['delete from orders order by id limit 100;', 'delete orders:target'],
    ['delete from orders returning id', 'delete orders:target'],
]);

it('splits a statement into the tables it writes and the tables it reads', function (string $sql, string $expected) {
    expect(rawSql($sql))->toBe($expected);
})->with([
    // Insert and replace fed by a select.
    ['insert into archive select * from orders', 'insert archive:target orders:subquery:select'],
    ['insert ignore into archive (id, `n`) select o.id, 1 from orders as o join notes n on n.o = o.id where 1 = 1', 'insert archive:target orders:subquery:select notes:join:select'],
    ['insert into "archive" ("id") select id from "orders" o, "notes"', 'insert archive:target orders:subquery:select notes:join:select'],
    ['replace into archive (id) select id from orders', 'upsert archive:target orders:subquery:select'],
    ['insert into archive select * from orders on duplicate key update n = 1, m = 2', 'upsert archive:target orders:subquery:select'],
    ['insert into archive select * from orders o join notes n on n.o = o.id on duplicate key update n = 1, m = 2', 'upsert archive:target orders:subquery:select notes:join:select'],
    ['insert into archive select * from orders on conflict do nothing', 'insert archive:target orders:subquery:select'],
    ['insert into orders (id) select parent_id from orders', 'insert orders:target orders:subquery:select'],
    ['insert into archive select * from orders join conflict on conflict.id = orders.id, notes', 'insert archive:target orders:subquery:select conflict:join:select notes:join:select'],
    ['insert into archive select 1', 'insert archive:target'],
    ['insert into archive select 1 from dual', 'insert archive:target'],
    // Update.
    ['update orders o set o.n = 1', 'update orders:target'],
    ['update orders as o set n = 1, o.m = 2', 'update orders:target'],
    ['update orders join notes n on n.o = orders.id set orders.n = 1', 'update orders:target notes:join:select'],
    ['update orders o join notes n on n.o = o.id set n.seen = 1 where o.id = ?', 'update notes:target orders:join:select'],
    ['update `orders` as `o` inner join `notes` as `n` on `n`.`o` = `o`.`id` set `o`.`n` = 1, `n`.`m` = 2', 'update orders:target notes:target'],
    ['update orders, notes set orders.n = notes.n where notes.o = orders.id', 'update orders:target notes:join:select'],
    ['update orders a join orders b on a.id = b.parent_id set a.n = b.n', 'update orders:target orders:join:select'],
    ['update orders a join orders b on a.id = b.parent_id set a.n = 1, b.n = 2', 'update orders:target'],
    ['update notes as orders join orders as o on o.id = orders.o set orders.n = 1', 'update notes:target orders:join:select'],
    // PostgreSQL.
    ['update orders set n = x.n from notes x where x.o = orders.id', 'update orders:target notes:join:select'],
    ['update orders as o set n = 1, m = extract(year from x.d) from notes as x, lines l', 'update orders:target notes:join:select lines:join:select'],
    ['update orders set n = 1 from notes n join lines l on l.n = n.id where n.o = orders.id', 'update orders:target notes:join:select lines:join:select'],
    ['update orders set n = a is distinct from b from notes', 'update orders:target notes:join:select'],
    // Delete.
    ['delete from orders o where o.id = 1', 'delete orders:target'],
    ['delete from orders as o', 'delete orders:target'],
    ['delete orders from orders', 'delete orders:target'],
    ['delete o from orders o join notes n on n.o = o.id', 'delete orders:target notes:join:select'],
    ['delete x from orders as x join notes on notes.o = x.id where 1 = 1', 'delete orders:target notes:join:select'],
    ['delete orders from orders inner join notes on notes.o = orders.id', 'delete orders:target notes:join:select'],
    ['delete o, n from orders o join notes n on n.o = o.id', 'delete orders:target notes:target'],
    ['delete `n` from `orders` `o`, `notes` `n` where `n`.`o` = `o`.`id`', 'delete notes:target orders:join:select'],
    ['delete a from orders a join orders b on a.id = b.parent_id', 'delete orders:target orders:join:select'],
    ['delete orders from notes as orders join orders as o on o.id = orders.o', 'delete notes:target orders:join:select'],
    ['delete from orders using notes where notes.o = orders.id', 'delete orders:target notes:join:select'],
    ['delete from orders as o using notes n join lines using (id)', 'delete orders:target notes:join:select lines:join:select'],
]);

it('does not take a column named like a clause keyword for the end of a condition', function (string $word) {
    expect(rawSql("select * from a join b on b.{$word} = a.id, c"))->toBe('select a:target b:join c:join')
        ->and(rawSql("select * from a join b on a.id = b.{$word}, c"))->toBe('select a:target b:join c:join')
        ->and(rawSql("select * from a join b on b.{$word} = a.id join c on 1 = 1"))->toBe('select a:target b:join c:join')
        ->and(rawSql("delete from a using b join c on c.{$word} = b.id, d"))->toBe('delete a:target b:join:select c:join:select d:join:select')
        ->and(rawSql("update a join b on b.{$word} = a.id set a.n = 1, b.m = 2"))->toBe('update a:target b:target')
        ->and(rawSql("update a join b on 1 = 1 set a.n = b.{$word}, b.m = 2"))->toBe('update a:target b:target');
})->with(['group', 'offset', 'limit', 'order', 'having', 'where', 'for', 'lock', 'window', 'fetch', 'returning', 'set']);

it('reads a keyword where a value is expected as a column, not as a clause', function (string $sql, string $expected) {
    expect(rawSql($sql))->toBe($expected);
})->with([
    ['select * from a join b on offset = a.id, c', 'select a:target b:join c:join'],
    ['select * from a join b on a.id = offset, c', 'select a:target b:join c:join'],
    ['select * from a join b on b.x = 1 and offset > 0, c', 'select a:target b:join c:join'],
    ['select * from a join b on (b.x = 1) and not offset, c', 'select a:target b:join c:join'],
    ['update a join b on 1 = 1 set a.n = offset, b.m = 2', 'update a:target b:target'],
]);

it('still ends a condition at a clause that follows a complete value', function (string $sql) {
    expect(rawSql($sql))->toBe('select a:target b:join');
})->with([
    'select * from a join b on b.id = a.id order by a.id, b.id',
    'select * from a join b on b.id = ? group by a.id, b.id',
    'select * from a join b on b.id = :id limit 5, 10',
    'select * from a join b on b.id = 1 limit 5, 10',
    "select * from a join b on b.n = 'x' order by 1, 2",
    'select * from a join b on (b.id = a.id) limit 5, 10',
    'select * from a join b on b.x is not null order by a.x, b.x',
    'select * from a join b on b.id = a.order order by a.id, b.id',
    'select * from a join b on b.and limit 5, 10',
    'select * from a join b using (id) order by a.id, b.id',
]);

it('gives no partial answer for a statement it cannot read in full', function (string $sql) {
    expect(RawSql::read($sql))->toBeNull();
})->with([
    'bare column, two tables' => 'update orders o join notes n on n.o = o.id set total = 1',
    'one bare column of two' => 'update orders o join notes n on n.o = o.id set o.n = 1, total = 1',
    'unknown qualifier' => 'update orders set x.n = 1',
    'table name where an alias is needed' => 'update orders o join notes n on 1 = 1 set orders.n = 1',
    'three-part column' => 'update orders set shop.orders.n = 1',
    'column tuple' => 'update orders set (a, b) = row(1, 2)',
    'no assignment' => 'update orders set',
    'two tables under one name' => 'update notes orders join orders on 1 = 1 set orders.n = 1',
    'unknown name before from' => 'delete z from orders o join notes n on 1 = 1',
    'table name hidden by its alias' => 'delete orders from orders o',
    'one unknown of two' => 'delete o, z from orders o join notes n on 1 = 1',
    'a schema in one table' => 'delete o from orders o join shop.notes n on 1 = 1',
    'a function as one table' => 'update orders o join f() n on 1 = 1 set o.n = 1',
    'name star' => 'delete o.* from orders o',
    'delete from join' => 'delete from orders join notes on 1 = 1',
    'mysql delete using' => 'delete from orders using orders join notes on 1 = 1',
    'mysql delete using an alias' => 'delete from o using orders o',
    'sql server update from' => 'update o set n = 1 from orders o',
    'sql server update from itself' => 'update orders set n = 1 from orders join notes on 1 = 1',
    'qualified column with from' => 'update orders set orders.n = 1 from notes',
    'join before from' => 'update orders o join notes n on 1 = 1 set n = 1 from lines',
    'join inside an assignment' => 'update orders set n = 1 join notes on 1 = 1',
    'join after the where of an update' => 'update orders set n = 1 where 1 = 1 join notes on 1 = 1',
    'join after the where of an update from' => 'update orders set n = 1 from notes where 1 = 1 join lines on 1 = 1',
    'two froms' => 'update orders set n = 1 from notes from lines',
    'modifier before the table' => 'update low_priority orders set n = 1',
    'delete modifier' => 'delete quick from orders',
    'insert select union' => 'insert into archive select id from orders union select id from notes',
    'insert select subquery' => 'insert into archive select * from (select * from orders) o',
    'insert select with' => 'insert into archive with c as (select 1) select * from c',
    'insert bracketed select' => 'insert into archive (select * from orders)',
    'insert select into' => 'insert into archive select * into other from orders',
    'insert select schema' => 'insert into archive select * from shop.orders',
    'insert select then a second statement' => 'insert into archive select * from orders; delete from orders',
    'insert select hidden from' => 'insert into archive select a # from orders',
]);

it('is not confused by keywords and markers inside strings, quoted names and comments', function (string $sql, string $expected) {
    expect(rawSql($sql))->toBe($expected);
})->with([
    ["select 'from secrets; union (select', \"-- from x\" from orders", 'select orders:target'],
    ["select * from orders where note = '-- not a comment' and tag = '#1' and x = '/*'", 'select orders:target'],
    ["select * from orders where a = 'it''s' and b = 'a\\\\' and c = 'd\\ne'", 'select orders:target'],
    ['select `from`, "union" from orders', 'select orders:target'],
    ["-- from secrets\nselect * from orders", 'select orders:target'],
    ["# from secrets\nselect * from orders", 'select orders:target'],
    ['/* select * from secrets; */ select * from /* x */ orders', 'select orders:target'],
    ["select * from orders -- join secrets\n where 1 = 1", 'select orders:target'],
    ["delete from orders # ; drop table x\n", 'delete orders:target'],
    ["update orders set a = 'x from y' where b = 1", 'update orders:target'],
    ['select * from orders; -- done', 'select orders:target'],
]);

it('reports no table and no problem for statements that touch no rows', function (string $sql) {
    expect(RawSql::read($sql))->toBe(['operation' => null, 'tables' => []]);
})->with([
    'alter table order_notes add column pinned boolean',
    'create table order_exports (id int, order_id int references orders(id) on delete cascade)',
    'create index i on orders (id)',
    'drop table if exists orders',
    'set foreign_key_checks = 0',
    'SET NAMES utf8mb4;',
    'show tables',
    'begin',
    'commit',
    'rollback',
    'vacuum',
    'analyze table orders',
    'pragma foreign_keys = on',
    'select 1',
    'select sleep(1)',
    'select 1 from dual',
]);

it('reads nothing from SQL outside the grammar', function (string $sql) {
    expect(RawSql::read($sql))->toBeNull();
})->with([
    'empty' => '',
    'only a comment' => '-- nothing',
    'cte' => 'with recent as (select * from order_notes) select * from recent',
    'union' => 'select id from orders union select id from order_notes',
    'intersect' => 'select id from orders intersect select id from order_notes',
    'except' => 'select id from orders except select id from order_notes',
    'subquery in from' => 'select * from (select * from orders) o',
    'subquery in where' => 'select * from orders where id in (select order_id from order_notes)',
    'subquery in select' => 'select (select count(*) from order_notes) from orders',
    'subquery in join' => 'select * from orders join (select 1) x on 1 = 1',
    'subquery in on' => 'select * from orders join b on b.id = (select max(id) from c)',
    'subquery in values' => 'insert into orders (id) values ((select max(id) from order_notes))',
    'subquery in set' => 'update orders set n = (select count(*) from order_notes)',
    'subquery in delete' => 'delete from orders where id in (select order_id from order_notes)',
    'table subquery' => 'select * from orders where id in (table order_notes)',
    'parenthesised query' => '(select * from orders)',
    'parenthesised tables' => 'select * from (orders join order_notes)',
    'select without from but a subquery' => 'select exists(select 1)',
    'insert table' => 'insert into orders table order_notes',
    'select into' => 'select * into order_copy from orders',
    'select into outfile' => "select * from orders into outfile '/tmp/x'",
    'output into' => 'insert into orders (id) output inserted.id into order_log values (1)',
    'two statements' => 'delete from orders; delete from order_notes',
    'two statements, second harmless' => 'set x = 1; delete from orders',
    'ddl then select' => 'create table t as select * from orders',
    'set from a subquery' => 'set @n = (select count(*) from orders)',
    'set statement for a delete' => 'set statement max_statement_time = 1 for delete from orders',
    'analyze a delete' => 'analyze delete from orders',
    'trigger' => 'create trigger t after insert on orders begin delete from order_notes; end',
    'delete from two' => 'delete from orders, order_notes',
    'delete join' => 'delete from orders join order_notes on 1 = 1',
    'delete without from' => 'delete orders where id = 1',
    'update ignore' => 'update ignore orders set n = 1',
    'insert low priority' => 'insert low_priority into orders values (1)',
    'insert or ignore' => 'insert or ignore into orders values (1)',
    'schema.table' => 'select * from reporting.orders',
    'quoted schema.table' => 'select * from `reporting`.`orders`',
    'dotted name in brackets' => 'select * from [dbo].[orders]',
    'schema in join' => 'select * from orders join x.y on 1 = 1',
    'schema insert' => 'insert into x.orders values (1)',
    'schema delete' => 'delete from x.orders',
    'schema update' => 'update x.orders set a = 1',
    'table function' => 'select * from generate_series(1, 3)',
    'only' => 'select * from only orders',
    'lateral' => 'select * from lateral orders',
    'unquoted keyword as table' => 'select * from order',
    'table is a binding' => 'select * from ?',
    'table is a number' => 'select * from 1',
    'no table' => 'select * from',
    'trailing comma' => 'select * from orders,',
    'hyphenated name' => 'select * from my-orders',
    'non-ascii name' => 'select * from ordersé',
    'name in quotes with a space' => 'select * from `order notes`',
    'string as table' => "select * from 'orders'",
    'temp table hash' => 'select * from orders join #tmp on 1 = 1',
    'temp table alone' => 'select * from #tmp',
    'hash operator' => 'select a #> b from orders',
    'dashes without a space' => 'select * from orders where a = 1--1',
    'natural join' => 'select * from orders natural join order_notes',
    'natural left join' => 'select * from orders natural left join order_notes',
    'natural join after a condition' => 'select * from orders join a on 1 = 1 natural full outer join b',
    'lateral join' => 'select * from orders left join lateral order_notes on true',
    'outer join with no side' => 'select * from orders outer join order_notes on 1 = 1',
    'inner outer join' => 'select * from orders inner outer join order_notes on 1 = 1',
    'cross outer join' => 'select * from orders cross outer join order_notes',
    'outer apply' => 'select * from orders o outer apply f(o.id)',
    'bare full' => 'select * from orders full order_notes on 1 = 1',
    'bare outer in a condition' => 'select * from orders join a on 1 = 1 outer join b on 1 = 1',
    'straight join' => 'select * from orders straight_join order_notes on 1 = 1',
    'cross apply' => 'select * from orders cross apply f(orders.id)',
    'index hint' => 'select * from orders force index (x)',
    'bare left' => 'select * from orders left order_notes on 1 = 1',
    'second from' => 'select * from orders where 1 = 1 from order_notes',
    'unbalanced open' => 'select count( from orders',
    'unbalanced close' => 'select 1) from orders',
    'unterminated string' => "select * from orders where a = 'x",
    'unterminated comment' => 'select * from orders /* x',
    'nested comment' => 'select * /* a /* b */ from secrets */ from orders',
    'executable comment' => 'select * from orders /*! join secrets on 1 = 1 */',
    'optimizer hint' => 'select /*+ no_index(orders) */ * from orders',
    'ambiguous backslash quote' => "select * from orders where a = 'x\\' from secrets -- '",
    'dollar quoting' => 'select $$ from secrets $$ from orders',
    'odd bracket' => "select [a'b] from orders",
    'truncate' => 'truncate table orders',
    'explain' => 'explain select * from orders',
    'call' => 'call prune_orders()',
    'merge' => 'merge into orders using x on 1 = 1',
    'load data' => "load data infile 'x' into table orders",
    'handler' => 'handler orders open',
]);

it('reads a long statement quickly', function () {
    $sql = 'select '.str_repeat('a, ', 50000).'b from orders where c in ('.str_repeat("'x''y', ", 50000).'1)'
        .str_repeat(' /* c */', 20000).str_repeat("\n-- c", 20000);
    $start = microtime(true);

    expect(rawSql($sql))->toBe('select orders:target')
        ->and(rawSql(str_repeat('(', 200000)))->toBeNull()
        ->and(rawSql("select '".str_repeat('\\', 500000)))->toBeNull()
        ->and(rawSql("select '".str_repeat("''", 200000)))->toBeNull()
        ->and(rawSql('update a x '.str_repeat('join b on 1 = 1 ', 2000).'set x.n = 1'))->toBeNull()
        ->and(rawSql('delete '.str_repeat('a, ', 50000).'a from a'))->toBe('delete a:target')
        ->and(rawSql('update a set '.str_repeat('n = 1, ', 20000).'m = 2'))->toBe('update a:target')
        ->and(microtime(true) - $start)->toBeLessThan(5.0);
});
