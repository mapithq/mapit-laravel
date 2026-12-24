<?php

namespace Mapit\Controllers;

/**
 * The tables of a hand-written SQL statement, read with a deliberately strict grammar (ADR 0038).
 * Anything the grammar does not cover is unreadable: a missed table is better than a wrong one.
 * The SQL is cut into tokens first, so words inside strings, quoted names and comments are never
 * keywords. Pure: no file is read and nothing is run.
 */
final class RawSql
{
    /** Statements that touch no rows: nothing to draw and nothing to report. */
    private const NO_ROWS = [
        'alter', 'create', 'drop', 'rename', 'comment', 'set', 'show', 'describe', 'use', 'pragma', 'grant', 'revoke',
        'begin', 'start', 'commit', 'rollback', 'savepoint', 'release', 'lock', 'unlock', 'analyze', 'optimize',
        'vacuum', 'reindex',
    ];

    /** Unquoted, none of these is a table or an alias. */
    private const RESERVED = [
        'all', 'and', 'apply', 'as', 'by', 'cross', 'distinct', 'except', 'fetch', 'final', 'for', 'force', 'from',
        'full', 'group', 'having', 'ignore', 'inner', 'intersect', 'into', 'join', 'json_table', 'lateral', 'left',
        'limit', 'lock', 'natural', 'not', 'offset', 'on', 'only', 'or', 'order', 'outer', 'partition', 'pivot',
        'prewhere', 'returning', 'right', 'rows', 'sample', 'select', 'set', 'straight_join', 'table', 'tablesample',
        'union', 'unnest', 'unpivot', 'use', 'using', 'value', 'values', 'where', 'window', 'with',
        // Words between a verb and its table: `update low_priority orders`.
        'delayed', 'high_priority', 'low_priority', 'quick', 'top',
    ];

    /** What may follow the tables of a `SELECT`. */
    private const AFTER_TABLES = ['where', 'group', 'having', 'order', 'limit', 'offset', 'for', 'lock', 'window', 'fetch'];

    /** What may follow the tables of a `DELETE`, or the assignments of an `UPDATE`. */
    private const AFTER_WRITE = ['where', 'order', 'limit', 'returning'];

    /** Words after which a value is expected, so a clause keyword there is a column. */
    private const BEFORE_VALUE = [
        'on', 'and', 'or', 'xor', 'not', 'is', 'in', 'like', 'ilike', 'between', 'regexp', 'rlike', 'div', 'mod',
        'case', 'when', 'then', 'else',
    ];

    /** The words that may stand before `join`; the outer ones may take `outer` after them. */
    private const INNER_JOINS = ['inner', 'cross'];

    private const OUTER_JOINS = ['left', 'right', 'full'];

    /** @param  list<array{0: string, 1: string}>  $tokens  `[type, text]`: word, name (quoted), value or punct */
    private function __construct(private readonly array $tokens) {}

    /**
     * `operation` is what the statement does, null when it has no table to report; each table has
     * its own, `select` for one that is only read. Null overall: unreadable, never a part of it.
     *
     * @return array{operation: string|null, tables: list<array{table: string, operation: string, role: string}>}|null
     */
    public static function read(string $sql): ?array
    {
        $tokens = self::tokens($sql, $hashed);
        if ($tokens === null) {
            return null;
        }
        while ($tokens !== [] && $tokens[array_key_last($tokens)] === ['punct', ';']) {
            array_pop($tokens);
        }
        // One statement only, and brackets that close.
        $depth = 0;
        foreach ($tokens as [$type, $text]) {
            if ($type !== 'punct') {
                continue;
            }
            $depth += match ($text) {
                '(' => 1, ')' => -1, default => 0,
            };
            if ($text === ';' || $depth < 0) {
                return null;
            }
        }

        return $depth === 0 ? (new self($tokens))->statement($hashed) : null;
    }

    /** @return array{operation: string|null, tables: list<array{table: string, operation: string, role: string}>}|null */
    private function statement(bool $hashed): ?array
    {
        $first = $this->word(0);
        if (in_array($first, self::NO_ROWS, true)) {
            // `create table x as select ...`, `set statement ... for delete ...` and MariaDB's
            // `analyze delete ...` do touch rows.
            $touches = $this->has('select') || (in_array($first, ['set', 'analyze'], true)
                && ($this->has('insert') || $this->has('update') || $this->has('delete') || $this->has('replace')));

            return $touches ? null : ['operation' => null, 'tables' => []];
        }

        return match ($first) {
            'select' => $this->select($hashed),
            'insert' => $this->insert($this->word(1) === 'ignore' ? 2 : 1, 'insert', $hashed),
            'replace' => $this->insert(1, 'upsert', $hashed),
            'update' => $this->update(),
            'delete' => $this->delete(),
            default => null,
        };
    }

    /** @return array{operation: string|null, tables: list<array{table: string, operation: string, role: string}>}|null */
    private function select(bool $hashed): ?array
    {
        $read = $this->selected(0, $hashed, false);

        return $read === null ? null : $this->tables('select', [], $read, 'target');
    }

    /**
     * The tables the `SELECT` at `$start` reads. `$fed`: it feeds an insert, whose
     * `on duplicate key` or `on conflict` may follow.
     *
     * @return list<string>|null
     */
    private function selected(int $start, bool $hashed, bool $fed): ?array
    {
        // A second `select` is a subquery or a union; `table x` is a subquery too.
        if ($this->has('select', $start + 1) || $this->has('union') || $this->has('intersect') || $this->has('except')
            || $this->has('into', $fed ? $start : 0) || $this->has('with') || $this->has('table')) {
            return null;
        }
        $from = $this->topLevel('from', $start + 1);
        if ($from === []) {
            // `select 1`. A `#` may have hidden the `from` of a temporary table or an operator.
            return $hashed ? null : [];
        }
        $list = count($from) > 1 ? null : $this->tableList($from[0] + 1, self::AFTER_TABLES, $fed);
        if ($list === null) {
            return null;
        }
        [$refs, $at] = $list;
        $ends = ! isset($this->tokens[$at]) || in_array($this->word($at), self::AFTER_TABLES, true)
            || ($fed && $this->upserts($at));

        return $ends && $this->topLevel('join', $at) === [] ? array_column($refs, 'table') : null;
    }

    /**
     * Tables with their aliases, separated by commas and joins.
     *
     * @param  list<string>  $ends  the words that may close the list
     * @return array{0: list<array{table: string, as: string}>, 1: int}|null the tables and what follows them
     */
    private function tableList(int $at, array $ends, bool $fed = false): ?array
    {
        $refs = [];
        while (true) {
            if (($at = $this->table($at, $refs)) === null) {
                return null;
            }
            if (in_array($this->word($at), ['on', 'using'], true) && ! ($fed && $this->upserts($at))
                && ($at = $this->condition($at + 1, $ends, $fed)) === null) {
                return null;
            }
            $length = $this->is($at, ',') ? 1 : $this->join($at);
            if ($length === 0) {
                break;
            }
            $at += $length;
        }
        // Two tables under one name: nothing says which of them a qualifier means.
        $names = array_map(strtolower(...), array_column($refs, 'as'));

        return count($names) === count(array_unique($names)) ? [$refs, $at] : null;
    }

    /**
     * One table and the name it goes by, added to `$refs`.
     *
     * @param  list<array{table: string, as: string}>  $refs
     * @return int|null where the next token starts
     */
    private function table(int $at, array &$refs): ?int
    {
        $name = $this->identifier($at);
        if ($name === null || $this->is($at + 1, '.') || $this->is($at + 1, '(')) {
            return null;
        }
        $at++;
        $as = $this->word($at) === 'as';
        $alias = $this->identifier($as ? $at + 1 : $at);
        if ($as && $alias === null) {
            return null;
        }
        $refs[] = ['table' => $name, 'as' => $alias ?? $name];

        return $alias === null ? $at : $at + ($as ? 2 : 1);
    }

    /**
     * Where the condition of a join ends: the next join, comma or clause outside brackets.
     *
     * @param  list<string>  $ends
     */
    private function condition(int $at, array $ends, bool $fed): ?int
    {
        for ($depth = 0; isset($this->tokens[$at]); $at++) {
            $depth += $this->is($at, '(') ? 1 : ($this->is($at, ')') ? -1 : 0);
            if ($depth > 0) {
                continue;
            }
            $word = $this->word($at);
            // `left(a, 3)` in a condition is a function, not a join.
            if ($this->is($at, ',') || $this->join($at) > 0 || $this->clause($at, $ends) || ($fed && $this->upserts($at))) {
                return $at;
            }
            if (in_array($word, ['natural', 'straight_join', 'full', 'outer', 'apply'], true)
                || (in_array($word, [...self::INNER_JOINS, ...self::OUTER_JOINS], true)
                    && in_array($this->word($at + 1), ['outer', 'apply'], true))) {
                return null;
            }
        }

        return $at;
    }

    /**
     * Whether one of these clauses starts at `$at`. `b.group = 1` and `a.id = offset` name columns:
     * a clause follows a complete value, never a qualifier or an operator.
     *
     * @param  list<string>  $words
     */
    private function clause(int $at, array $words): bool
    {
        if (! in_array($this->word($at), $words, true)) {
            return false;
        }
        [$type, $text] = $this->tokens[$at - 1];
        if ($type === 'punct') {
            // `?` is a binding, so a value.
            return $text === ')' || $text === '?';
        }

        // `b.and` is a column, so what follows it is not expecting a value.
        return ! in_array($this->word($at - 1), self::BEFORE_VALUE, true) || $this->is($at - 2, '.');
    }

    /** How many words the join at `$at` takes: `join`, `inner join`, `left outer join`. 0: none is there. */
    private function join(int $at): int
    {
        $word = $this->word($at);
        if ($word === 'join') {
            return 1;
        }
        if (in_array($word, self::OUTER_JOINS, true) && $this->word($at + 1) === 'outer') {
            return $this->word($at + 2) === 'join' ? 3 : 0;
        }

        return in_array($word, [...self::INNER_JOINS, ...self::OUTER_JOINS], true) && $this->word($at + 1) === 'join' ? 2 : 0;
    }

    /** `on duplicate key update`, `on conflict`; `on conflict.id = ...` is a join condition on a table. */
    private function upserts(int $at): bool
    {
        return $this->word($at) === 'on' && in_array($this->word($at + 1), ['duplicate', 'conflict'], true)
            && ! $this->is($at + 2, '.');
    }

    /**
     * `INSERT [IGNORE] INTO t` and `REPLACE INTO t`, with values or fed by one `SELECT`.
     *
     * @return array{operation: string|null, tables: list<array{table: string, operation: string, role: string}>}|null
     */
    private function insert(int $into, string $operation, bool $hashed): ?array
    {
        $name = $this->identifier($into + 1);
        if ($this->word($into) !== 'into' || $name === null || $this->is($into + 2, '.')
            || $this->has('with') || $this->has('table') || $this->has('into', $into + 1)) {
            return null;
        }
        $at = $into + 2;
        for ($i = $at; isset($this->tokens[$i]); $i++) {
            // `on duplicate key update`, `on conflict ... do update`
            if ($this->word($i) === 'update' && in_array($this->word($i - 1), ['key', 'do'], true)) {
                $operation = 'upsert';
            }
        }

        $select = $this->word($at) === 'select' ? $at : $this->afterColumns($at);
        if ($select !== null && $this->word($select) === 'select') {
            $read = $this->selected($select, $hashed, true);

            return $read === null ? null : $this->tables($operation, [$name], $read, 'subquery');
        }
        $follows = $this->is($at, '(') || in_array($this->word($at), ['values', 'value', 'set', 'default'], true);

        return $follows && ! $this->has('select') ? $this->tables($operation, [$name]) : null;
    }

    /** Where `(a, b)` at `$at` ends; null when it is not a list of column names. */
    private function afterColumns(int $at): ?int
    {
        if (! $this->is($at, '(')) {
            return null;
        }
        do {
            if ($this->column($at + 1) === null) {
                return null;
            }
            $at += 2;
        } while ($this->is($at, ','));

        return $this->is($at, ')') ? $at + 1 : null;
    }

    /**
     * `UPDATE t SET`, `UPDATE a JOIN b ON ... SET a.x = ...` and PostgreSQL's
     * `UPDATE a SET ... FROM b`. The tables whose columns `SET` assigns are written, the rest read.
     *
     * @return array{operation: string|null, tables: list<array{table: string, operation: string, role: string}>}|null
     */
    private function update(): ?array
    {
        if ($this->has('select') || $this->has('with') || $this->has('table') || $this->has('into')) {
            return null;
        }
        $list = $this->tableList(1, ['set']);
        if ($list === null || $this->word($list[1]) !== 'set') {
            return null;
        }
        [$refs, $set] = $list;
        $assigned = $this->assignments($set + 1);
        if ($assigned === null) {
            return null;
        }
        [$qualifiers, $at] = $assigned;

        $others = [];
        if ($this->word($at) === 'from') {
            // SQL Server writes `update o set ... from orders o`: there `o` is not a table.
            $list = count($refs) === 1 && array_filter($qualifiers) === [] ? $this->tableList($at + 1, self::AFTER_WRITE) : null;
            if ($list === null || $this->names($refs, $list[0])) {
                return null;
            }
            [$others, $at] = $list;
        }
        if ((isset($this->tokens[$at]) && ! in_array($this->word($at), self::AFTER_WRITE, true))
            || $this->topLevel('from', $at) !== [] || $this->topLevel('join', $at) !== []) {
            return null;
        }

        $aliases = array_column($refs, 'table', 'as');
        $written = [];
        foreach ($qualifiers as $qualifier) {
            // With one table a bare column is its own; with more, nothing says whose it is.
            $as = $qualifier ?? (count($refs) === 1 ? $refs[0]['as'] : null);
            if ($as === null || ! isset($aliases[$as])) {
                return null;
            }
            $written[$as] = true;
        }

        return $this->split('update', $refs, $written, $others);
    }

    /**
     * The `a.x = ..., y = ...` of a `SET`.
     *
     * @return array{0: list<string|null>, 1: int}|null the qualifier of each column, and what follows
     */
    private function assignments(int $at): ?array
    {
        $qualifiers = [];
        while (true) {
            $qualifier = null;
            $column = $this->column($at);
            if ($column !== null && $this->is($at + 1, '.')) {
                [$qualifier, $at] = [$column, $at + 2];
                $column = $this->column($at);
            }
            if ($column === null || ! $this->is($at + 1, '=')) {
                return null;
            }
            $qualifiers[] = $qualifier;
            for ($at += 2, $depth = 0; isset($this->tokens[$at]); $at++) {
                $depth += $this->is($at, '(') ? 1 : ($this->is($at, ')') ? -1 : 0);
                // No value holds a join: this is not the statement it looks like.
                if ($depth === 0 && $this->word($at) === 'join') {
                    return null;
                }
                if ($depth === 0 && ($this->is($at, ',') || $this->clause($at, self::AFTER_WRITE)
                    || ($this->word($at) === 'from' && ! $this->distinctFrom($at)))) {
                    break;
                }
            }
            if (! $this->is($at, ',')) {
                return [$qualifiers, $at];
            }
            $at++;
        }
    }

    /**
     * `DELETE FROM t`, `DELETE a, b FROM a JOIN b ...` and PostgreSQL's `DELETE FROM a USING b`.
     *
     * @return array{operation: string|null, tables: list<array{table: string, operation: string, role: string}>}|null
     */
    private function delete(): ?array
    {
        if ($this->has('select') || $this->has('with') || $this->has('table') || $this->has('into')) {
            return null;
        }
        $targets = $others = [];
        if ($this->word(1) === 'from') {
            $at = $this->table(2, $targets);
            if ($at !== null && $this->word($at) === 'using') {
                $list = $this->tableList($at + 1, self::AFTER_WRITE);
                // MySQL's `delete from a using a join b` names a table of the list instead.
                if ($list === null || $this->names($targets, $list[0])) {
                    return null;
                }
                [$others, $at] = $list;
            }
            $refs = $targets;
            $written = array_fill_keys(array_column($targets, 'as'), true);
        } else {
            for ($at = 1, $written = []; ($name = $this->identifier($at)) !== null; $at += 2) {
                $written[$name] = true;
                if (! $this->is($at + 1, ',')) {
                    break;
                }
            }
            $list = $name !== null && $this->word($at + 1) === 'from' ? $this->tableList($at + 2, self::AFTER_WRITE) : null;
            // A name before `from` that none of its tables goes by is not guessed.
            if ($list === null || array_diff_key($written, array_column($list[0], 'table', 'as')) !== []) {
                return null;
            }
            [$refs, $at] = $list;
        }
        $ends = $at !== null && (! isset($this->tokens[$at]) || in_array($this->word($at), self::AFTER_WRITE, true));

        return $ends && $this->topLevel('from', $at) === [] && $this->topLevel('join', $at) === []
            ? $this->split('delete', $refs, $written, $others)
            : null;
    }

    /**
     * Whether a table or alias of one list is also in the other.
     *
     * @param  list<array{table: string, as: string}>  $first
     * @param  list<array{table: string, as: string}>  $second
     */
    private function names(array $first, array $second): bool
    {
        $of = static fn (array $refs): array => array_map(strtolower(...), [...array_column($refs, 'table'), ...array_column($refs, 'as')]);

        return array_intersect($of($first), $of($second)) !== [];
    }

    /**
     * @param  list<array{table: string, as: string}>  $refs
     * @param  array<string, true>  $written  by the name each goes by
     * @param  list<array{table: string, as: string}>  $others  tables that are only read
     * @return array{operation: string|null, tables: list<array{table: string, operation: string, role: string}>}
     */
    private function split(string $operation, array $refs, array $written, array $others): array
    {
        $writes = $reads = [];
        foreach ($refs as $ref) {
            if (isset($written[$ref['as']])) {
                $writes[] = $ref['table'];
            } else {
                $reads[] = $ref['table'];
            }
        }

        return $this->tables($operation, $writes, [...$reads, ...array_column($others, 'table')], 'join');
    }

    /**
     * One entry per table that is written and one per table that is read; a table can be both.
     *
     * @param  list<string>  $written
     * @param  list<string>  $read
     * @param  string  $first  the role of the first table read; the others are `join`
     * @return array{operation: string|null, tables: list<array{table: string, operation: string, role: string}>}
     */
    private function tables(string $operation, array $written, array $read = [], string $first = 'join'): array
    {
        // `from dual` names no table.
        $named = static fn (string $table): bool => strcasecmp($table, 'dual') !== 0;
        $writes = $reads = [];
        foreach ($written as $table) {
            $writes[$table] = ['table' => $table, 'operation' => $operation, 'role' => 'target'];
        }
        foreach (array_filter($read, $named) as $table) {
            $reads[$table] ??= ['table' => $table, 'operation' => 'select', 'role' => $reads === [] ? $first : 'join'];
        }
        $tables = [...array_values($writes), ...array_values($reads)];

        return ['operation' => $tables === [] ? null : $operation, 'tables' => $tables];
    }

    private function column(int $at): ?string
    {
        return in_array($this->tokens[$at][0] ?? null, ['word', 'name'], true) ? $this->tokens[$at][1] : null;
    }

    private function distinctFrom(int $at): bool
    {
        return $this->word($at - 1) === 'distinct' && in_array($this->word($at - 2), ['is', 'not'], true);
    }

    /** The lower-cased keyword at a position; `''` when there is none. A quoted name is not a keyword. */
    private function word(int $at): string
    {
        return ($this->tokens[$at][0] ?? null) === 'word' ? strtolower($this->tokens[$at][1]) : '';
    }

    private function is(int $at, string $punct): bool
    {
        return ($this->tokens[$at] ?? null) === ['punct', $punct];
    }

    private function identifier(int $at): ?string
    {
        [$type, $text] = $this->tokens[$at] ?? ['', ''];
        $named = $type === 'name' || ($type === 'word' && ! in_array(strtolower($text), self::RESERVED, true));

        return $named && preg_match('/^[A-Za-z_]\w*$/D', $text) === 1 ? $text : null;
    }

    private function has(string $word, int $from = 0): bool
    {
        for ($at = $from; isset($this->tokens[$at]); $at++) {
            if ($this->word($at) === $word) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where a keyword stands outside brackets, so `extract(year from x)` is not a `from`.
     * Neither is `is [not] distinct from`.
     *
     * @return list<int>
     */
    private function topLevel(string $word, int $from): array
    {
        $found = [];
        $depth = 0;
        for ($at = 0; isset($this->tokens[$at]); $at++) {
            $depth += $this->is($at, '(') ? 1 : ($this->is($at, ')') ? -1 : 0);
            if ($at >= $from && $depth === 0 && $this->word($at) === $word && ! $this->distinctFrom($at)) {
                $found[] = $at;
            }
        }

        return $found;
    }

    /**
     * The tokens without comments. Null when where a string, name or comment ends depends on the
     * database: nothing after that point can be trusted.
     *
     * @param  bool|null  $hashed  set when a `#` comment was skipped
     * @return list<array{0: string, 1: string}>|null
     */
    private static function tokens(string $sql, ?bool &$hashed): ?array
    {
        $tokens = [];
        $hashed = false;
        $length = strlen($sql);
        for ($at = 0; $at < $length;) {
            $char = $sql[$at];
            $next = $sql[$at + 1] ?? '';
            if (ctype_space($char)) {
                $at++;
            } elseif ($char === '-' && $next === '-') {
                // MySQL needs a space after `--`; `1--1` is arithmetic there.
                if ($at + 2 < $length && ! ctype_space($sql[$at + 2])) {
                    return null;
                }
                $at += strcspn($sql, "\r\n", $at);
            } elseif ($char === '#') {
                // `#>` and `#-` are PostgreSQL operators, not comments.
                if ($next === '>' || $next === '-') {
                    return null;
                }
                $hashed = true;
                $at += strcspn($sql, "\r\n", $at);
            } elseif ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $at + 2);
                // `/*!` and `/*+` are run by the database; PostgreSQL nests comments.
                if ($end === false || in_array($sql[$at + 2], ['!', '+'], true)
                    || str_contains(substr($sql, $at + 2, $end - $at - 2), '/*')) {
                    return null;
                }
                $at = $end + 2;
            } elseif ($char === "'" || $char === '"' || $char === '`') {
                $end = self::closing($sql, $at, $char);
                if ($end === null) {
                    return null;
                }
                $tokens[] = [$char === "'" ? 'value' : 'name', substr($sql, $at + 1, $end - $at - 1)];
                $at = $end + 1;
            } elseif ($char === '[') {
                // Only `[name]`: an array or an odd SQL Server name could hide a quote.
                if (preg_match('/\G\[([A-Za-z_]\w*)\]/', $sql, $found, 0, $at) !== 1) {
                    return null;
                }
                $tokens[] = ['name', $found[1]];
                $at += strlen($found[0]);
            } elseif ($char === '$' || $char === ']') {
                return null;
            } elseif (preg_match('/\G(?:::|[:@]++\w*+)/', $sql, $found, 0, $at) === 1) {
                // A cast, or a binding or variable: `:from` is not the keyword.
                $tokens[] = [$found[0] === '::' ? 'punct' : 'value', $found[0]];
                $at += strlen($found[0]);
            } elseif (preg_match('/\G[\w\x80-\xff]++/', $sql, $found, 0, $at) === 1) {
                $tokens[] = ['word', $found[0]];
                $at += strlen($found[0]);
            } else {
                $tokens[] = ['punct', $char];
                $at++;
            }
        }

        return $tokens;
    }

    /**
     * Where the quote opened at `$at` closes; a doubled quote stays inside. An odd number of
     * backslashes before a quote ends the string on one database and not on another.
     */
    private static function closing(string $sql, int $at, string $quote): ?int
    {
        for ($end = strpos($sql, $quote, $at + 1); $end !== false; $end = strpos($sql, $quote, $end + 1)) {
            $slashes = 0;
            while ($end - $slashes - 1 > $at && $sql[$end - $slashes - 1] === '\\') {
                $slashes++;
            }
            if ($slashes % 2 === 1) {
                return null;
            }
            if (($sql[$end + 1] ?? '') !== $quote) {
                return $end;
            }
            // The second quote of a pair is not a closing one.
            $end++;
        }

        return null;
    }
}
