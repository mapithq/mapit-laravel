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
    ];

    /** What may follow the tables of a `SELECT`. */
    private const AFTER_TABLES = ['where', 'group', 'having', 'order', 'limit', 'offset', 'for', 'lock', 'window', 'fetch'];

    /** The join words the grammar has, before `join`. */
    private const JOINS = ['left', 'right', 'inner', 'cross'];

    /** @param  list<array{0: string, 1: string}>  $tokens  `[type, text]`: word, name (quoted), value or punct */
    private function __construct(private readonly array $tokens) {}

    /**
     * `operation` is null for a statement with no table to report. Null overall: unreadable.
     *
     * @return array{operation: string|null, tables: list<array{table: string, role: string}>}|null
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

    /** @return array{operation: string|null, tables: list<array{table: string, role: string}>}|null */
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
            'insert' => $this->insert($this->word(1) === 'ignore' ? 2 : 1, 'insert'),
            'replace' => $this->insert(1, 'upsert'),
            'update' => $this->word(2) === 'set' && ! $this->readsMore(3) ? $this->write('update', 1) : null,
            'delete' => $this->delete(),
            default => null,
        };
    }

    /** @return array{operation: string|null, tables: list<array{table: string, role: string}>}|null */
    private function select(bool $hashed): ?array
    {
        // A second `select` is a subquery or a union; `table x` is a subquery too.
        if ($this->has('select', 1) || $this->has('union') || $this->has('intersect') || $this->has('except')
            || $this->has('into') || $this->has('with') || $this->has('table')) {
            return null;
        }
        $from = $this->topLevel('from', 1);
        if ($from === []) {
            // `select 1`. A `#` may have hidden the `from` of a temporary table or an operator.
            return $hashed ? null : ['operation' => null, 'tables' => []];
        }
        if (count($from) > 1) {
            return null;
        }

        $names = [];
        $at = $from[0] + 1;
        while (true) {
            if (($at = $this->table($at, $names)) === null) {
                return null;
            }
            if (in_array($this->word($at), ['on', 'using'], true) && ($at = $this->condition($at + 1)) === null) {
                return null;
            }
            $word = $this->word($at);
            if ($this->is($at, ',')) {
                $at++;
            } elseif ($word === 'join') {
                $at++;
            } elseif (in_array($word, self::JOINS, true) && $this->word($at + 1) === 'join') {
                $at += 2;
            } elseif (isset($this->tokens[$at]) && ! in_array($word, self::AFTER_TABLES, true)) {
                return null;
            } else {
                break;
            }
        }
        if ($this->topLevel('join', $at) !== []) {
            return null;
        }

        // `from dual` names no table. A table joined to itself is listed once.
        $tables = [];
        foreach ($names as $name) {
            if (strcasecmp($name, 'dual') !== 0) {
                $tables[$name] ??= ['table' => $name, 'role' => $tables === [] ? 'target' : 'join'];
            }
        }

        return ['operation' => $tables === [] ? null : 'select', 'tables' => array_values($tables)];
    }

    /**
     * One table and its alias, added to `$names`.
     *
     * @param  list<string>  $names
     * @return int|null where the next token starts
     */
    private function table(int $at, array &$names): ?int
    {
        $name = $this->identifier($at);
        if ($name === null || $this->is($at + 1, '.') || $this->is($at + 1, '(')) {
            return null;
        }
        $names[] = $name;
        $at++;
        if ($this->word($at) === 'as') {
            return $this->identifier($at + 1) === null ? null : $at + 2;
        }

        return $this->identifier($at) === null ? $at : $at + 1;
    }

    /** Where the condition of a join ends: the next join, comma or clause outside brackets. */
    private function condition(int $at): ?int
    {
        for ($depth = 0; isset($this->tokens[$at]); $at++) {
            $depth += $this->is($at, '(') ? 1 : ($this->is($at, ')') ? -1 : 0);
            if ($depth > 0) {
                continue;
            }
            $word = $this->word($at);
            $next = $this->word($at + 1);
            // `left(a, 3)` in a condition is a function, not a join.
            if ($this->is($at, ',') || $word === 'join' || in_array($word, self::AFTER_TABLES, true)
                || (in_array($word, self::JOINS, true) && $next === 'join')) {
                return $at;
            }
            if (in_array($word, ['natural', 'straight_join', 'full', 'outer', 'apply'], true)
                || (in_array($word, self::JOINS, true) && in_array($next, ['outer', 'apply'], true))) {
                return null;
            }
        }

        return $at;
    }

    /**
     * `INSERT [IGNORE] INTO t` and `REPLACE INTO t`, never fed by a query.
     *
     * @return array{operation: string, tables: list<array{table: string, role: string}>}|null
     */
    private function insert(int $into, string $operation): ?array
    {
        $follows = $this->is($into + 2, '(') || in_array($this->word($into + 2), ['values', 'value', 'set', 'default'], true);
        if ($this->word($into) !== 'into' || ! $follows || $this->has('select') || $this->has('with')
            || $this->has('table') || $this->has('into', $into + 1)) {
            return null;
        }
        for ($at = $into + 2; isset($this->tokens[$at]); $at++) {
            // `on duplicate key update`, `on conflict ... do update`
            if ($this->word($at) === 'update' && in_array($this->word($at - 1), ['key', 'do'], true)) {
                $operation = 'upsert';
            }
        }

        return $this->write($operation, $into + 1);
    }

    /**
     * `DELETE FROM t`: no alias, no second table.
     *
     * @return array{operation: string, tables: list<array{table: string, role: string}>}|null
     */
    private function delete(): ?array
    {
        $ends = ! isset($this->tokens[3]) || in_array($this->word(3), ['where', 'order', 'limit', 'returning'], true);

        return $this->word(1) === 'from' && $ends && ! $this->readsMore(3) ? $this->write('delete', 2) : null;
    }

    /** Whether the rest of an update or delete reads another table, or writes a second one. */
    private function readsMore(int $at): bool
    {
        return $this->has('select') || $this->has('with') || $this->has('table') || $this->has('into')
            || $this->topLevel('from', $at) !== [] || $this->topLevel('join', $at) !== [];
    }

    /** @return array{operation: string, tables: list<array{table: string, role: string}>}|null */
    private function write(string $operation, int $at): ?array
    {
        $name = $this->identifier($at);

        return $name === null || $this->is($at + 1, '.')
            ? null
            : ['operation' => $operation, 'tables' => [['table' => $name, 'role' => 'target']]];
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
            if ($at >= $from && $depth === 0 && $this->word($at) === $word
                && ! ($this->word($at - 1) === 'distinct' && in_array($this->word($at - 2), ['is', 'not'], true))) {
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
