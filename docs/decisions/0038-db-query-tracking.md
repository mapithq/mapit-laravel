# 0038. Queries that bypass Eloquent models

Status: accepted. This record and the [`queries` fixture](../../tests/Fixtures/apps/queries/EXPECTED.md) came first;
the code follows in several pull requests.

**Built:** query builder calls on a literal table name, through the facade or an injected connection, with
`DB::connection()`, builders held in a variable or returned, joins, `from()` and subqueries; class constants; raw SQL;
the unresolved entries of those calls and the doctor sentence for them; `table_without_migration`, the change to
`table_without_model`, and the operation in `mapit:impact`; the viewer; artisan commands (amendment below).

Choices made while building, where this record did not say:

- `updateFrom` (PostgreSQL) writes with `operation: update`.
- A `schema.table` literal gives no edge: its id would read as a table of another connection.
- `toSql()`, `toRawSql()`, `dd()`, `raw()`, `getBindings()` and the other getters run nothing and give no edge.
- A builder that is neither run nor returned (only held, or handed to other code) gives no edge.
- With no `table()`, a chain that writes draws nothing for its `from()`: it is not a read.
- A join or subquery of a returned builder is `inferred`, with `operation: select`.
- A subquery is read where its outer query is built by the query builder. One given to an Eloquent builder
  (`Order::whereIn('id', DB::table(...))`) is not read yet.
- A connection name that is not a literal gives no edge and one unresolved entry per query, with the reason of the
  name's expression, whatever the table is (a choice made where this record did not say). A class constant there is
  `expression`: constants are read for table names only. `connection(null)` is the default connection.
- `self::` and `parent::` are read from the class that declares the method. `static::` is read from the analysed
  class, and is unresolved when a class of the app that extends it redeclares the constant. A constant that is not
  itself a string literal (concatenation, another constant), or is declared outside the app, is `expression`.
- An array element takes the reason of its array (`$options['table']` is `variable`); `Config::get()` and
  `config()->get()` are `config`.
- A literal or constant that is not a plain table name (`schema.table`) gives no edge and no entry.
- A subquery given to `table()` or `from()` is walked on its own and is not an unreadable name.
- `meta.unresolved_queries` has one query per line: a certain one first, then a write. `metadata.unresolved` keeps
  every reason on the line. A helper reached from two methods of one actor keeps one `from_method`.

Choices made for raw SQL, where "Raw SQL" below is thin (coordinator's and builder's readings, not owner decisions):

- The operation is what the SQL says, not the method name: `DB::statement('delete from orders')` is `delete`.
  `replace into`, and an `insert` with `on duplicate key update` or `on conflict ... do update`, are `upsert`. For SQL
  that cannot be read, the operation is the method's (`unknown` for `statement`, `unprepared` and
  `affectingStatement`).
- `create table ... select` is unresolved: DDL is not read, and it does read rows.
- A statement that touches no rows gives no edge and no entry: DDL, `set`, `show`, transaction and maintenance
  statements, and a `select` with no `from` (`select 1`) or `from dual`. `truncate` and `explain` are outside the
  grammar, so they are unresolved.
- The first table of a `select` is the `target`; the rest, comma lists included, are `join`. A table read twice is
  one edge.
- In `INSERT ... SELECT` the first table of the `select` has `role: subquery`, as the query builder's subqueries do,
  and the rest of it `join`.
- Only a string literal (nowdoc and a heredoc without variables included) is read, not a variable or a constant.
- Also unresolved: `natural`, `lateral` and `straight_join`, index hints, two tables under one name,
  `delete a.*`, an unquoted keyword as a table name (`low_priority` and `quick` included), and SQL whose strings or comments end in different places on
  different databases (`\'`, `--` with no space, `/*!`, nested comments, `$$`).

Choices made for `mapit:doctor` and `mapit:impact`, where this record did not say (the builder's readings, not owner
decisions):

- `table_without_model` is silent for any incoming `reads` or `writes` edge, `inferred` ones included.
- A vendor table is one in the list of framework and package tables, or one a package migration names
  (`vendor/*/*/database/migrations` and `vendor/*/*/migrations`, `.stub` files included).
- `table_without_migration` is also silent when a migration quotes the name or creates it in SQL (a view, raw DDL, a
  constant, `Schema::table()`, another letter case), for `pg_*` and `sqlite_*` catalogs, and for a table a model maps
  to (`model_without_migration` covers it). One problem per table, at its first `certain` query by file and line.
- Any file in `database/schema/` whose name does not start with a dot counts as a dump.
- A `mapit:impact` step into a table has `operation` and `role` (in text, the role only for `join` and `subquery`).
  A chain has one step per caller, so a method that reads and writes a table is shown writing it, and only one of
  two writes is shown.

Choices made for the viewer, where this record did not say (the builder's readings, not owner decisions):

- A query edge reads `writes · upsert`, with `join` or `subquery` after it. An operation that is not known reads
  `unknown`, and the details say the caller may write.
- The tree keeps one row per table and method, and lists on it what each of those queries does. A trace lists a table
  again when another caller does something else to it.
- The graph draws one line for the query edges with the same ends, edge type, `via` and confidence, and lists on it
  each thing those queries do once (`reads · select, select · join`), one under another. The details list each query.
- The details of a node with `unresolved_queries` count lines, not queries (the graph keeps one query per line).
- An unreadable query is worded "table or connection name": the entry does not say which of the two it was. The
  viewer and `mapit:doctor` word it by its reason, in the same words.

## Context

Mapit reaches a table through a model. A query made with the `DB` facade, an injected connection, the query
builder or raw SQL is dropped today, so the map says that nothing writes the table:

```php
DB::table('order_notes')->updateOrInsert(['order_id' => $order->id], ['body' => $request->input('body')]);
```

`MethodAnalyzer` already walks every method body of actions, services, jobs, listeners and Livewire components,
and the schema already allows `reads` and `writes` from those actors to a `table`.

## Decision

**What is read.** A query gives a `reads` or `writes` edge from the actor straight to `table:<name>`, with the
evidence line. Precision comes before recall: a table name that cannot be read for sure gives no edge, only an
unresolved entry. Nothing is run (ADR 0001).

- The facade is `Illuminate\Support\Facades\DB` or the global `DB` alias. Another class named `DB` is not.
- An injected `ConnectionInterface`, `Connection`, `DatabaseManager` or `ConnectionResolverInterface` counts as the
  facade. A `delete()` or `update()` on a variable of unknown type is never a query.
- A builder kept in a local variable keeps its table: `$query->delete()` writes it. Holding it is not a query.
- `DB::transaction()` and `DB::afterCommit()` add no edge; the queries in their closures do.
- `table('order_notes as n')` is `order_notes`.
- `DB::connection('reporting')->table('order_stats')` is `table:reporting.order_stats`, as `MigrationExtractor`
  writes it.

**Operation.** `meta.method` is the called method, chosen as for models: the write method, else the first method
called after `table()`. `meta.operation`:

| Methods | Edge | `operation` |
|---|---|---|
| `insert*` | `writes` | `insert` |
| `update`, `increment*`, `decrement*` | `writes` | `update` |
| `upsert`, `updateOrInsert` | `writes` | `upsert` |
| `delete` | `writes` | `delete` |
| `truncate` | `writes` | `truncate` |
| reading chains (`get`, `first`, `find`, `value`, `pluck`, `exists`, `count`, `paginate`, ...) | `reads` | `select` |
| none: the builder is returned without being run | `reads`, `inferred` | `unknown` |

**A returned builder** (for example a repository `query()` method) is an `inferred` `reads` edge with
`meta.operation: "unknown"`: the caller runs it, and may write with it. With nothing called after `table()`,
`meta.method` is `table`. The schema has no neutral edge type, and adding one would be a schema change; revisit
when the schema next changes (owner, 2026-12-14).

**Joins and subqueries.** `join*`, `leftJoin*`, `rightJoin*`, `crossJoin*`, `straightJoin*` (Laravel 13, MySQL) and
`from()` read their table. A chain that writes still writes only its own `table()`. An inner builder passed to a
builder method (`whereIn`, `joinSub`, `fromSub`) is walked on its own, and the parameter of a closure passed to a
builder method (`whereExists`) is a builder, so its `from()` reads. These have `role: join` or `role: subquery`.

**Table names.** A literal string, or a class constant of the app holding one (`self::TABLE`, `static::TABLE`;
`table_via: constant`). Anything else is unresolved, with a reason: `variable`, `property` (`$this->table`, even with
a literal default), `config` (`config()` or `env()`) or `expression` (concatenation, a method result such as
`getTable()`). A connection name that is not a literal gives no edge either: the table id would be a guess.

**Raw SQL** (`DB::select`, `selectOne`, `scalar`, `cursor`, `insert`, `update`, `delete`, `statement`, `unprepared`,
`affectingStatement`). Only a plain literal holding one statement is read, case-insensitively, comments stripped.

Every table of a statement is read with what happens to it (asked by the owner on 2026-12-24: "try to tell the
operation apart, and also identify the tables that the select, join, delete, insert and update operations happen
on"). One edge per table that is written and one per table that is read; a table can have both. `tables` below is
`t [[AS] alias] (, t2 | [INNER|CROSS|LEFT [OUTER]|RIGHT [OUTER]|FULL [OUTER]] JOIN t3 [ON ... | USING (...)])*`.
`NATURAL` and `LATERAL` joins and `APPLY` are not read.

| Statement | Written | Read (`reads`, `select`) |
|---|---|---|
| `SELECT ... FROM tables` | | the first table `role: target`, the rest `join` |
| `INSERT [IGNORE] INTO a`, `REPLACE INTO a`, with values | `a` | |
| `INSERT [IGNORE] INTO a [(cols)] SELECT ... FROM tables`, and `REPLACE` | `a` | the first table `subquery`, the rest `join` |
| `UPDATE tables SET ...` | each table whose columns `SET` assigns, through its alias | the others, `join` |
| `UPDATE a [[AS] x] SET ... FROM tables` (PostgreSQL) | `a` | `tables`, `join` |
| `DELETE FROM a [[AS] x]` | `a` | |
| `DELETE a [, b] FROM tables` | the tables named before `FROM`, aliases resolved | the others, `join` |
| `DELETE FROM a [[AS] x] USING tables` (PostgreSQL) | `a` | `tables`, `join` |

A written table is `role: target`. The operation comes from the SQL: `insert`, `update`, `delete`, `upsert`, `select`.

An identifier is `[A-Za-z_][A-Za-z0-9_]*`, optionally in backticks, double quotes or brackets. **A statement is
never read in part:** when any of its tables is not certain it gives no edge and one unresolved entry with the reason
`raw-sql`. That covers interpolation, a variable, a subquery `(select`, `with`, `union`, a `;` inside the statement,
`schema.table`, a bare column in the `SET` of a statement with several tables, a qualifier or a name before `FROM`
that no table goes by (a table with an alias goes by the alias only), and a PostgreSQL form whose first table also
appears after `FROM` or `USING` (there SQL Server and MySQL mean something else). `meta.via` is `raw-sql`. The SQL is
never copied into `meta`: the evidence snippet is the only copy.

**Unresolved is not a confidence.** `confidence` stays `certain` or `inferred`. An unreadable table is no edge plus
`meta.unresolved_queries` on the actor and an entry of `kind: query` in `metadata.unresolved` (one per actor and
reason), as unreadable UI targets do (ADR 0030). Edge and node shapes are in
[graph-schema.md](../graph-schema.md#queries-that-bypass-models-adr-0038). Only `meta` keys and an unresolved kind
are added, so `schema_version` stays 1.

**Not read:** `Schema::` calls and migrations (`MigrationExtractor` owns them), DDL in `DB::statement`, `DB::raw()`
fragments and Eloquent joins (`Order::join()`). Artisan commands came in a follow-up (amendment below).

**Commands.** `mapit:impact` shows the operation. `mapit:doctor` no longer reports `table_without_model` for a table
that is read or written, and gains `table_without_migration` at `low`: only for a `certain` query-builder or raw SQL
edge, only when the app has migrations, never for a table with a connection prefix, a vendor table, or when a schema
dump exists. It is raised to `medium` after one real-app scan shows it stays quiet (owner, 2026-12-15).

## Consequences

- Apps that query without models get more edges. Heavy use of raw queries makes hub table nodes; the viewer already
  lists more than 40 neighbours instead of drawing them.
- `DB::connection('mysql')`, where `mysql` is the default, gives `table:mysql.x`, not `table:x`. This matches
  `MigrationExtractor`; the doctor skips prefixed tables for this reason.
- The raw SQL grammar is strict: it misses valid SQL rather than name a wrong table.
- `straightJoin*` does not exist on Laravel 11 and 12, so no version guard is needed.

## Amendment: artisan commands (owner, 2026-12-14: right after the series)

`command` is an actor, as `job` is: what `handle()` does (`__invoke()` when there is no `handle()`) gives the same
edges a job's does, queries and everything else, and the services it calls are followed. No new node or edge type,
so `schema_version` stays 1.

**Which commands.** Every class of `app/` that is not abstract and extends `Illuminate\Console\Command`,
`GeneratorCommand`, `MigrationGeneratorCommand` or Symfony's `Command` (run by `execute()`), directly or through a
base class of the app, in any namespace. A class in a `Console` namespace with another parent from outside the app
counts when its name can be read. `Artisan::command()` closures in the route files count too: the analysis already
takes a closure, as for listeners.

**Name.** As `Illuminate\Console\Command` reads it: `#[Signature]`, else `$signature`, else `$name`, else
`#[AsCommand]` (the first name, without aliases). Properties are inherited; attributes are read on the class only.
The id stays `command:<name>`, so a scheduled command and its `handle()` are one node.

**Unreadable names.** A name that is not a string written out (a constant, concatenation, `config()`, `setName()`)
gives no node, because the id would be invented, and so no edge. It is listed in `metadata.unresolved` as
`kind: command`, and `mapit:doctor` reports it at `low`. A class with no name that another command extends is a base,
not a command, and is not listed.

**Every command has a node**, with or without anything found, as every job has: it is an entry point of the app.

**Not read:** calls to a command (`Artisan::call()`, `$this->call()`), commands of packages, and `Artisan::command()`
outside the route files.

