<?php

use Mapit\Controllers\RawSql;

/** `operation table:role table:role`, `none` for a statement with no table to report, null when unreadable. */
function rawSql(string $sql): ?string
{
    $read = RawSql::read($sql);
    if ($read === null) {
        return null;
    }

    return implode(' ', [$read['operation'] ?? 'none', ...array_map(
        static fn (array $table): string => "{$table['table']}:{$table['role']}",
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
    'insert select' => 'insert into orders select * from order_notes',
    'insert columns select' => 'insert into orders (id) select id from order_notes',
    'insert table' => 'insert into orders table order_notes',
    'replace select' => 'replace into orders select * from order_notes',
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
    'multi-table delete' => 'delete o from orders o join order_notes n on n.order_id = o.id',
    'delete from two' => 'delete from orders, order_notes',
    'delete using' => 'delete from orders using order_notes where 1 = 1',
    'delete with alias' => 'delete from orders o where o.id = 1',
    'delete join' => 'delete from orders join order_notes on 1 = 1',
    'delete without from' => 'delete orders where id = 1',
    'update join' => 'update orders join order_notes n on n.order_id = orders.id set orders.n = 1',
    'update with alias' => 'update orders o set o.n = 1',
    'update list' => 'update orders, order_notes set orders.n = 1',
    'update from' => 'update orders set n = x.n from order_notes x',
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
    'left outer join' => 'select * from orders left outer join order_notes on 1 = 1',
    'full join' => 'select * from orders full join order_notes on 1 = 1',
    'full join after a condition' => 'select * from orders join a on 1 = 1 full join b on 1 = 1',
    'natural join' => 'select * from orders natural join order_notes',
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
        ->and(microtime(true) - $start)->toBeLessThan(5.0);
});
