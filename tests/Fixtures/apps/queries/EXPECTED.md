# `queries` fixture: expected database query layer (ground truth)

An invented app (orders and their notes) that reaches its tables without going through a model: the `DB`
facade, an injected connection, the query builder and raw SQL. It is the contract for
[ADR 0038](../../../../docs/decisions/0038-db-query-tracking.md).

**Written by hand** from the source of this folder, applying the rules of the ADR. Paths are relative to
this folder. `file:line` references are checked by `tests/Unit/Fixtures/QueriesFixtureTest.php`: if you edit
the fixture, update the lines here in the same change.

**Produced.** A scan has every edge and unresolved query below, and the doctor results
(`tests/Unit/Extractors/QueriesFixtureTest.php`); the impact results are asserted in `tests/ImpactCommandTest.php`.

Scope: the `table` nodes, every `reads` and `writes` edge from an actor to a table, the unresolved queries,
and the `calls` edges that reach them. Routes, pages, elements and model edges are left to the extractors
that own them. `meta.method` and `meta.from_method` are the two names at the end of each edge id.

## Totals

| Edge | Count |
|---|---|
| `writes` to a table | 9 |
| `reads` of a table | 17 |
| `calls` | 11 |
| unresolved queries | 7 (5 entries in `metadata.unresolved`) |

## Nodes

### `table`

| id | defined at |
|---|---|
| `table:orders` | `database/migrations/2026_01_01_000001_create_orders_table.php:11` |
| `table:order_notes` | `database/migrations/2026_01_01_000002_create_order_notes_table.php:11` |
| `table:order_archive` | no `file`: no migration creates it |
| `table:reporting.order_stats` | no `file`: a table of the `reporting` connection |

## Edges

### `writes`

| id | confidence | operation | via | table_via | role | evidence |
|---|---|---|---|---|---|---|
| `controller_action:App\Http\Controllers\OrderNoteController@update\|writes\|table:order_notes#update>updateOrInsert` | certain | upsert | query-builder | literal | target | `app/Http/Controllers/OrderNoteController.php:21` |
| `service:App\Repositories\OrderNoteRepository\|writes\|table:order_notes#add>insertGetId` | certain | insert | query-builder | literal | target | `app/Repositories/OrderNoteRepository.php:17` |
| `service:App\Repositories\OrderNoteRepository\|writes\|table:order_notes#purge>delete` | certain | delete | query-builder | constant | target | `app/Repositories/OrderNoteRepository.php:28` |
| `service:App\Services\OrderStats\|writes\|table:reporting.order_stats#bump>increment` | certain | update | query-builder | literal | target | `app/Services/OrderStats.php:11` |
| `listener:App\Listeners\RecordOrderNote\|writes\|table:order_notes#handle>insert` | certain | insert | query-builder | literal | target | `app/Listeners/RecordOrderNote.php:12` |
| `job:App\Jobs\PruneOrderNotesJob\|writes\|table:order_archive#handle>insert` | certain | insert | query-builder | literal | target | `app/Jobs/PruneOrderNotesJob.php:15` |
| `job:App\Jobs\PruneOrderNotesJob\|writes\|table:order_notes#handle>delete` | certain | delete | raw-sql | literal | target | `app/Jobs/PruneOrderNotesJob.php:16` |
| `job:App\Jobs\PruneOrderNotesJob\|writes\|table:order_archive#handle>statement` | certain | insert | raw-sql | literal | target | `app/Jobs/PruneOrderNotesJob.php:17` |
| `job:App\Jobs\PruneOrderNotesJob\|writes\|table:orders#handle>update` | certain | update | raw-sql | literal | target | `app/Jobs/PruneOrderNotesJob.php:18` |

### `reads`

| id | confidence | operation | via | table_via | role | evidence |
|---|---|---|---|---|---|---|
| `service:App\Repositories\OrderNoteRepository\|reads\|table:order_notes#forOrder>where` | certain | select | query-builder | literal | target | `app/Repositories/OrderNoteRepository.php:22` |
| `service:App\Repositories\OrderNoteRepository\|reads\|table:orders#forOrder>join` | certain | select | query-builder | literal | join | `app/Repositories/OrderNoteRepository.php:22` |
| `service:App\Repositories\OrderNoteRepository\|reads\|table:order_notes#ofOpenOrders>whereIn` | certain | select | query-builder | constant | target | `app/Repositories/OrderNoteRepository.php:33` |
| `service:App\Repositories\OrderNoteRepository\|reads\|table:orders#ofOpenOrders>select` | certain | select | query-builder | literal | subquery | `app/Repositories/OrderNoteRepository.php:33` |
| `service:App\Repositories\OrderNoteRepository\|reads\|table:order_notes#recentQuery>latest` | inferred | unknown | query-builder | literal | target | `app/Repositories/OrderNoteRepository.php:39` |
| `service:App\Repositories\OrderNoteRepository\|reads\|table:orders#countOrdersWithNotes>joinSub` | certain | select | query-builder | literal | target | `app/Repositories/OrderNoteRepository.php:44` |
| `service:App\Repositories\OrderNoteRepository\|reads\|table:order_notes#countOrdersWithNotes>select` | certain | select | query-builder | literal | subquery | `app/Repositories/OrderNoteRepository.php:44` |
| `service:App\Repositories\OrderNoteRepository\|reads\|table:orders#ordersWithNotes>whereExists` | certain | select | query-builder | literal | target | `app/Repositories/OrderNoteRepository.php:49` |
| `service:App\Repositories\OrderNoteRepository\|reads\|table:order_notes#ordersWithNotes>from` | certain | select | query-builder | literal | subquery | `app/Repositories/OrderNoteRepository.php:49` |
| `service:App\Repositories\OrderNoteRepository\|reads\|table:order_notes#notesWithOrders>straightJoin` | certain | select | query-builder | literal | target | `app/Repositories/OrderNoteRepository.php:54` |
| `service:App\Repositories\OrderNoteRepository\|reads\|table:orders#notesWithOrders>straightJoin` | certain | select | query-builder | literal | join | `app/Repositories/OrderNoteRepository.php:54` |
| `service:App\Services\OrderStats\|reads\|table:order_notes#totals>select` | certain | select | raw-sql | literal | target | `app/Services/OrderStats.php:16` |
| `service:App\Services\OrderStats\|reads\|table:orders#totals>select` | certain | select | raw-sql | literal | join | `app/Services/OrderStats.php:16` |
| `job:App\Jobs\PruneOrderNotesJob\|reads\|table:order_notes#handle>statement` | certain | select | raw-sql | literal | subquery | `app/Jobs/PruneOrderNotesJob.php:17` |
| `job:App\Jobs\PruneOrderNotesJob\|reads\|table:orders#handle>statement` | certain | select | raw-sql | literal | join | `app/Jobs/PruneOrderNotesJob.php:17` |
| `job:App\Jobs\PruneOrderNotesJob\|reads\|table:order_notes#handle>update` | certain | select | raw-sql | literal | join | `app/Jobs/PruneOrderNotesJob.php:18` |
| `job:App\Jobs\PruneOrderNotesJob\|reads\|table:orders#handle>delete` | certain | select | raw-sql | literal | join | `app/Jobs/PruneOrderNotesJob.php:19` |

The `delete n from ...` of the job (`app/Jobs/PruneOrderNotesJob.php:19`) writes `order_notes` with the method
of line 16, so it is the same edge: more evidence, no new row.

### `calls`

| id | confidence | evidence |
|---|---|---|
| `controller_action:App\Http\Controllers\OrderController@show\|calls\|service:App\Repositories\OrderNoteRepository#show>forOrder` | certain | `app/Http/Controllers/OrderController.php:16` |
| `controller_action:App\Http\Controllers\OrderController@show\|calls\|service:App\Repositories\OrderNoteRepository#show>ofOpenOrders` | certain | `app/Http/Controllers/OrderController.php:17` |
| `controller_action:App\Http\Controllers\OrderController@show\|calls\|service:App\Repositories\OrderNoteRepository#show>recentQuery` | certain | `app/Http/Controllers/OrderController.php:18` |
| `controller_action:App\Http\Controllers\OrderController@show\|calls\|service:App\Repositories\OrderNoteRepository#show>countOrdersWithNotes` | certain | `app/Http/Controllers/OrderController.php:19` |
| `controller_action:App\Http\Controllers\OrderController@show\|calls\|service:App\Repositories\OrderNoteRepository#show>ordersWithNotes` | certain | `app/Http/Controllers/OrderController.php:20` |
| `controller_action:App\Http\Controllers\OrderController@show\|calls\|service:App\Repositories\OrderNoteRepository#show>notesWithOrders` | certain | `app/Http/Controllers/OrderController.php:21` |
| `controller_action:App\Http\Controllers\OrderController@show\|calls\|service:App\Services\OrderStats#show>totals` | certain | `app/Http/Controllers/OrderController.php:22` |
| `controller_action:App\Http\Controllers\OrderNoteController@update\|calls\|service:App\Repositories\OrderNoteRepository#update>add` | certain | `app/Http/Controllers/OrderNoteController.php:22` |
| `controller_action:App\Http\Controllers\OrderNoteController@update\|calls\|service:App\Services\OrderStats#update>bump` | certain | `app/Http/Controllers/OrderNoteController.php:23` |
| `controller_action:App\Http\Controllers\OrderNoteController@destroy\|calls\|service:App\Repositories\OrderNoteRepository#destroy>purge` | certain | `app/Http/Controllers/OrderNoteController.php:31` |
| `controller_action:App\Http\Controllers\OrderNoteController@destroy\|calls\|service:App\Services\OrderNoteExports#destroy>run` | certain | `app/Http/Controllers/OrderNoteController.php:32` |

The controller also dispatches `event:App\Events\OrderNoteSaved` (`app/Http/Controllers/OrderNoteController.php:24`), which
`listener:App\Listeners\RecordOrderNote` handles, and `job:App\Jobs\PruneOrderNotesJob` (`app/Http/Controllers/OrderNoteController.php:33`). Both actors are read as they are today.

## Unresolved queries

All are in `service:App\Services\OrderNoteExports`, `from_method` `run`. Each gives no edge.

### `meta.unresolved_queries` of the actor

| key | operation | reason | why |
|---|---|---|---|
| `app/Services/OrderNoteExports.php:16` | select | variable | the table name is a parameter |
| `app/Services/OrderNoteExports.php:17` | select | config | the table name comes from `config()` |
| `app/Services/OrderNoteExports.php:18` | delete | property | the table name is `$this->table`, even with a literal default |
| `app/Services/OrderNoteExports.php:19` | select | expression | the table name is a method result (`getTable()`) |
| `app/Services/OrderNoteExports.php:20` | select | raw-sql | the SQL is a variable |
| `app/Services/OrderNoteExports.php:21` | select | raw-sql | the SQL is interpolated |
| `app/Services/OrderNoteExports.php:22` | select | raw-sql | a CTE is outside the grammar |

### `metadata.unresolved` (`kind: query`)

One entry per actor and reason.

| id | target value | evidence |
|---|---|---|
| `service:App\Services\OrderNoteExports` | config | `app/Services/OrderNoteExports.php:17` |
| `service:App\Services\OrderNoteExports` | expression | `app/Services/OrderNoteExports.php:19` |
| `service:App\Services\OrderNoteExports` | property | `app/Services/OrderNoteExports.php:18` |
| `service:App\Services\OrderNoteExports` | raw-sql | `app/Services/OrderNoteExports.php:20`, `app/Services/OrderNoteExports.php:21`, `app/Services/OrderNoteExports.php:22` |
| `service:App\Services\OrderNoteExports` | variable | `app/Services/OrderNoteExports.php:16` |

`target.by` is `table` for every entry.

## Must NOT be emitted

| What | Why |
|---|---|
| Any `reads` or `writes` edge from `service:App\Services\OrderNoteExports` | every query in it is unresolved or out of scope |
| Any edge or unresolved entry for the `alter table` statement (`app/Services/OrderNoteExports.php:23`) | DDL is out of scope |
| `table:order_exports`, or any edge or unresolved entry for `Schema::hasTable` (`app/Services/OrderNoteExports.php:24`) | `Schema::` belongs to the migration extractor |
| `table:recent` | it names a CTE, not a table |
| `table:order_notes as n`, `table:n`, `table:orders as o`, `table:o` | aliases are stripped |
| `table:order_stats` | the query is on the `reporting` connection |
| `reads` from `service:App\Repositories\OrderNoteRepository` with `from_method` `purge` (the builder is held at `app/Repositories/OrderNoteRepository.php:27`) | a builder kept in a variable is not a query; only the `delete()` that runs it is |
| A `writes` edge to a joined table or a subquery's table | a builder chain writes only its own `table()`, and hand-written SQL only what it inserts into, assigns or deletes |
| `meta.operation` `select` for `recentQuery` | the builder is returned, so the caller may write |
| An edge for `DB::transaction` itself, or for `DB::connection` | only the queries inside are read |
| A `service` node or `calls` edge for `Illuminate\Database\ConnectionInterface` | it is the connection, not a service of the app |

## Doctor and impact

These follow from the edges above; the pull request that changes each command asserts them.

- `table_without_migration` (`low`): `table:order_archive` only. `table:reporting.order_stats` is skipped
  because it names a connection.
- `table_without_model`: not reported for `order_notes`, `order_archive` or `reporting.order_stats`, which are
  used, only not through a model.
- `mapit:impact order_notes` reaches at least the "Save note" button on `orders.show`
  (`resources/views/orders/show.blade.php:6`), `POST /orders/{order}/notes` (`routes/web.php:8`), `job:App\Jobs\PruneOrderNotesJob` and
  `listener:App\Listeners\RecordOrderNote`. The report keeps one shortest chain per node (ADR 0033): the job is a step of the
  "Delete notes" chain; the listener is walked but not printed, because "Save note" also reaches the table directly,
  through the controller. Each step into a table has its `operation` and `role`; a method that reads and writes the
  table is shown writing it.
