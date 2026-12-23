<?php

use Mapit\Controllers\DbQueries;
use Mapit\Graph\EdgeType;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;

it('maps the methods that run a query to an edge type and an operation', function (string $method, EdgeType $edge, string $operation) {
    expect(DbQueries::operation($method))->toBe([$edge, $operation]);
})->with([
    ['insert', EdgeType::Writes, 'insert'],
    ['insertGetId', EdgeType::Writes, 'insert'],
    ['insertOrIgnore', EdgeType::Writes, 'insert'],
    ['insertUsing', EdgeType::Writes, 'insert'],
    ['insertOrIgnoreReturning', EdgeType::Writes, 'insert'],
    ['update', EdgeType::Writes, 'update'],
    ['updateFrom', EdgeType::Writes, 'update'],
    ['increment', EdgeType::Writes, 'update'],
    ['incrementEach', EdgeType::Writes, 'update'],
    ['decrement', EdgeType::Writes, 'update'],
    ['upsert', EdgeType::Writes, 'upsert'],
    ['updateOrInsert', EdgeType::Writes, 'upsert'],
    ['delete', EdgeType::Writes, 'delete'],
    ['truncate', EdgeType::Writes, 'truncate'],
    ['get', EdgeType::Reads, 'select'],
    ['first', EdgeType::Reads, 'select'],
    ['FindOr', EdgeType::Reads, 'select'],
    ['value', EdgeType::Reads, 'select'],
    ['pluck', EdgeType::Reads, 'select'],
    ['exists', EdgeType::Reads, 'select'],
    ['count', EdgeType::Reads, 'select'],
    ['paginate', EdgeType::Reads, 'select'],
    ['chunkById', EdgeType::Reads, 'select'],
    ['lazy', EdgeType::Reads, 'select'],
]);

it('says nothing for a method that only builds the query', function (string $method) {
    expect(DbQueries::operation($method))->toBeNull()
        ->and(DbQueries::stops($method))->toBeFalse();
})->with(['where', 'select', 'orderBy', 'latest', 'join', 'from', 'when', 'clone', 'dump', 'lockForUpdate']);

it('stops at a method that leaves the builder without running it', function (string $method) {
    expect(DbQueries::stops($method))->toBeTrue()
        ->and(DbQueries::operation($method))->toBeNull();
})->with(['toSql', 'toRawSql', 'getBindings', 'dd', 'raw', 'newQuery', 'getConnection']);

it('knows the join methods that name a table', function () {
    foreach (['join', 'joinWhere', 'leftJoin', 'leftJoinWhere', 'rightJoin', 'rightJoinWhere', 'crossJoin', 'straightJoin', 'straightJoinWhere'] as $method) {
        expect(DbQueries::isJoin($method))->toBeTrue($method);
    }
    foreach (['joinSub', 'leftJoinSub', 'joinLateral', 'where', 'disjoin'] as $method) {
        expect(DbQueries::isJoin($method))->toBeFalse($method);
    }
});

it('reads a table name from a literal, without its alias', function (string $written, ?string $table) {
    expect(DbQueries::tableName(new String_($written)))->toBe($table);
})->with([
    ['order_notes', 'order_notes'],
    ['order_notes as n', 'order_notes'],
    ['order_notes AS n', 'order_notes'],
    'a schema prefix looks like a connection prefix' => ['shop.orders', null],
    'no alias keyword' => ['orders o', null],
    'a fragment' => [', ', null],
    'empty' => ['', null],
]);

it('does not guess a table name that is not a literal', function () {
    expect(DbQueries::tableName(new Variable('table')))->toBeNull()
        ->and(DbQueries::tableName(null))->toBeNull();
});
