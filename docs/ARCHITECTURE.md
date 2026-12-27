# Architecture

Mapit statically analyzes a Laravel app and builds a "living map":
UI element → route → controller → FormRequest → service → model → table,
plus events, jobs, policies and external calls. Output is a graph JSON and a
self-contained HTML viewer, written to `storage/mapit/` only.

## Pipeline

```
mapit:scan
  └─ Detect\StackDetector      composer.json / package.json → enabled extractors
  └─ Extractors\*              one per layer; pure: parsed files in → nodes/edges out
  └─ Resolve\Resolver          links names to nodes (route name → route → action)
  └─ Doctor\Doctor             reads the graph for likely mistakes → metadata.problems
  └─ Graph\Graph               pure data: Node, Edge, Evidence, Confidence
  └─ Output\JsonWriter / HtmlWriter   → storage/mapit/
```

There is no cache between runs yet: every scan parses the whole app
(`metadata.stats.files_from_cache` is always 0).

## Folders

| Path | Role |
|---|---|
| `src/Scanner.php` | The pipeline: detect → files → extractors → resolver |
| `src/Commands/` | `ScanCommand` (`php artisan mapit:scan [--json] [--output=] [--open] [--host=] [--scheme=] [--no-static-fallback]`), `DoctorCommand` (`php artisan mapit:doctor [--json] [--severity=]`), `ImpactCommand` (`php artisan mapit:impact {target} [--json] [--certain]`) |
| `src/Impact/` | The backwards walk: `TargetResolver`, `ImpactAnalyzer`, `ImpactReport`, `ImpactRules` (ADR 0033). A step into a table carries the query's `operation` and `role`, and a write is kept before a read (ADR 0038). An affected service method shows the pages that method renders (ADR 0037) |
| `src/Doctor/` | Problem checks over the resolved graph (ADR 0032) |
| `src/Graph/` | Graph value objects, no I/O |
| `src/Detect/` | Stack detection (`StackDetector`, `Stack`, `FrontendTool`) |
| `src/Support/` | Shared plumbing for extractors: `ProjectFiles`, `PhpParserFactory`, `ParsedFile` |
| `src/Extractors/` | One class per layer, implements `Extractor` |
| `src/Resolve/` | Cross-extractor name resolution |
| `src/Output/` | JSON + HTML writers |
| `resources/viewer/` | Viewer source (`template.html`, `viewer.css`, `viewer.js`, vendored Cytoscape.js), inlined into one HTML file |
| `tests/Fixtures/apps/` | Small fake Laravel apps used as extractor input |
| `tests/Fixtures/stacks/` | Manifest-only folders (`composer.json` / `composer.lock` / `package.json`) for stack detection tests |

## Graph data layer (`src/Graph`, `src/Output`)

Implements [graph-schema.md](graph-schema.md). No I/O except `JsonWriter`.

| Class | Role |
|---|---|
| `NodeType`, `EdgeType`, `Confidence` | Backed enums. `EdgeType::allowedFrom()/allowedTo()` encode the edge catalogue (schema section 8). |
| `Evidence` | `file`, `line`, `extractor`, `snippet` (normalised: one line, collapsed whitespace, max 120 chars). |
| `Node`, `Edge` | `final readonly` value objects. Constructors validate the schema invariants (id prefix equals type, `file`/`line` null together, at least one evidence, edge endpoints allowed by the catalogue). `mergeWith()` returns a new object. `Edge::id()` is derived (`from\|type\|to[#from_method>method]`), never stored. |
| `Precedence`, `Merge` | Extractor precedence and the shared merge rules (deep-merge `meta`, union and dedupe evidence). |
| `Graph` | The only mutable class. `addNode()` / `addEdge()` merge by canonical id as they go, so extractors never coordinate. `nodes()` / `edges()` come back sorted by id. |
| `Output\JsonWriter` | Deterministic JSON (sorted ids, evidence and object keys, 2-space indent, trailing newline), written atomically. |

How merging behaves:

- Class-keyed ids (`model`, `service`, `controller_action`, ...) match case-insensitively; the **defining** node's casing is kept (a node with a `file` beats a pure reference, ties go to extractor precedence).
- Same-id edges merge evidence, `meta` and confidence (`certain` wins). Two calls through different methods have different edge ids, so they stay two edges.
- Lists inside `meta` are merged as scalars (the winner's list is kept); only associative arrays are deep-merged.
- Resolving `route:?:name` placeholders belongs to the `Resolver`, not to `Graph`.

`tests/Unit/Output/JsonWriterTest.php` parses the example in section 12 of the schema doc and checks the writer reproduces it byte for byte, so the doc and the code cannot drift apart.

## Extractor foundation (`src/Detect`, `src/Support`, `src/Extractors`)

What every extractor is built on. All of it is read-only and static: it opens
files, it never boots or executes the scanned app. See
[ADR 0005](decisions/0005-extractor-foundation.md).

| Class | Role |
|---|---|
| `Detect\StackDetector` | `detect($root): Stack`. Reads `composer.json`, `composer.lock` and `package.json` only. Missing or malformed files count as empty, so detection never throws. |
| `Detect\Stack` | `final readonly`: `laravelVersion` (exact from the lock, else the constraint), `laravelMajor` (lowest major of the constraint), `hasLivewire`, `hasFilament`, `hasInertia`, `hasVue`, `hasReact`, `frontendTool` (`FrontendTool`: `vite` > `mix` > `webpack` > `none`). |
| `Support\ProjectFiles` | `ProjectFiles::for($root)`. `routes()`, `app()`, `migrations()` (`*.php`), `views()` (`*.blade.php` and `*.php`) with `viewNames()` (dotted name to file, `.blade.php` before `.php` as in Laravel's finder), `all()`; plus `read()` / `path()` that refuse to leave the root. Relative `/` paths, sorted bytewise, listed once and cached. Skips `vendor`, `node_modules`, `storage`, `.git` at any depth; never follows symlinks. `stmts()` parses a file and shares the AST across extractors, keeping at most `AST_CACHE` (64) files. |
| `Support\PhpParserFactory` | One shared `nikic/php-parser` instance. `parse($code): ParsedFile` runs `NameResolver`, so every name is fully qualified and class-likes carry `namespacedName` (the spelling in the source stays in the `originalName` attribute). Syntax errors are collected, not thrown: a file yields its errors plus the recovered AST. |
| `Extractors\Extractor` | The contract: `supports(Stack): bool` and `extract(ProjectFiles, Graph): void`. Extractors read only through `ProjectFiles`, write only through `Graph::addNode()` / `addEdge()`, and never call each other. |

`tests/ArchTest.php` enforces that classes in `Extractors` implement `Extractor` and that
`Detect` / `Support` use no Laravel facades or contracts.

## Filament adapter (`src/Extractors/FilamentExtractor.php`, `src/Filament`)

Runs when `filament/filament` 3 or later is required (ADR 0024).

| Class | Role |
|---|---|
| `Filament\PanelReader` | Panels from each `PanelProvider::panel()` chain, with discovered resources and pages. |
| `Filament\ResourceReader` | Model, slug, `getPages()`, `canX()` overrides. |
| `Filament\SchemaReader` | Fields, columns, filters and actions, following the app's own helpers. |
| `Livewire\ComponentRegistry` | Component name to class, and class to the views it renders (ADR 0039). `BladeExtractor` turns them into `includes` edges; `Resolver` reports the names with no class. |
| `Livewire\ComponentViews` | Which components render each view; `BladeExtractor` draws `triggers` edges from it and `LivewireExtractor` follows the methods. |
| `Extractors\LivewireExtractor` | Runs after Filament in a Livewire app: defines the methods views call with `wire:` and follows them. |
| `Livewire\ComponentActions` | Turns a component method or closure into a followed `controller_action`; not Filament-specific. |

## Inertia adapter (`src/Extractors/InertiaExtractor.php`, `src/Inertia`)

Runs when `inertiajs/inertia-laravel` is required (ADR 0025). The server side only: the
route and controller extractors emit `page:inertia::<Name>` and the `renders` edge, and this
extractor runs after them to define each page at its component file.

| Class | Role |
|---|---|
| `Support\Translations` | The text behind a translation key, read from `lang/`, `resources/lang/` and client locale JSON (ADR 0029). |
| `Resolve\LabelTranslator` | Gives a `ui_element` the text of its translation key (any key of a Blade translation call, plural form picked, both keys of a ternary), flags a dotted key with no text, or names code it cannot evaluate by kind and place; returns a new graph (ADR 0029, 0035). |
| `Support\PluralForm` | The form of `{1} a|[2,*] b` or `a|b` that `trans_choice` would pick, following Laravel's `MessageSelector`. |
| `Resolve\RouteAliases` | Finds an app's alias map (a literal array of short names to route names in `app/`) so the Resolver can link a script route name that is not a suffix of the route's own (ADR 0028). |
| `Inertia\PageResolver` | Component name to file: the app's resolver in `resources/js/app.*`, else `resources/js/Pages/`. |
| `Inertia\Scan\JsLexer`, `ScriptScanner`, `ScriptCall` | A small JavaScript lexer and, over it, the `router` / `Inertia` / `$inertia` / `useForm` calls of a script: method, URL (`literal`, `pattern` or `dynamic`), `only`, line and the function each is in. |
| `Inertia\Scan\MarkupScanner`, `VueReader`, `ClientElement` | The elements of a template and, for Vue, the links, forms, buttons and plain `<a>` anchors that visit a URL, with their `v-if` conditions (ADR 0026). An anchor follows its href unless a click handler cancels it; a followed handler's visit replaces it (ADR 0027, amendment). All three readers share this. |
| `Inertia\Scan\JsxScanner`, `ReactReader` | The same for `.jsx` / `.tsx`: tags and their `{...}` attributes read from text, `{cond && (` and `{cond ? (` as conditions, `onClick` / `onSubmit` handlers followed into the script, and verbs taken out of `useForm()` (`const { post } = useForm()`). |
| `Inertia\Scan\SvelteReader` | The same for `.svelte` (Svelte 4 and 5): the markup without its script block, `on:click` / `onclick` handlers, `<a use:inertia>`, `{#if}` / `{:else if}` / `{:else}` blocks as conditions, and the `$form` store. |
| `Inertia\RoutePattern` | Matches `/orders/{}/invoice` against route URIs; an edge only when exactly one fits. A relative target is resolved against the routes that serve the page first: a literal by the Resolver, a pattern by the extractor (ADR 0034, amendment). |
| `Inertia\AliasMap` | `@/` and friends, from `vite.config.*` and `tsconfig.json` / `jsconfig.json`; also resolves relative imports. |
| `Inertia\PropReader` | Literal prop keys and their `defer` / `optional` / `lazy` / `always` / `merge` flags. |
| `Inertia\SharedProps` | The keys `HandleInertiaRequests::share()` returns. |
| `Support\ProjectFiles::frontend()` | Lists `resources/js/**`; not part of `all()`, so `files_scanned` does not count it. |

The stack gate is `Stack::hasInertiaServer`; `ControllerExtractor` keeps it from `supports()`
and hands it to `ChainWalker` / `MethodAnalyzer`, so `Inertia::render()` is not read in an
app without the package.

## Route extractor (`src/Extractors/RouteExtractor.php`, `src/Routes`)

Emits `route`, `controller_action` and `middleware` nodes and `handled_by` /
`protected_by` edges. See [ADR 0006](decisions/0006-route-sources.md).

| Class | Role |
|---|---|
| `Extractors\RouteExtractor` | Picks the source (booted router when given a `RuntimeRouteReader`, else static; falls back to static on any error) and writes the graph. `RouteExtractor::forApplication($app)` builds the runtime variant. |
| `Routes\StaticRouteReader` | AST fallback: `withRouting()` entry files and its `then:` / `using:` closures, the route calls of a registered `RouteServiceProvider` (which replace the `routes/web.php` convention), `Route::` chains, groups, `resource` / `resources` / `singleton`, `view`, `redirect`, `require`d route files. Skips what it cannot read. A domain or prefix that is not a literal is kept (`env(KEY)`, `config(key)`, `?`; the segment `{config(key)}`, `{env(KEY)}` or `{?}`), never dropped (ADR 0034). |
| `Routes\RuntimeRouteReader` | Reads `Router::getRoutes()` plus Reflection for action locations; keeps vendor routes with `meta.vendor` / `meta.package`; takes definition lines from the static match. By id first, refused when both routes are named and the names differ. Else a fallback match, which also gives the static spelling of an `env()` domain or an unreadable prefix: the methods, name, action (same controller method, closure file and line, or view, page, destination), domain and URI must fit, a route under an unreadable prefix must be named, and exactly one booted route may fit the static route (one to one). Otherwise the booted route stays as the router reports it. The vendor flag is set from the booted action unless the id matched. |
| `Routes\RouteOrigins`, `Routes\TracingRouteCollection` | Where each route was registered (ADR 0042, layer 1). In a console run of `mapit:scan`, `mapit:doctor` or `mapit:impact` only, the provider swaps Laravel's `RouteCollection` for one that records a backtrace in `add()`; `RouteOrigins` applies the frame rule. `RuntimeRouteReader` writes the origin on each route, gives a route the static reader did not find its registration site as `file` / `line`, and counts `untraced` for `metadata.route_origins`. It marks a booted route with no static match `dynamic` (layer 2), and `RouteOrigins::sites()` groups those by the site they count at for `metadata.route_sites`. |
| `Routes\RouteSiteFinder`, `Routes\RouteSites`, `Routes\RouteSiteReport` | The places that generate routes, by AST only (ADR 0042, layer 3), in static and runtime scans. `StaticRouteReader` gives the finder every scope it walks; the finder adds the service providers' methods and finds loops, dynamic calls, `require`s, route macros, attributes and Folio without changing which routes are read. `RouteSites` classifies what a loop goes over (pure). `Routes\FrameworkNames` says which resolved class names are the framework's (the router, `DB`, `File`, ...), for the finder and for `StaticRouteReader`. After every extractor, `RouteSiteReport` gives a model site its table and writes `generated_from` and `feeds_routes`. |
| `Routes\HostRunner`, `Routes\HostRoutes` | `mapit:scan --host` (ADR 0042): `HostRunner` boots the app in a child process (`--internal-host-run`, with `resources/host-prepend.php` prepended) and reads its routes; `HostRoutes` holds them and `RuntimeRouteReader` appends those with a new id, marked `read_with_host`. |
| `Routes\ClassLocator` | FQCN and method to declaring file and line via the app's PSR-4 map, following `extends`. |
| `Routes\StaticFallback` | The static fallback of a runtime scan (ADR 0042, amendment): after `RuntimeRouteReader` has read the router and merged the `--host` runs, a route file whose routes are all absent from the runtime set (by file or registration site, then by name or action for a booted route that matched no id) is read from the code and its routes are added, `inferred`, marked `not_registered_at_runtime`; a runtime route is never replaced. `--no-static-fallback` switches it off; `ScanCommand` reads the report into `metadata.route_fallback`. |
| `Support\ConditionKind`, `Routes\RouteVariants` | A condition around a route call or file is recorded, never evaluated (ADR 0034, amendment): `StaticRouteReader` keeps a stack of conditions in the walk context and writes `condition`, `branch`, `condition_site`, `condition_kind` on the route; `ConditionKind` classifies by syntax (a helper function followed one level); `RouteVariants` marks routes that are one definition (same file, line, registering call and name) and the `Resolver` splits a name over the nodes it marked with the same `variant_of`: one rule for nodes and edges. |
| `RouteDefinition`, `RouteAction`, `MiddlewareUse` | Plain values shared by both readers. A class-only action that is a Livewire component is a `component` action: the route renders its page (ADR 0023). |

`tests/Support/ExpectedGraph.php` parses a fixture's `EXPECTED.md` and prints a
missing/extra diff; `shop` and `routing` fixtures are scored with it.

`Middleware\MiddlewareRegistry` (ADR 0014) resolves aliases and groups from
`bootstrap/app.php` or `app/Http/Kernel.php`; `RouteExtractor` puts the class,
source and group members on the `middleware` nodes.

`Middleware\AccessRules` (ADR 0015) reads what each middleware demands (login,
roles, permissions, abilities) into route `meta.access`.

## Controller extractor (`src/Extractors/ControllerExtractor.php`, `src/Controllers`)

Reads each routed action's body and follows the services it calls, up to
`MAX_DEPTH = 3`. An injected invokable called as `$action(...)` is a call to its `__invoke`. See [ADR 0007](decisions/0007-controller-extractor.md).

| Class | Role |
|---|---|
| `Extractors\ControllerExtractor` | Gets actions from `Routes\RouteSource`, walks services level by level and writes the graph. |
| `Controllers\MethodAnalyzer` | One method or closure body in, `Finding`s out. |
| `Controllers\ClassKinds` | What a class is, and which policy a model has. |
| `Controllers\Implementations` | Which app classes can answer a call on an interface: provider bindings, else `implements` (ADR 0022). |
| `Controllers\DbQueries` | What query builder method names do, and how a table name is read (ADR 0038). |
| `Controllers\RawSql` | Pure: the tables and operation of a hand-written SQL statement, by a strict grammar, or null when it cannot be read (ADR 0038). |
| `Controllers\EloquentMethods` | Read and write method names. |

### Views turned into strings (`Controllers\MethodAnalyzer`, ADR 0037)

A `renders` edge says `meta.fragment` when the view becomes a string in the expression that names it. Two things
decide it: the methods called on the view (`render()`, `toHtml()`, `renderSections()`, `fragment()`, `fragments()`,
with `with…()` and `nest()` in between), else the code around the expression (a `(string)` cast or a
concatenation, also through a ternary or `??`). Nothing is followed through a variable. `view()->first([...])` gives
an `inferred` edge for each listed view that `ProjectFiles::viewNames()` has. One edge stands for every render of a
view by one method, so after the walk `fragment`, `blade_fragment` and `via: view()->first` are kept only where all
of them agree. It is read in every body the analyzer walks. `ChainWalker` writes the edge from a controller action
or from a service (then with `from_method`, so agreement and the edge are per method), and drops it for a job,
listener, mailable, notification or command.

### Queries that bypass models (`Controllers\DbQueries`, `Controllers\RawSql`)

A query on the `DB` facade (or the global `DB` alias) or on an injected connection gives a `reads` / `writes` edge
from the actor straight to `table:<name>` (`table:<connection>.<name>` after `DB::connection('name')`), with
`meta.operation`, `via`, `table_via` and `role`. It is read in every body `MethodAnalyzer` walks, so route closures,
services, jobs, listeners and Livewire and Filament actions get it too. See
[ADR 0038](decisions/0038-db-query-tracking.md) for what each method means and what is not read, and
[graph-schema.md](graph-schema.md#queries-that-bypass-models-adr-0038) for the shapes.

| Step | What happens |
|---|---|
| Builder | `MethodAnalyzer` follows a chain from `table()` or `query()` to the call that runs it, which `DbQueries` classifies. A builder held in a local keeps its table. One that is returned is an `inferred` read with operation `unknown`. Joins, `from()` and inner queries are kept with the outer query and become edges when it runs or is returned. |
| Table name | A literal, or a class constant of the app. Anything else makes a `Finding` flagged `unresolved` with a reason (`variable`, `property`, `config`, `expression`), and so does a connection name that is not a literal. |
| Raw SQL | `DB::select()`, `insert()`, `statement()` and the rest of that family. `RawSql` reads a plain literal holding one statement and gives each table its own operation and role. It returns null, never part of a statement, for anything outside its grammar: reason `raw-sql`. |
| Unresolved | `ChainWalker` writes the flagged findings on the actor as `meta.unresolved_queries` (one per line); `Resolver` lists them in `metadata.unresolved` as `kind: query`, one entry per actor and reason. |
| Doctor | `UnresolvedReferences` words each entry by its reason (`low`), `TablesWithoutModels` is silent for a queried table and `TablesWithoutMigrations` reports one no migration creates (see [Doctor](#doctor-srcdoctor-commandsdoctorcommand)). |
| Impact | The walk already follows `reads` / `writes`. `ImpactReport` adds `operation` and `role` to a step into a table. |
| Viewer | See [Viewer](#viewer-srcoutputhtmlwriterphp-resourcesviewer). |

### External APIs (`src/Externals`, `Controllers\ExternalTargets`, `Resolve\ExternalUsage`)

`MethodAnalyzer` recognises `Http` requests, Guzzle clients, the SDKs in `Externals\SdkRegistry`
and `Storage` disks whose driver is `s3` (`Externals\ServiceConfig`, which parses config files and
never reads `env()`). `ExternalTargets` turns a URL expression into a host, service or key. After
linking, `ExternalUsage` writes on each node who reaches it (ADR 0021).

## FormRequest extractor (`src/Extractors/FormRequestExtractor.php`)

Defines the `form_request` nodes the controller extractor only references: fields,
rules and the `authorize()` outcome in `meta`, no edges. See
[ADR 0008](decisions/0008-form-request-extractor.md).

## Model extractor (`src/Extractors/ModelExtractor.php`)

Defines the `model` nodes: table, `fillable` / `guarded` / `casts` in `meta`, a
`maps_to_table` edge and one `relates_to` edge per relation method. A subclass of
`DatabaseNotification` is a model on table `notifications`. See
[ADR 0009](decisions/0009-model-extractor.md).

## Migration extractor (`src/Extractors/MigrationExtractor.php`)

Replays migrations in filename order into `table` nodes (columns, foreign keys) and
`references` edges. See [ADR 0010](decisions/0010-migration-extractor.md).

## Policy extractor (`src/Extractors/PolicyExtractor.php`, `src/Policies`)

Policy nodes with their abilities and a `governs` edge to the model (ADR 0016).
`Policies\PolicyRegistry` holds the explicit registrations, shared with `ClassKinds`.

## Background work (`Event`, `Job`, `Notification`, `Command`, `Schedule` extractors)

See [ADR 0019](decisions/0019-events-jobs-notifications-scheduler.md).

| Class | Role |
|---|---|
| `Extractors\EventExtractor` | Events and listeners from `$listen`, `Event::listen()` and type-hint discovery. |
| `Extractors\JobExtractor` | Jobs and what `handle()` does. |
| `Extractors\NotificationExtractor` | Notifications with channels, and mailables. |
| `Extractors\CommandExtractor` | Artisan commands (classes and `Artisan::command()` closures) and what they do; the unreadable names (ADR 0038, amendment). |
| `Extractors\ScheduleExtractor` | The `scheduler` root, `schedules` edges, and `command` nodes for scheduled commands, the framework's included. |
| `Support\ArtisanCommands` | Which classes are commands and the name each is run by; shared by the two extractors above. |
| `Controllers\ChainWalker` | Writes an entry point's findings and follows services; shared with `ControllerExtractor`. |
| `Controllers\ViewHelpers` | The app's own functions that wrap `view()`: a call with a literal name is a `renders` edge with `via: helper:<function>` (ADR 0037). |
| `Controllers\QueueMeta` | `queued`, `queue`, `connection`. |

## Docs reference export (`bin/docs-reference.php`)

`composer docs:reference` writes `docs/reference/*.json` (node types, edge types,
confidence, CLI, schema version) for the docs site. A test and CI keep the committed
files current ([ADR 0020](decisions/0020-docs-reference-export.md)).

## Known issues

Gaps found by running on real apps, kept for P12 / v0.2: [known-issues.md](known-issues.md).

## Fixtures and ground truth (`tests/Fixtures/apps/`)

Each fixture is a small fake Laravel app (plain files, no `vendor/`) used only as
extractor input. Next to it, `EXPECTED.md` lists every node and edge a perfect
scan must produce, plus a "must NOT be emitted" list. It is the accuracy contract:
extractor tests compare their output to it by id and confidence. See
[ADR 0004](decisions/0004-fixture-ground-truth.md).

| Fixture | Covers |
|---|---|
| `shop` | Every node and edge type of schema v1, all `certain`: named/grouped/resource/invokable/closure/api routes, FormRequest, service with event + job + HTTP call, policy via `authorize()` and `@can`, model relations, migrations with foreign keys, Blade `@extends`/`@include`/links/forms. |
| `events` | Listener registration styles, queued work, notifications, mail and every schedule location. |
| `controllers` | Controller layer: injection styles, depth limit and cycle, instance writes, registered policy, dynamic code that must be skipped, `inferred` edges. |
| `requests` | Form requests: rule formats, partial rules, every `authorize()` outcome, an abstract base class. |
| `models` | Table naming, pivots, inherited and trait relations, twin relations, polymorphic and through relations, non-literal values. |
| `migrations` | Later table changes, renames and drops, filename order across folders, foreign key styles, a named connection. |
| `queries` | Database queries that bypass models (ADR 0038): the facade, an injected connection, the query builder, raw SQL, and the queries whose table cannot be read. |
| `commands` | Artisan commands: each way to name one, scheduled or not, closures, a base class, and unreadable names (no `EXPECTED.md`; the test states what it expects). |

Guards: `pint.json` excludes `tests/Fixtures` (formatting would shift lines),
`composer.json` keeps the fixtures out of the classmap, and
`tests/Unit/Fixtures/ShopFixtureTest.php` checks the fixture parses and that every
`file:line` in `EXPECTED.md` points at a real line.

## Rules every edge follows

- Carries **evidence**: file, line, extractor name.
- Carries **confidence**: `certain` (explicit in code) or `inferred`.
- Patterns that cannot be resolved statically become `inferred` edges or are skipped — never silent guesses.

Node and edge types are listed in `CLAUDE.md`; the JSON format, ID rules and
merge rules are specified in [graph-schema.md](graph-schema.md)
([ADR 0002](decisions/0002-graph-schema.md)).

## Constraints

- Zero-config: no config file, no annotations, no changes to user code.
- Static analysis only: never boots HTTP, never hits the DB, never runs user
  code paths. Reading `route:list --json` is the one allowed exception.
  See [ADR 0001](decisions/0001-static-analysis-first.md).
- Supports PHP 8.3+, Laravel 11–13.

## Blade extractor (`src/Extractors/BladeExtractor.php`, `src/Blade`)

Reads views as text; nothing is compiled or rendered. See
[ADR 0012](decisions/0012-blade-extractor.md).

| Class | Job |
|---|---|
| `Blade\BladeSource` | Blanks comments and PHP in place (`code`; also Blade's `@@name` escapes); offset to line. `labelCode` is the same with the escapes kept, because a label shows them. |
| `Blade\BladeTokenizer` | Tags with attributes and directives with balanced arguments. |
| `Blade\ViewScanner` | Tracks the open form, link, guard blocks and sections; collects elements and includes. Forms become elements at the end of the view, when every `form=` button is known; a `<button>` left to a script is method `JS` (ADR 0039). A `@component` also records its slot names, literal data keys and whether it is in a loop. |
| `Blade\ClassComponents` | `<x-name>` to its class and what `render()` returns. |
| `Blade\RouteHelpers` | The app's own functions that wrap `route()`: a call with a literal name is the route name the function builds, `inferred`, `via: helper:<function>`. Reads them with `Support\AppFunctions` and `Support\NameWrapperReader` (ADR 0037). |
| `Support\StaticFiles` | Tells a link to a file in `public/` from a link to a route: a known extension, `storage/` / `build/` / `vendor/`, or a file that exists. `TargetParser` gives it the target kind `asset`; the Resolver drops its edge unless a route has the URI (ADR 0041). |
| `Blade\TargetParser`, `LabelResolver` | What an `href` / `action` points at; what a person calls the element. `LabelResolver` reads each `{{ }}`, `{!! !!}`, `@lang` and `@choice` with php-parser into a `Label` (text plus `label_*` meta) through `TranslationCall` (ADR 0035). An escape (`@@lang('k')`, `@{{ x }}`) is shown as Blade prints it and gets `label_literal`, which `LabelTranslator` skips. |
| `Extractors\BladeExtractor` | Assigns ids and writes the graph. |

## Resolver, scanner and command (`src/Resolve`, `src/Scanner.php`)

See [ADR 0011](decisions/0011-resolver-and-scanner.md).

| Class | Role |
|---|---|
| `Scanner` | Detects the stack, runs the extractors that support it (Route, Controller, FormRequest, Model, Migration, Blade, Policy, Event, Job, Notification, Command, Schedule, in that order), then the resolver. Returns the graph and metadata; writes nothing. `forApplication()` reads the booted router, `staticOnly()` reads files only. |
| `Resolve\RouteMatcher` | Which route a method, URI and host reach (ADR 0034). The Resolver, Inertia pattern links and `Route::redirect()` share it. |
| `Resolve\PageBases` | The routes that serve a page (`renders`, `handled_by`, `includes`): a link on it takes their domains and resolves a relative href against each (ADR 0034). Also finds `<base href>`. |
| `Support\RelativeUrl` | A relative reference against a path, as a browser resolves it. Pure. |
| `Resolve\Resolver` | Builds a new graph. Rewrites `route:?:` placeholders by route name, else by method and URI through `RouteMatcher`, one edge at a time and on the domains and bases of its page (`PageBases`); locates `page` nodes in `resources/views` (`.blade.php`, then `.php`); moves a class reference to the node that defines the class; removes edges with a missing endpoint. What it cannot link goes to `metadata.unresolved`. |
| `Commands\ScanCommand` | Writes `storage/mapit/graph.json` (or `--output`), adds a `*` `.gitignore` to the default folder, and prints nodes per type, edges per type with certain/inferred counts, and the time taken. `--json` prints the stats as JSON instead. A directory or unwritable `--output` ends in one error line and a failure exit code. |

## Doctor (`src/Doctor`, `Commands\DoctorCommand`)

See [ADR 0032](decisions/0032-doctor.md). `Scanner` runs `Doctor` after the resolver and stores the
result in `metadata.problems`, so the viewer and `mapit:doctor` show the same list.

| Class | Role |
|---|---|
| `Doctor\Doctor` | Runs every check, sorts the problems (severity, code, file, line). Never changes the graph. |
| `Doctor\GraphIndex` | The graph with edges indexed in and out, `metadata.unresolved`, the `ProjectFiles`, `metadata.route_sites` and whether the routes were cached. |
| `Doctor\GeneratedNames` | What `BrokenLinks` and `UnresolvedReferences` say about a route name with no route when the routes are cached or the app generates them (ADR 0042). The resolver marks the name `may_be_generated` with the site `RouteSiteReport::generating()` picks. |
| `Doctor\UnregisteredNames` | What the same two checks say about a name that shares a prefix with a route file the runtime scan did not register (ADR 0042). `StaticFallback` lists those files, also when it is off; the resolver marks the name `group_not_registered` when such a file is closer to it than any registered route, else only notes the file. The viewer words the same sentences. |
| `Doctor\FrameworkTables` | The framework and package tables an app has without a model or a migration of its own. |
| `Doctor\Checks\*` | One class per problem `code`: `BrokenLinks` (high), `MissingCsrf`, `MissingAuth`, `ModelsWithoutMigrations`, `UnresolvedReferences` (medium or low), `OrphanedRoutes`, `UnroutedActions`, `TablesWithoutModels` (low: not a table a query reads or writes), `TablesWithoutMigrations` (low, ADR 0038: a `certain` query builder or raw SQL edge to a table no app or package migration creates or names; silent with a schema dump), `RouteConditionsConflict` (low: reads `meta.condition_conflict` of the route nodes, one problem per cause, and in runtime mode only a route the router did not register), `ConditionalRouteFiles` (medium, runtime mode only: re-reads the files with `StaticRouteReader` and compares the conditions that load each route file with the routes the router registered; needs `GraphIndex::scanMode`). `UnroutedActions` reads `app/Http/Controllers` itself, since the graph holds routed actions only. |
| `Commands\DoctorCommand` | Scans, prints each problem with its place and fix, writes nothing. Exit 1 when any problem is high, 2 for a bad `--severity`. |

`tests/EndToEnd/ShopAccuracyTest.php` scores a whole scan of `shop` against `EXPECTED.md`
and keeps [accuracy.md](accuracy.md) current. `tests/EndToEnd/MultiDomainAccuracyTest.php` scores the route and link
layer of `multi-domain` (domains, a URL prefix, relative and full-URL links) the same way, and asserts the
fixture's "must not be emitted" list; its table is in `accuracy.md` too.
`tests/EndToEnd/UiLegacyAccuracyTest.php` does the same for the UI layer of `ui-legacy` (legacy `@component`,
embedded and full-page Livewire components, script buttons, translated labels): the `page` and `ui_element` nodes and
the `includes`, `triggers` and `navigates_to` edges are scored in `accuracy.md`; `submits_to`, each edge's confidence
and `via`, labels, the `unresolved` entries and the "must not be emitted" list are asserted in the test. The `legacy_includes`
table of that `EXPECTED.md` is merged into `includes` for scoring.

## Viewer (`src/Output/HtmlWriter.php`, `resources/viewer`)

`Blade\RoleDirectives` turns Spatie's Blade conditions into `meta.access` (ADR 0018).
"View as" (ADR 0017) dims what a role cannot reach, from certain rules and edges only.

See [ADR 0013](decisions/0013-html-viewer.md). There is no build step: at scan
time `HtmlWriter` inlines the style, Cytoscape, the layout, the script and the graph JSON
into `template.html` and writes `index.html` next to `graph.json`
(`Output\AtomicFile`). `--open` hands it to `Support\BrowserOpener`.

A neighborhood with fewer than 20 drawn nodes is laid out in columns that follow the chain (`layout.js`, run as
`layeredPositions`), a larger one by force; the `Layers` button switches by hand
([ADR 0043](decisions/0043-layered-neighborhood.md)). Trace and impact use `breadthfirst`.

A `reads` / `writes` edge from a query (ADR 0038) carries its operation in its label (`writes · upsert`, plus `join`
or `subquery`) and is drawn in the table colour: solid for the query builder, dotted for raw SQL, and dashed like any
other when `inferred`. Query edges that look alike between two nodes are drawn as one line that lists what they do. A node with `meta.unresolved_queries` lists those lines with the reason of each.

Route origins (ADR 0042) are read from the graph only: a route's detail names the line that registered it, the count
and `kind` of its site in `metadata.route_sites`, and whether the code reader missed it; a table with `meta.feeds_routes`
lists those lines; and the tree has a closed group of `dynamic` routes by registration site. A graph without these keys
shows none of it.

A **Problems** tab next to Map lists `metadata.problems` with severity toggles, a text filter, editor
links and "Show on map". `#problems` in the address opens it; it is hidden for graphs written before it.

**What depends on this?** lists, for the selected node, the affected pages, elements, routes and
background tasks with the chain to each, and draws them. It is the same walk as `mapit:impact`,
from the rules `HtmlWriter` embeds ([ADR 0033](decisions/0033-impact.md)).

`viewer.js` has one trace engine, following [graph-schema.md](graph-schema.md)
section 9, used by both the tree and the Trace button. The centre graph shows the
neighborhood of the selection (depth 1–4), or the traced chain. Middleware is a
badge on what it protects unless a middleware node is selected. Script elements (`meta.handler: script`) with no
`navigates_to` or `submits_to` edge are left out until the **Script buttons** box is ticked; they are dropped, not skipped over like a hidden
node type, so their guards do not move onto the page (the impact list keeps them). An `includes` edge with
`meta.directive: livewire` reads "embeds" and badges its view `‹Livewire›`. An Inertia page carries a `‹Vue 3›` / `‹React›` / `‹Svelte›` badge (plus `layout` or `component` for the nodes ADR 0027 adds). Above 40 direct
neighbors the selection is listed (by node type and route prefix) instead of drawn,
and busy nodes further out are not fanned out.
