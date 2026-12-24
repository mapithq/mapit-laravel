<?php

namespace Mapit\Controllers;

use Mapit\Graph\EdgeType;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;

/**
 * What the method names of the query builder do, and how a table is named (ADR 0038).
 * Names are compared lower-cased. Every method not listed only builds the query.
 */
final class DbQueries
{
    public const FACADE = 'Illuminate\Support\Facades\DB';

    public const BUILDER = 'Illuminate\Database\Query\Builder';

    /** Injected, any of these counts as the facade. */
    public const CONNECTIONS = [
        'Illuminate\Database\ConnectionInterface',
        'Illuminate\Database\Connection',
        'Illuminate\Database\DatabaseManager',
        'Illuminate\Database\ConnectionResolverInterface',
    ];

    /** The connection methods that take SQL, with the operation their name says; `unknown` says none. */
    private const RAW = [
        'select' => 'select', 'selectone' => 'select', 'scalar' => 'select', 'cursor' => 'select',
        'insert' => 'insert', 'update' => 'update', 'delete' => 'delete',
        'statement' => 'unknown', 'unprepared' => 'unknown', 'affectingstatement' => 'unknown',
    ];

    private const UPDATES = ['update', 'updatefrom'];

    private const UPSERTS = ['upsert', 'updateorinsert'];

    private const READS = [
        'get', 'first', 'firstorfail', 'find', 'findor', 'sole', 'solevalue', 'value', 'rawvalue', 'pluck', 'implode',
        'exists', 'doesntexist', 'existsor', 'doesntexistor', 'count', 'min', 'max', 'sum', 'avg', 'average',
        'aggregate', 'numericaggregate', 'paginate', 'simplepaginate', 'cursorpaginate', 'getcountforpagination',
        'cursor', 'chunk', 'chunkmap', 'each', 'chunkbyid', 'chunkbyiddesc', 'orderedchunkbyid', 'eachbyid',
        'lazy', 'lazybyid', 'lazybyiddesc', 'explain',
    ];

    /** The result is not the builder, and nothing is run. */
    private const STOPS = [
        'tosql', 'torawsql', 'dd', 'ddrawsql', 'getbindings', 'getrawbindings', 'getconnection', 'getprocessor',
        'getgrammar', 'getcolumns', 'getlimit', 'getoffset', 'raw', 'newquery',
    ];

    /** @return array{0: EdgeType, 1: string}|null the edge and operation of a method that runs the query */
    public static function operation(string $method): ?array
    {
        $method = strtolower($method);
        $write = match (true) {
            str_starts_with($method, 'insert') => 'insert',
            in_array($method, self::UPDATES, true),
            str_starts_with($method, 'increment'),
            str_starts_with($method, 'decrement') => 'update',
            in_array($method, self::UPSERTS, true) => 'upsert',
            $method === 'delete', $method === 'truncate' => $method,
            default => null,
        };
        if ($write !== null) {
            return [EdgeType::Writes, $write];
        }

        return in_array($method, self::READS, true) ? [EdgeType::Reads, 'select'] : null;
    }

    /** The operation of a method that runs hand-written SQL, used when the SQL cannot be read. */
    public static function rawOperation(string $method): ?string
    {
        return self::RAW[strtolower($method)] ?? null;
    }

    public static function stops(string $method): bool
    {
        return in_array(strtolower($method), self::STOPS, true);
    }

    /** `join`, `leftJoinWhere`, `straightJoin`, ...: the first argument is the table. `joinSub` takes a query. */
    public static function isJoin(string $method): bool
    {
        return preg_match('/^(left|right|cross|straight)?join(where)?$/i', $method) === 1;
    }

    /**
     * A literal `'orders'` or `'orders as o'`. Anything else is not guessed; neither is a
     * `schema.table`, whose id would read as a table of another connection.
     */
    public static function tableName(?Expr $expr): ?string
    {
        if (! $expr instanceof Scalar\String_) {
            return null;
        }

        return preg_match('/^\s*([A-Za-z_]\w*)(?:\s+as\s+\w+)?\s*$/i', $expr->value, $found) === 1 ? $found[1] : null;
    }
}
