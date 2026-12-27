# Graph schema (v1)

The graph is the single contract between the extractors, the resolver, the JSON
writer and the viewer. This document is the source of truth for its shape. The
reasoning behind the main choices is in
[ADR 0002](decisions/0002-graph-schema.md).

- **Schema version:** `1`
- **Output:** `storage/mapit/graph.json`
- Everything is deterministic except `metadata.scanned_at` (see [Determinism](#determinism)).

## 1. Top level

```json
{
  "schema_version": 1,
  "metadata": { "...": "see 2" },
  "nodes": [],
  "edges": []
}
```

## 2. Metadata

| Field | Type | Notes |
|---|---|---|
| `app_name` | string | From `config('app.name')`, falling back to the folder name. |
| `laravel_version` | string | From `composer.lock` (static; the app is never booted). |
| `php_version` | string | PHP version Mapit ran on. |
| `mapit_version` | string | Version of this package. Not the same as `schema_version`. |
| `scanned_at` | string | ISO-8601 UTC. The only non-deterministic field. |
| `extractors` | string[] | Extractors that ran, sorted. |
| `scan_mode` | string | Where routes came from: `runtime` (the booted router) or `static` (`routes/*.php` only, so package routes are missing). |
| `fallback_reason` | string | Only when `scan_mode` is `static`: why the router was not used. |
| `route_fallback` | object | Only when a runtime scan read a route file from the code because the router did not register it (ADR 0042, amendment): `files` and `routes` added. Absent when nothing was added or with `--no-static-fallback`. |
| `route_origins` | object | How registration sites were traced, `{mode, untraced}` (ADR 0042): see "Route origins". Absent from a runtime scan that traced nothing and found no route cache. |
| `route_sites` | object[] | The places that generate routes, and in a runtime scan the lines that registered the `dynamic` routes (ADR 0042). Absent when there is none. See "Route origins". |
| `scan_host` | object | Only after `mapit:scan --host` read at least one host: `hosts` (those read, in the order given) and `scheme` (ADR 0042). |
| `stats` | object | `nodes`, `edges`, `nodes_by_type`, `edges_by_type`, `inferred_edges`, `files_scanned`, `files_from_cache`, `duration_ms`. |
| `unresolved` | object[] | What the resolver could not link, sorted by `kind` then `id`: `kind` (`placeholder`, `missing_view`, `dangling_edge`; `livewire` is planned, ADR 0039; `query`, ADR 0038; `command`, ADR 0038 amendment), `id` (node id, or the id of the removed edge; for a command, `command:?:<class>` or `command:?:closure@<file>:<line>`, which is no node), `missing` (the absent endpoint, dangling edges only), `target` (what was looked for, placeholders and missing views: `by` is `name`, `uri`, `action` or `view` (`table` for a `query` entry; `command` for a command, with the class or closure as `value`), with `value` and, for a route, `method`), `evidence` (`file:line` strings). |
| `problems` | object[] | What `mapit:doctor` reports (ADR 0032), most severe first: `code` (`broken_link`, `missing_csrf`, `missing_auth`, `orphaned_route`, `route_file_not_loaded_at_runtime`, `route_conditions_conflict`, `unrouted_action`, `model_without_migration`, `table_without_model`, `table_without_migration`, `unresolved`), `severity` (`high`, `medium`, `low`), `message`, `fix`, and when known `file`, `line` (relative, 1-based) and `node` (the node it is about). |

Metadata never contains absolute paths (they would leak the user's home folder).

## 3. Node

| Field | Type | Notes |
|---|---|---|
| `id` | string | Stable and deterministic, see [section 6](#6-node-ids). Opaque: never parse it, read `type` and `meta`. |
| `type` | string | One of the node types below. Always equal to the id prefix. |
| `label` | string | Human readable. For a `ui_element`, its visible text. |
| `file` | string or null | Path relative to the app root, `/` separators. Where the node is **defined**. `null` for vendor/framework nodes and unresolved ones. |
| `line` | int or null | 1-based. `null` exactly when `file` is `null`. |
| `meta` | object | Type-specific details. May be `{}`. Unknown keys must be ignored by consumers. A `route` or `controller_action` registered by a package has `meta.vendor: true` and `meta.package` (`<vendor>/<package>`); it has no `file`/`line` and must not be analysed further. A `Route::view` route has `meta.view`; a `Route::redirect` route has `meta.redirect` and `meta.status`. |
| `confidence` | `certain` or `inferred` | See [section 5](#5-confidence). |
| `evidence` | Evidence[] | Every place an extractor identified this node (at least one). |

Node types: `page`, `ui_element`, `route`, `controller_action`, `form_request`,
`service`, `model`, `table`, `event`, `listener`, `job`, `notification`,
`mailable`, `command`, `scheduler`, `policy`, `middleware`, `external_api`,
`panel`, `resource`.

`service` and `model` nodes are **class-level**. Which method a call goes to is
recorded on the edge (see [section 9](#9-tracing-method-aware)).
`controller_action` nodes are method-level (`Class@method`).

**`middleware` meta** (absent when nothing registers the name):

| Key | Notes |
|---|---|
| `class` | FQCN behind the alias. `file`/`line` are set when the app declares it. |
| `via` | `registered` (by the app), `framework` (a Laravel default) or `fqcn` (used by class name). |
| `group` | The group's name, on group nodes. |
| `members` | Of a group, in order: `{middleware, parameters}`. |
| `partial` | `true` when a member was not a literal and is missing. |

**`route` access meta** (absent when no middleware demands anything):

| Key | Notes |
|---|---|
| `access` | `{middleware, mode, roles, abilities, confidence, via, subject?, guard?}` per rule. `mode`: `auth`, `guest`, `can`, `role`, `permission`, `role_or_permission`. All rules apply; names within one are alternatives. |
| `roles`, `abilities` | Sorted names from the `certain` rules. |

A `protected_by` edge from a route carries `meta.roles`, `meta.abilities` and
`meta.access_via` for what that middleware demands.

**Background work meta** (ADR 0019):

| Node | Keys |
|---|---|
| `event` | `broadcasts: true` for `ShouldBroadcast`. |
| `listener`, `job`, `notification`, `mailable` | `queued: true` for `ShouldQueue`; `queue` and `connection` when literal. |
| `listener` | `closure: true` for a closure listener. |
| `notification` | `channels`: sorted literals and channel classes from `via()`; `channels_partial: true` when `via()` cannot be fully read. Absent without `via()`. |
| `command` | `class` when the app declares the command class; `closure: true` for an `Artisan::command()` closure. A command whose name is not written out has no node (`metadata.unresolved`, `kind: command`). |
| `scheduler` | `tasks`: `{target, frequency, file, line}` in file order. `target` is a node id, or `closure`, `exec`, `command`, `job` for what has no node. |

**Filament meta** (ADR 0024):

| Node | Keys |
|---|---|
| `panel` | `path`; `domain`, `default` and `features` (`login`, `registration`, …) when set. |
| `resource` | `slug`, `model`, `form_fields`, `infolist_entries`, `table_columns`, `filters`, `actions` (`{group, name, class}`), `permissions`: ability to `true`, `false` or `custom` for each overridden `canX()`. |
| `page` | `filament`: `kind` (`list`, `create`, `edit`, `view`, `manage`, `custom`) and `resource`. |
| `ui_element` | `filament_action` (class), `group`, `fields`. |
| `controller_action` | `filament_action` for an action's closure. |
| `route` | `allowed: false` when the resource refuses the page's ability. |

**`policy` meta:** `abilities` (`{name, file, line}`, sorted by name) and `before: true`
when a `before()` method can bypass them.

**Plain PHP view `page`:** `meta.plain_php: true` for a `.php` view (no `.blade.php`). It is not read as Blade, so it has no `contains` or `includes` edges.

**Blade form `ui_element`:** `meta.spoofed: true` when `@method` / `_method` set the verb;
`meta.csrf: false` when a form that is not `GET` has no `@csrf`, `_token` input or
`csrf_field()` / `csrf_token()` (absent otherwise).

**App view and route helpers (ADR 0037):** a global function in a file of `composer.json` `autoload.files` that ends in `view()` or
`route()` and builds the name from its first parameter (`return view('panel.' . $name)`, `Route::has($n) ? route($n, ...) : ''`) is
followed for a call with one string literal. A `renders` edge from a controller gets `meta.via: helper:<function>` and is `certain` only
for a wrapper that is one `return view('<literal>' . $name, ...)`, else `inferred`. A link or form whose `href` / `action` is
`{{ shopRoute('orders.update', $order) }}` gets the route name the function builds (`panel.orders.update`) as its target, an edge with
`meta.via: helper:<function>` (and `meta.ternary: true` inside a ternary, `meta.guarded: true` when the function checks `Route::has()`), `inferred`, and `meta.params` from the argument the function
hands to `route()`. The `ui_element` id has that name as its target. `mapit:doctor` does not report `broken_link` for a `guarded` edge (the function gives an empty link for a missing route); for an unguarded one (the function calls `route()` directly, which throws) it does.

Two cases are told apart when a wrapper link has no route (ADR 0037):

| Case | Where | What |
|---|---|---|
| The name was computed, no route with that name was read | `metadata.unresolved[].target.reason` | `computed_no_route`, only when every reference to the name came from an app wrapper. Absent when a literal `route()` or another reference also uses the name, or when `may_be_generated` or `group_not_registered` replaces it. The placeholder node has no `reason`. |
| The name could not be linked | `meta.target_via` (`helper:<function>`) and `meta.target_reason` of the `ui_element`, which has a dynamic target and no edge | `non_literal_argument` (a variable or a built string), `no_argument`, `prefix_unreadable` (the function has the shape of a wrapper but something before the name is not a literal), `strip_leaves_space` (the name already has the prefix and the wrapper's strip step puts a space in it: the name is computable, but no route has a name with a space, so the link is dead in the app; the element also has `meta.target_name` (the name as built), `target_call`, `target_wrapper_at` (`file:line` of the wrapper) and, for a wrapper that checks `Route::has()`, `target_guarded: true`; `mapit:doctor` reports it as `broken_link`, `high` unguarded and `medium` guarded) |

A function that is not a wrapper gives neither (the call is a dynamic target, as before).

**Blade `ui_element` label meta (ADR 0035):** when the whole visible text of an element is one translation
call (`__`, `trans`, `trans_choice`, `Lang::get`, `Lang::choice`, `@lang`, `@choice`) with a string
literal key, the label is the text Laravel would print for the key and the key moves to `meta.label_key`. The text is looked up where
Laravel looks: the app's `lang/` (or `resources/lang/`) files, then the framework's own `en` lines; a client's locale JSON is not used.
All of these keys are additive and absent when they do not apply.

| Key | Notes |
|---|---|
| `label_call` | The call as written: `__`, `trans`, `trans_choice`, `Lang::get`, `Lang::choice`, `@lang` or `@choice`. |
| `label_key` | The key (a dotted key or a JSON key), written when the files give it text. For a ternary label, both keys joined by ` / `. |
| `label_key_missing` | `true` when the key looks like a dotted key (`orders.nothing`) and no file Laravel reads has it. The label stays the key, which is what Laravel prints. A sentence with no JSON entry is its own text and is not flagged. |
| `label_params` | The names of the replacements (`['name']`), never their values. `:placeholders` stay in the label as written. |
| `label_plural`, `label_count` | `trans_choice` / `@choice` / `Lang::choice`: `label_plural: true`, and the literal count when the call has one (the form Laravel would pick is shown and `:count` is filled in; with no literal count the last form is shown with `:count` kept). |
| `label_html` | `true` for `{!! !!}`, `@lang` and `@choice`, which print the translation's HTML: the label is its text, tags removed and entities decoded. `{{ }}` escapes, so its label is the translation as written. |
| `label_variants`, `label_keys` | `{{ $x ? __('a') : __('b') }}`: both texts joined by ` / `; `label_keys` lists the two keys, and `label_call` is the first branch's. |
| `label_literal` | `true` when the label holds text Blade prints as written: `@@lang('k')` shows as `@lang('k')`, `@{{ x }}` as `{{ x }}`, `@{!! x !!}` as `{!! x !!}`. It is not read as a call or as code, so it is never translated or turned into "text built in code". |
| `label_expr` | As before: the source of a label that is code (any other expression). |

**`ui_element` and `includes` access:** `meta.access` lists the Spatie Blade
conditions around the element or include, in the route shape plus `match`
(`any` or `all`) and `negated: true`. An `includes` edge has it only when every
include of that view on the page has the same conditions.

**`form_request` meta** (from the class declaration):

| Key | Notes |
|---|---|
| `fields` | Field names in source order. |
| `rules` | Field to list of rule strings; `?` is a rule that cannot be read statically. |
| `rules_partial` | `true`, present only when some rules could not be read. |
| `authorize` | `result`: `true`, `false`, `policy`, `default` or `unknown`. With `policy`: `ability`, and `subject` (FQCN, `route:<param>` or `?`) when one is passed. |

**`model` meta:**

| Key | Notes |
|---|---|
| `table`, `table_resolved_by` | Table name and `property` or `convention`. Absent when the app computes it. |
| `fillable`, `guarded`, `casts` | Present when declared. `<key>_partial: true` when not fully literal. |
| `morph_to` | Names of `morphTo` relations (they have no single target, so no edge). |

**`table` meta:**

| Key | Notes |
|---|---|
| `columns` | Ordered list of `name`, `type` (the Blueprint method), `nullable`, and `default`, `unique`, `primary` when set. A computed default is `?`. |
| `columns_partial` | `true`, present only when a column name could not be read. |
| `foreign_keys` | List of `column`, `references` (`table.column`), `on_delete` when set. |

## 4. Edge and evidence

| Field | Type | Notes |
|---|---|---|
| `id` | string | See [section 7](#7-edge-ids). |
| `from`, `to` | string | Node ids. Both must exist in `nodes` (unresolved targets become placeholder nodes). |
| `type` | string | One of the edge types in [section 8](#8-edge-catalogue). |
| `confidence` | `certain` or `inferred` | |
| `evidence` | Evidence[] | At least one. |
| `meta` | object | Common keys: `method`, `from_method`, `via`, `parameters`, `position`. |

**Evidence** (identical on nodes and edges):

| Field | Type | Notes |
|---|---|---|
| `file` | string | Relative to the app root. |
| `line` | int | 1-based. |
| `extractor` | string | Short class name, e.g. `RouteExtractor`. |
| `snippet` | string | The source line, trimmed, whitespace collapsed, at most 120 characters, single line. |

## 5. Confidence

- `certain`: explicit in code, or following from Laravel's fixed rules
  (model → table naming, event listener discovery by type-hint). Edges that rely
  on such a rule carry `meta.via` (`"convention"`, `"type-hint"`, …) so the viewer can
  say why.
- `inferred`: a heuristic, unresolved dynamic code, or anything an AI proposed.
  Never silently promoted to `certain`.

## 6. Node IDs

Format: `<type>:<key>`. The prefix is the node type exactly.

| Type | Key | Example |
|---|---|---|
| `page` | Dotted view name. Package views keep `::`. A class component's inline template is `component::<tag name>`, a full-page Livewire component (Filament pages included) is `livewire::<FQCN>`, an Inertia page is `inertia::<Name>` (see below). | `page:checkout`, `page:mail::invoice`, `page:component::forms.search` |
| `ui_element` | `<view>:<kind>:<METHOD>:<target>`. `kind` is `link`, `form`, `button` or `livewire` (planned, ADR 0037: `script` and `table`). `target` is the route name if static, else the literal URI (for a script button, method `JS`, see below). A repeat of the same key in one view gets `~2`, `~3`, … in document order (a button that joined a form with `form=` is numbered after the others, ADR 0039). | `ui_element:checkout:button:POST:orders.store` |
| `route` | `<METHODS>:<domain?><uri>`. Methods upper-case, sorted, joined with `\|`. `HEAD` is dropped when `GET` is present. The URI starts with `/` (or follows the domain), has no trailing slash (except `/`), and keeps `{param}` as written. A domain that is not a literal is written as the source says it (see "Domains, prefixes and relative links"). | `route:POST:/orders`, `route:GET\|POST:/login` |
| `controller_action` | `<FQCN>@<method>`. Invokable controllers use `@__invoke`. Closures use `closure@<file>:<line>`. | `controller_action:App\Http\Controllers\OrderController@store` |
| `form_request`, `service`, `model`, `event`, `listener`, `job`, `notification`, `mailable`, `policy` | FQCN, no leading `\`. A closure listener is `closure@<file>:<line>`. | `model:App\Models\Order` |
| `command` | The artisan name, without arguments. | `command:orders:prune` |
| `scheduler` | Always `schedule`: one root. | `scheduler:schedule` |
| `panel` | The panel's `id()`. | `panel:admin` |
| `resource` | FQCN. | `resource:App\Filament\Resources\Posts\PostResource` |
| `table` | Table name. `<connection>.<table>` only for a non-default connection. | `table:orders` |
| `middleware` | The registered alias, else the FQCN. Parameters are stripped (`can:update,post` → `middleware:can`, parameters go on the edge). Groups are `group:<name>`. | `middleware:auth` |
| `external_api` | Host when static. `service:<name>` for a known SDK, an S3 disk (`service:aws-s3`) or `config('services.<name>.…')`. Else `config:<key>` or `env:<KEY>`. An edge whose target comes from a config or env key is `inferred`. | `external_api:api.stripe.com`, `external_api:service:stripe` |

Rules for all IDs:

1. IDs contain no line numbers. The exceptions are closure actions and closure listeners, which have no other name.
2. A ui_element's key is built from the **view name**, not the file path, so moving a file keeps the ID.
3. FQCNs keep the casing of their declaration. They are compared case-insensitively (as PHP does), and the declared casing wins when merging.
4. If a ui_element's target cannot be read statically (a dynamic `{{ $url }}`), the target is `?` (`ui_element:checkout:link:GET:?`) and no navigation edge is emitted. Never invent a target.
5. **Unresolved references.** An extractor that only knows a name (a Blade file knows `route('orders.store')`, not the method and URI) emits the id `route:?:orders.store`. The resolver rewrites it to the real id. If nothing matches, it stays as a placeholder (see merging). A name submitted with `PUT`, `PATCH` or `DELETE` is `route:?:<METHOD>:<name>`, so routes sharing a name can be told apart. A literal URI is `route:?:<uri>` (`route:?:<METHOD>:<uri>` when not GET) and `action()` is `route:?:action:<FQCN>@<method>`.
6. A `livewire` ui_element's method is `POST` and its target is the component method (`ui_element:posts:livewire:POST:save`).

### External API meta

An `external_api` node has `used_by` (ids of the entry points that reach it: actions, jobs,
listeners, commands), `call_sites` (distinct lines that call it) and, when `config/services.php` has the
service, `config_keys` (names only) and `host` (only from a plain string). A `requests_external`
edge may carry `http_method`, `url` (a literal), `config_key`, `disk` or `via: sdk`.
`env()` values are never read.

### Livewire pages

A route whose action is a Livewire component has no `controller_action`: it
`renders` `page:livewire::<FQCN>`, defined at the class (`meta.livewire`, `meta.class`;
`meta.vendor` and `meta.package` and no file for a package's component). `livewire`
is a reserved view namespace, like `component`.

### Plain anchors in client components (ADR 0027, amendment)

A plain `<a>` in a Vue, React or Svelte component with a path is a `ui_element` of kind `link`, numbered after the
other elements of its component, so no existing id changes. An external, `mailto:`, `#` or `javascript:` href with no
visit in its handler is no element. An anchor whose click is cancelled has no edge to its href: the visit its handler
makes replaces it.

| Meta | Notes |
|---|---|
| `handler` | `script`: the anchor has a click handler that neither cancels the click nor is followed; its edge is `inferred` |

### Script buttons (ADR 0039)

A `<button>` that no form or Livewire handles is a `ui_element` of kind `button` and method `JS`. Its target is the
`#id` of the modal it opens, else its own literal `#id`, else `?`: `ui_element:orders.show:button:JS:#notesModal`,
`...:JS:?~2`. It has no `navigates_to` or `submits_to`.

| Meta | Notes |
|---|---|
| `handler` | `script` |
| `opens` | `#modalId`, when the button toggles a modal with a literal target |
| `data` | sorted names of its `data-*` attributes, never their values |

A submit button or input outside any `<form>` with `form="x"` joins the form with that `id` in the same view. A form
with no submit button inside stays a `form` element, labelled by the joined button; otherwise each joined button is one
more `button` element, and its `~N` is numbered after the others.

### Legacy components (ADR 0039 plan)

`@component('view')` and `@componentFirst([...])` are `includes` edges with that `directive`. `@componentFirst` names
only the views that exist, each `inferred`. `@component(Foo::class, …)` is a class component: the edge goes to what
`render()` returns and has `component` (FQCN), as for `<x-foo>`.

| `includes` meta | Notes |
|---|---|
| `passes` | sorted slot names (`@slot`) and literal string keys of the data array |
| `in_loop` | `true`: the component is used inside `@foreach`, `@forelse` (not its `@empty` branch), `@for` or `@while` |

Each is written only when every use of the edge agrees, so an edge that an `@include` or `<x-…>` also uses has neither.

### Livewire embeds (ADR 0039)

In an app that requires `livewire/livewire`, `@livewire(…)` and `<livewire:…>` are `includes` edges to the views the
component renders, and a full-page component's `page:livewire::<FQCN>` includes its view the same way. With several
views, or a class found only under the other default namespace, the edge is `inferred`. Filament components are left
out. Additive; `schema_version` stays 1.

| Where | Meta |
|---|---|
| `includes` edge of an embed or a full-page component | `directive: livewire`, `component` (FQCN), `name` (when one was written), `via` (`class`, `registered`, `namespace`, `legacy-namespace`). `name` and `via` only when every use of the edge agrees |
| `metadata.unresolved[]` | `kind: livewire`, `id: livewire:<name as written>`, `target` `{by: livewire, value, reason}` with `reason` `dynamic` or `no-class` |

#### `wire:click` and `wire:submit`

In a view that components render, the element has a `triggers` edge to `controller_action:<FQCN>@<method>` for each of
them that declares the method public (itself, an app parent or an app trait). `certain` when one component renders the
view, `inferred` when several do. The method is followed like a controller's.

| Where | Meta |
|---|---|
| `ui_element` with a magic action (`$set`, `$toggle`, `$parent.save`, ...) | `livewire.magic: true`, no edge |
| `ui_element` whose method name is built at run time (`wire:click="save{{ $x }}"`) | `livewire.computed: true`, no edge |
| `metadata.unresolved[]` | `kind: livewire`, `id: livewire:<view>@<method>`, `target.reason: no-method`: no component that renders the view declares it public |

### Inertia pages

`Inertia::render('Orders/Index')`, `inertia('Orders/Index')` and `Route::inertia($uri, 'Orders/Index')`
`renders` `page:inertia::Orders/Index`. The name is kept as written, `/` included. `inertia`
is a reserved view namespace. The page is defined at its component file, line 1 (no file when
the component does not exist: `meta.missing_component`).

| Where | Meta |
|---|---|
| `page` | `component`, `client` (`vue3`, `vue2`, `react`, `svelte`), `file_via` (`resolver` or `convention`), `props` (sorted keys), `prop_flags` (key to `deferred`, `optional`, `lazy`, `always`, `merge`, `deep_merge`, `scroll`), `props_complete` |
| `renders` edge | `via` (`Inertia::render`, `inertia()`, `Route::inertia`), and the `props`, `prop_flags`, `props_complete` of that call |
| `middleware` node of `Inertia\Middleware` | `inertia: true`, `shared_props` (dotted paths, three levels) |
| `page` node of a `.vue` file | `scan` (`php`): how its elements were read |
| `ui_element` node of an Inertia page | `page`, `client`, `kind` (`link`, `button`, `form`), `method`, `target`, `target_kind` (`literal`, `pattern`, `dynamic`), `visible_if` (the `v-if` conditions above it, joined by `&&`). Id: `ui_element:inertia::<Name>:<kind>:<METHOD>:<target>`, `~2`, `~3` for repeats. |
| `navigates_to` / `submits_to` edge of such an element | `only` (partial reload keys); `via: url-pattern` and `inferred` when a URL with holes matched exactly one route; `via: shared-prop` on its `authorized_by` |
| `route` node of `Route::inertia` | `inertia` (the component name) |

### Inline component pages

A class component whose `render()` returns a template instead of a view name
(`Blade::render()`, a heredoc or a string with markup) has no view file. Its
template is still a page: id `page:component::<name>`, where `<name>` is the tag
without `x-` (`<x-forms.search>` gives `forms.search`). `file` is the class file
and `line` is where the template starts, not 1. Elements and includes inside it
work as in any view. `component` is a reserved view namespace here.

### Domains, prefixes and relative links

Specified by [ADR 0034](decisions/0034-domains-and-relative-links.md). All keys are optional and
added, so `schema_version` stays 1.

**Matching a URL to a route.** A route with no domain answers on any host. A route with a domain is a
candidate only when the host fits it (the same literal, or a `{param}` pattern); an `env()` or `config()`
domain fits no literal host. A `{param}` segment matches a `{param}` segment of any name; among routes of
one domain, those written with the same names as the URL are preferred. The host is known
for a full URL and for a `Route::redirect()` inside a domain group. When it is unknown, a lone route with a
domain gives an `inferred` edge (`via: any-domain`), and several candidates of which any has a domain give
none. When it is known and a route with a domain fits beside another route, both edges are `inferred` (up to
three). The host of a root path on a page is the domain of each route that serves the page (the routes that
render it, or a page that includes it, at most three levels up); the link is `certain` only when all of them
give the same routes. A redirect inside a `{param}` domain also reaches the routes of the literal domains it covers,
`inferred`. A full URL is a link inside the app when its host is `APP_URL`'s or fits a route domain (a
pattern needs two literal labels, or ends in `.localhost` or `.test`). A `ui_element` that only a route
domain makes one is numbered after the other elements of its view, so their ids do not change (a button
that joined a form with `form=` comes after these, ADR 0039). When the
branches of a ternary name one path on different hosts, or as a root and a relative link, the edge has no
`href` and its host is unknown.

A route whose domain is not a literal has it in its id as the source says it: `env(KEY)`,
`config(key)`, else `?` (`route:GET:env(REPORTS_DOMAIN)/reports`), in static and in runtime mode.

A group prefix that is not a literal is never dropped: its place in the URI is a segment that says where
it came from. `config('key')` gives `{config(key)}`, `env('KEY')` gives `{env(KEY)}` (a plain call with a
literal key), and any other expression gives `{?}`:
`route:GET:/{config(admin.prefix)}/settings`, `route:GET:/{locale}/{env(SHOP_PREFIX)}/cart`,
`route:GET:/{?}/offers`. Such a segment stands for any number of segments, none included, and has
parentheses or a `?`, so it is never a route parameter. The same id is used in runtime mode when the static
reader found the route, so it does not depend on the machine. Two routes with the same tail and the same
source (or two `{?}`) share one id; the graph then keeps the `name` and other meta of only one of them. In
runtime mode a route the static reader could not read keeps the URI the router reports.

| Where | Meta |
|---|---|
| `route` node | `not_registered_at_runtime` (`true`: the route was read from the code in a runtime scan whose router did not register its file; the node and the edges that end at it are `inferred`), `not_registered_reason` (`condition`, or `unknown` when the reader found no condition; the condition meta below says which) |
| `route` node | `read_with_host` (the `--host` whose run alone loaded the route, ADR 0042) |
| `route` node | `condition` (the `if`, `elseif`, ternary or loop condition the route was read under, as written; an `else`, and the chain a variable held before an `if` assigned it again, is `! (cond)`; nested ones joined with ` && `, three at most); `branch` (`if`, `elseif`, `else`, `loop`, `after-if`, `after-loop`); `condition_site` (`{file, line}` of the outermost `if`; for a route file that loads under a condition, that `if`); `condition_kind` (`request_host`, `console`, `env_config`, `other`, by syntax only); `condition_conflict` (`{condition, site: {file, line}, negation, negation_site: {file, line}}`: two of the conditions the route was read under ask the same thing, one of them the negation of the other, each with the line of its `if`; set only for a condition that gives the same answer each time it is read, never for a route whose chain was made in a `switch` or `try` block, a booted runtime route or a vendor route; Mapit keeps the route). Absent on a route read in the plain context. Mapit records a condition and never evaluates it (ADR 0034, amendment) |
| `route` node | `variants` (how many routes are one definition: the same file, line, registering call and name), `variant_of` (the id of the one read first); only when there are two or more |
| `navigates_to` / `submits_to` edge | `variants` (a route name that reaches variants of one definition: how many; the edges stay `inferred`) |
| `route` node | `domain_source` (`literal`, `env:<KEY>`, `config:<key>`, `expression`); `prefix_source` (same values, only when a prefix was not a literal); `domain_params` (names in a wildcard domain, `['tenant']`); `uri_unreadable: true` when a prefix could not be read (the route is not matched by URI) |
| `navigates_to` / `submits_to` edge from a `ui_element` (and `href` from a `Route::redirect()` to a full URL) | `href` (as written, only when it differs from the target URI); `relative: true`; `base_route` (id of the route that rendered the page, used as the base); `via`: `relative`, `domain-match`, `any-domain` or `assumed-root` |
| placeholder `route:?:` node | `domain` and `base` (the URI of the base route; `/` for a relative link on a page no route renders) when known |
| `ui_element` node of a link to a static file (ADR 0041) | `target_kind: asset`; `path` (the URL path as written, `/files/a.pdf`; also for a form or button); `file` (`public/<path>`, only when the file exists). The id is unchanged (`...:link:GET:/files/a.pdf`). |
| `navigates_to` edge of such a link | `asset: true`. The resolver keeps the edge only when a route has the URI; otherwise it removes the edge and its `route:?:` placeholder and adds no `unresolved` entry. |
| `metadata.unresolved[].target` | `domain`, `base`, `relative` and `path` (the path that was asked, when it is not `value`: a relative link resolved against its base), next to `by`, `value` and `method`; each only when every link left unresolved agrees on it; an assumed-root link has `base: /`; `several_bases: true` when the links left unresolved were asked against different bases and so asked different paths (then there is no `base` and no `path`); `reason` (`computed_no_route`) for a name an app wrapper built |

A route that `withRouting(then:)`, `withRouting(using:)` or a `RouteServiceProvider` registers is a `route`
node like any other. Its `file` and `line` are where the route is written: a route file, or `bootstrap/app.php`
when it is written inside the callback. The `protected_by` edge of a group that such a callback or provider
applies has the `->middleware(...)` call as evidence and is `certain`; only the `web` and `api` groups assumed by
the `routes/web.php` and `routes/api.php` convention are `inferred` (ADR 0034). No key is added.

One route can be read twice with different ids (a group held in a variable that a condition assigns again). A
link by route name that matches up to three such nodes of one definition (same file, line, registering call and name) has one
`navigates_to` edge to each, `inferred`, with `meta.resolved_by: name`.

A relative link does not change the `ui_element` id or the placeholder id: `href="contact-us"` keeps
`ui_element:v2.products:link:GET:/contact-us` and `route:?:/contact-us`. Its edge is resolved by the
page it is on, so one element in a layout can have one edge per base. A relative `Route::redirect()`
destination is resolved against the redirect's own route, with the same `href`, `relative` and `base_route`
on its edge (`via` stays `redirect`). A page no route renders gives `via: assumed-root`, `inferred`. A route
under an unreadable prefix gives no base. `unresolved[].target.reason` is `base-tag` when a `<base href>`
in the document leaves the link unresolved.

A relative target in a Vue, React or Svelte component is resolved the same way (ADR 0034, amendment). Through
`<Link>`, `<Form>` or `use:inertia={{ href }}` on a nested page its edge is `inferred` unless the href starts with `./`
and has no `..`: some Inertia versions send a bare `settings` elsewhere. A relative pattern (`` `orders/${id}` ``)
keeps `via: url-pattern` and adds `href`, `relative` and `base_route` (`via: assumed-root` and no `base_route` when no
route is known for the page).

### Route origins (ADR 0042)

The keys of the route origins work, all optional and added, so `schema_version` stays 1. **Written today:**
`registered_at`, `registered_via`, `registered_in_vendor`, `registered_package`, `registered_by`, `dynamic`,
`generated_from`, `feeds_routes`, `metadata.route_origins`, `metadata.route_sites` and the `may_be_generated`
and `group_not_registered` reasons.

| Where | Key | Notes |
|---|---|---|
| `route` node | `registered_at` | `{file, line}` of the call that registered the route, outside the framework and Mapit; for a route written in a macro's body, the line that calls the macro (a route in a closure passed to the macro keeps its own line). Runtime mode. For a route the static reader did not find, without `vendor` and not registered in a package, it is also the node's `file` and `line` |
| `route` node | `registered_via` | up to three further app frames as `{file, line}`, nearest first |
| `route` node | `registered_in_vendor` | `true` when `registered_at` is in a package, `false` when it is in the app |
| `route` node | `registered_package` | `<vendor>/<package>` of a `registered_at` in a package. Not `package`, which comes with `vendor` and names the package that **handles** the route. A route registered in a package has no `file` / `line` |
| `route` node | `registered_by` | `framework`: no frame outside the framework before the entry script; there is no `registered_at` |
| `route` node | `dynamic` | `true`: a booted route the static reader did not find (by id or by the fallback match), unless a package or the framework registered it. It does not say the route is generated. A route with no origin is not marked when a package or the framework handles it. Never on a route the static fallback added |
| `route` node | `generated_from` | `{kind: database, table}` for a `dynamic` route counted at a site that reads a table |
| `table` node | `feeds_routes` | the `file:line` of each site that registers routes from the table, sorted. No node is added for it: a table nothing else puts on the map has none |
| `metadata` | `route_origins` | `{mode, untraced}`; `mode`: `traced`, `cached` (routes are cached, nothing traced) or `static`; `untraced`: booted routes with no origin. Absent when nothing traced and nothing is cached |
| `metadata` | `route_sites` | registration sites that generate routes, one object each, as below |
| `metadata.unresolved[].target` | `reason`, `site` | `reason: may_be_generated` for a route name, written out, that no route has, when a `route_sites` entry has a `kind`; `site` is `{file, line, kind}` of the first such entry. It replaces `computed_no_route`. Not for a name built at run time, a name some route has (with another method, or several routes), or a script's name that route names end with |
| `metadata.unresolved[].target` | `reason`, `route_file`, `condition`, `site`, `computed` | `reason: group_not_registered`: runtime scans only, a name as above without `may_be_generated`, where a route file the run registered nothing from is strictly closer to it than every route the booted router holds (not those the static fallback added). Closeness is the number of leading dot-separated segments of the missing name, its last one left out, that a route name shares; a file that holds the very name is closer than any registered route. With or without the static fallback. `route_file` is that file (the one holding the name, else the closest one). `condition` (as written) and `site` `{file, line, kind}` of the `if` are present together, and only when one condition guards the file. `computed: true` when an app wrapper built the name; this reason replaces `computed_no_route` |
| `metadata.unresolved[].target` | `unregistered` | `{route_file, computed, condition, site}`, each as above: an unregistered route file shares at least one segment with the name but does not decide the reason, because the name is `may_be_generated` (the entry's own `site` stays the generating one) or because a registered route is as close or closer (no new `reason`; `computed_no_route` stays). The severity does not change |

A `route_sites` entry has `file`, `line` (the registering call: `Route::...`, a macro call or a `require`) and:

| Key | Notes |
|---|---|
| `routes` | runtime mode: how many `dynamic` routes came from the site, by `registered_at`, then `registered_via`; `0` for a classified site that gave none. Absent in static mode and when nothing was traced. Entries are ordered by it, most first, then by `file` and `line` |
| `kind` | `database`, `config`, `array`, `files`, `data_file`, `package`, `macro`, `attributes`, `folio` or `unknown`; absent for a runtime site the static reader did not classify |
| `guard` | the conditions and `try` around the site, as written, outermost first |
| `model`, `table` | `database`: the model's FQCN (when a model is read) and the table |
| `key` | `config`: the key |
| `count` | `array`: the number of items |
| `pattern` | `files`: the pattern as written |
| `path` | `data_file`: the path as written |
| `provider` | `package`: the provider's class |
| `macro`, `defined_at` | `macro`: its name and the `{file, line}` of its definition |
| `classes` | `attributes`: the number of classes |
| `paths` | `folio`: the paths as written |

What `metadata.problems` says about such a name (`mapit:doctor`):

| Routes came from | `code` | `severity` | Says |
|---|---|---|---|
| the booted router | as without a site: `broken_link` for a link or form, `unresolved` for another reference | as without a site: `high` for a link or form, `medium` for another reference | the site named, and what it reads; for `database`, `config` and `data_file`, to check that the data exists in this environment |
| the code alone (a static scan, or the app could not boot) | `unresolved` | the lower of `medium` and what it is without a site: `medium` for a link, form or other reference; nothing is raised | that Mapit cannot check the name |
| Laravel's route cache (`route_origins.mode: cached`), with or without a site | unchanged (`broken_link` for a link or form) | unchanged | to run `php artisan route:clear` and scan again, instead of anything about a site |

A link through a wrapper that checks `Route::has()` renders empty and is not reported, with or without a site.

## 7. Edge IDs

```
<from>|<type>|<to>
<from>|<type>|<to>#<from_method>><method>      (when either is set)
```

`relates_to` instead ends in `#<meta.name>`, the relation method, because two
relations may join the same two models. `references` ends in `#<meta.column>` for
the same reason.

An absent side is empty (`#create>`). The ID is unique by construction, so two
calls between the same classes through different methods are two edges:
`OrderService::create → Order::create` and `OrderService::cancel → Order::update`.

Because node ids can contain `|` (multi-method routes), never split an edge id.
Use `from`, `to` and `type`.

## 8. Edge catalogue

| Edge | From | To | Meaning |
|---|---|---|---|
| `contains` | page | ui_element | The view contains the element. |
| `includes` | page | page | `@include`, `@includeIsolated`, `@extends`, `@component`, `@componentFirst`, `<x-…>`. `meta.directive` says which. |
| `renders` | controller_action, route, service | page | `view()`, `Route::view()` (`meta.via: Route::view`), a full-page component (`meta.via: livewire`), an app function that wraps `view()` (`meta.via: helper:<function>`, ADR 0037), `view()->first()` (`meta.via: view()->first`, `inferred`). `meta.fragment` when the view becomes a string (ADR 0037). From a service, `meta.from_method` is the method that renders (section 9), so two methods that render one view are two edges. A job, listener, mailable, notification or command has no `renders` edge of its own. |
| `navigates_to` | ui_element, controller_action, route | route | Link, `href`, `redirect()->route()`, and a `Route::redirect()` route pointing at its target (`meta.via: redirect`). From a link through an app function that wraps `route()`: `meta.via: helper:<function>`, always `inferred` (ADR 0037). |
| `submits_to` | ui_element | route | Form action. Through an app `route()` wrapper: `meta.via: helper:<function>`, `inferred`. |
| `handled_by` | route | controller_action | |
| `protected_by` | route, ui_element | middleware | From a route, `meta.position` keeps the order. From an element, `@auth` / `@guest`: `meta.via`, `meta.guard`, `meta.negated`. |
| `validated_by` | controller_action | form_request | |
| `authorized_by` | controller_action, route, ui_element | policy | `authorize()`, `can:`, `@can`. `meta.ability`. |
| `calls` | controller_action, service, listener, job, command | service | From an interface to a class that implements it: `meta.implementation: true`, `meta.via`: `binding`, `contextual-binding` or `implements` (ADR 0022). |
| `reads`, `writes` | controller_action, service, listener, job, command | model, table | |
| `relates_to` | model | model | `meta.relation` (`hasMany`, …), `meta.name`, `meta.foreign_key` (`via: convention` when not written in code), `meta.through`, `meta.pivot_table`. |
| `maps_to_table` | model | table | |
| `governs` | policy | model | `meta.via`: `registered` or `convention`. |
| `references` | table | table | A foreign key. `meta.column`, `meta.references`, `meta.on_delete`; `via: convention` for a bare `constrained()`. |
| `dispatches` | controller_action, service, listener, job, command, model | event, job, notification, mailable | For notifications and mail, `meta.via`: `notify`, `notification-facade`, `on-demand`, `mail-facade`. |
| `schedules` | scheduler | job, command | `meta.frequency`: the method name, `cron:<expression>`, or `?`. Jobs carry `meta.method: handle`. |
| `listens` | listener | event | `meta.method` is the handler (absent for a closure). `meta.via`: `registered`, `Event::listen`, `type-hint`. |
| `requests_external` | controller_action, service, listener, job, command | external_api | |

| `registers` | panel, resource | resource, page | A panel's resources and pages; a resource's pages. |
| `manages` | resource | model | `$model` (`meta.via: convention` when it is only implied by the name). |
| `triggers` | ui_element | controller_action; ui_element of kind `script` (planned, ADR 0037) | The code a Filament action or save form runs on the server; the component method a Livewire element runs (ADR 0039); planned: the request a script handler makes. |

From an actor, a `writes` edge with `meta.via: convention` is Filament's default save,
which no line of the app states. An `authorized_by` edge with `meta.via: filament` is
the policy check Filament makes for a page or built-in action.

An edge outside this table is a bug, not an extension: add it here first.

### Queries that bypass models (ADR 0038)

Specified by [ADR 0038](decisions/0038-db-query-tracking.md). A query through the `DB` facade, an injected
connection, the query builder or raw SQL is a `reads` or `writes` edge from the actor to the `table`. All of it is
additive, so `schema_version` stays 1.

**Built so far:** query builder calls (`via: query-builder`) on a literal table name or a class constant of the app,
raw SQL (`via: raw-sql`), the unresolved entries below, and what `mapit:doctor` and `mapit:impact` say about them.

Raw SQL is read only from a string literal that holds one simple statement (the grammar is in the ADR). Its `method` is
the called method (`select`, `statement`, ...), its `operation` is what the SQL does to that table, and `table_via`
is `literal`. One statement can write some tables and read others (`INSERT ... SELECT`, `UPDATE ... JOIN`,
`DELETE a FROM a JOIN b`): a written table has `role: target`; a read one is `join`, or `subquery` for the first table
of the `SELECT` that feeds an insert; a plain `SELECT` has `target` then `join`. A statement is never read in part. A statement that touches no rows (DDL, `set`, `select 1`) gives no edge and no entry.
Any other SQL that cannot be read has the reason `raw-sql` and the operation of the method (`unknown` for
`statement`, `unprepared` and `affectingStatement`).

| Edge meta | Values |
|---|---|
| `method` | the called method, as for models: the write method, else the first method called after `table()` (`join*` and `from` for a joined or subquery table, `table` when nothing else is called) |
| `operation` | `select`, `insert`, `update`, `upsert`, `delete`, `truncate`, or `unknown` |
| `via` | `query-builder` or `raw-sql` |
| `table_via` | `literal` or `constant` (a class constant of the app) |
| `role` | `target`, `join` (`join*`, `straightJoin*` included, or an outer `from()`) or `subquery` |

`operation: unknown` is only for a builder that is returned without being run: the edge is `reads` and `inferred`,
and **the caller may write with it**.

A query whose table cannot be read gives no edge. It is not a third confidence value:

| Where | What |
|---|---|
| actor node `meta.unresolved_queries` | map `"<file>:<line>"` to `{operation, reason, from_method}`; one query per line (a certain one first, then a write); no `from_method` for a closure |
| `metadata.unresolved` | `kind: query`, `id` the actor's id, `target: {by: "table", value: <reason>}`, `evidence`; one entry per actor and reason |

A connection name that cannot be read is recorded the same way, with the reason of the name. `reason` is `variable`, `property`, `config`, `expression` or `raw-sql`. The SQL text is never copied into `meta`.

### Rendered views and script requests (ADR 0037)

Specified by [ADR 0037](decisions/0037-rendered-fragments-and-script-requests.md). All of it is additive, so
`schema_version` stays 1. These keys are written:

| Where | Key | Notes |
|---|---|---|
| `renders` edge | `fragment` | `true`: the view is turned into a string in the same expression (`->render()`, `->toHtml()`, `->renderSections()`, `->fragment()`, `->fragments()`, `(string)`, concatenation). Not for `fragmentIf()` / `fragmentsIf()`. Only when every render the edge stands for is |
| `renders` edge | `blade_fragment` | the `@fragment` name of `->fragment('rows')`, when it is a literal. Only when every render the edge stands for names it |
| `renders` edge | `via` | `view()->first`: each existing view of a `view()->first([...])` or `View::first()` list, the edge `inferred`. Left out when the method also renders that view another way |
| `renders` edge from a `service` | `from_method` | the service method that renders. "Every render the edge stands for" above means every render by that method |

**Planned, not written yet:** the rest of this section, and the rows above marked as planned for it.

| Where | Key | Notes |
|---|---|---|
| `ui_element` of kind `script` | `client`, `target_kind`, `function`, `method_guessed` | a request in an inline script. `client`: `jquery`, `fetch`, `axios`, `datatables`; `target_kind`: `literal`, `pattern`, `asset`. Id `ui_element:<view>:script:<METHOD>:<target>` |
| | `target_reason` | no edge: `variable`, `route_with_suffix`, `template_literal`, `concatenation`, or `uri_matching_pending` (literal paths and patterns until they are matched) |
| | `purpose`, `server_side`, `legacy_api` | DataTables: `purpose: data` |
| `navigates_to` / `submits_to` from a `script` element | `via` | `script`, or the more precise `url-pattern`, `helper:<function>`, `relative` and the other ADR 0034 values |
| `ui_element` of kind `table` | | a `<table>` a DataTable loads; method `JS` |
| `triggers` edge to a `script` element | `event`, `selector`, `delegated`, `via`, `prevent_default`, `cross_view` | `via`: `handler`, `onclick`, `function:<name>`, `form-submit`, `datatables`. `certain` for `#id` and `onclick` in the same view; `inferred` for loose or delegated selectors and across views |
| `page` node | `script_handlers`, `datatables_unreadable` | counts by outcome |

Tracing, planned: a `renders` edge is followed into the view's `contains` and `includes` when it has `fragment`
without `blade_fragment`, or when the trace reached its route through a `script` element. Otherwise a rendered page
stays where the trace ends, as today.

## 9. Tracing (method-aware)

Following a chain from a button must not pull in unrelated calls from other
methods of the same class. Class-level nodes would otherwise mix them.

- `meta.method`: the method that is **called** on the target.
- `meta.from_method`: the method the call **starts from** in the source class.

Rule: when a trace arrives at a node through an edge, the *arrival method* is
that edge's `meta.method`. From that node it follows only outgoing edges whose
`from_method` equals the arrival method, plus edges with no `from_method` at all
(class-level facts such as `maps_to_table` and `relates_to`).

Details:

- A `controller_action` is already method-level, so its arrival method is its own
  `meta.method`.
- `listens` is stored listener → event but is followed **backwards** in a forward
  trace (an event reaches its listeners). The arrival method is the edge's
  `meta.method` (`handle`).
- A trace may visit the same class-level node again with a different arrival
  method. Visited-ness is tracked per (node, arrival method).

Example: `OrderService` has `create` and `cancel`. A trace that arrived through
`calls … method: "create"` follows `writes … from_method: "create"` and ignores
`writes … from_method: "cancel"`, so `cancel`'s writes never show up under the
checkout button.

Walking **backwards** (`mapit:impact`, ADR 0033) mirrors the rule: from a method of
a service, listener or job, only edges whose `meta.method` is that method (or is
unset) count, and the walk continues in the caller's `from_method`.

## 10. Merging

Extractors are independent. Each emits nodes and edges for what it sees. The
merger combines them **by id** before resolving references:

1. **Same id, different `type`** is a bug. Abort with an error naming both extractors.
2. **`file`, `line`, `label`:** taken from the extractor that *defines* the node
   (class declaration, route definition, view file, migration) over one that only
   references it. A pure reference has `file: null`. Ties go to extractor
   precedence: `Route > Controller > Model > Migration > FormRequest > Blade > Event`, then the rest alphabetically.
3. **`meta`:** deep merge. For a conflicting scalar the higher-precedence extractor wins.
4. **`evidence`:** union, deduplicated on `(file, line, extractor)`, then sorted.
5. **`confidence`:** `certain` if any contributor says `certain`.
6. **Edges** merge the same way, keyed by edge id (their `meta` follows rule 3).
7. **Resolve.** Unresolved ids (`route:?:orders.store`) are rewritten to the real
   node and their edges re-keyed, then merged again by rules 4–6.
8. **Placeholders.** A reference that is still unresolved after resolving keeps a
   node with `meta.unresolved: true`, `file: null`, `confidence: inferred`; edges
   pointing to it are `inferred`.

In the example below:

- `model:App\Models\Order` is defined by `ModelExtractor` (the class) and only
  referenced by `ServiceExtractor` (`Order::create`). `file`/`line` come from the class;
  both pieces of evidence are kept.
- `route:POST:/orders` is defined by `RouteExtractor`. `BladeExtractor` only knew
  the name `orders.store` (`route:?:orders.store`); after resolving, its evidence
  (the `<form>` line) is merged in.
- `table:orders` is defined by `MigrationExtractor` and also reached by
  `ModelExtractor` through the naming convention.

## 11. Determinism

Same code, same Mapit version → byte-identical JSON, except `scanned_at`
(and `duration_ms` in stats).

- `nodes` and `edges` sorted by `id`, bytewise (`strcmp`).
- `evidence` sorted by `(file, line, extractor)`.
- Object keys sorted alphabetically (`meta` included).
- Pretty-printed, 2 spaces, unescaped slashes and unicode, trailing newline.
- Paths relative to the app root, `/` separators on every OS.

## 12. Example

The chain: button **Confirm order** in `resources/views/checkout.blade.php`
→ `POST /orders` (`orders.store`, middleware `auth`, `verified`)
→ `OrderController@store` → `StoreOrderRequest` → `OrderService::create`
→ `Order::create` → table `orders`, plus `event(OrderPlaced)` → `SendInvoiceListener`.
It also shows the page, its layout, and the controller that renders it.

```json
{
  "edges": [
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ControllerExtractor",
          "file": "app/Http/Controllers/CheckoutController.php",
          "line": 12,
          "snippet": "return view('checkout');"
        }
      ],
      "from": "controller_action:App\\Http\\Controllers\\CheckoutController@show",
      "id": "controller_action:App\\Http\\Controllers\\CheckoutController@show|renders|page:checkout",
      "meta": {},
      "to": "page:checkout",
      "type": "renders"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ControllerExtractor",
          "file": "app/Http/Controllers/OrderController.php",
          "line": 26,
          "snippet": "$order = $orders->create($request->validated());"
        }
      ],
      "from": "controller_action:App\\Http\\Controllers\\OrderController@store",
      "id": "controller_action:App\\Http\\Controllers\\OrderController@store|calls|service:App\\Services\\OrderService#store>create",
      "meta": {
        "from_method": "store",
        "method": "create",
        "via": "method-injection"
      },
      "to": "service:App\\Services\\OrderService",
      "type": "calls"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ControllerExtractor",
          "file": "app/Http/Controllers/OrderController.php",
          "line": 22,
          "snippet": "public function store(StoreOrderRequest $request, OrderService $orders): RedirectResponse"
        }
      ],
      "from": "controller_action:App\\Http\\Controllers\\OrderController@store",
      "id": "controller_action:App\\Http\\Controllers\\OrderController@store|validated_by|form_request:App\\Http\\Requests\\StoreOrderRequest",
      "meta": {
        "parameter": "$request"
      },
      "to": "form_request:App\\Http\\Requests\\StoreOrderRequest",
      "type": "validated_by"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "EventExtractor",
          "file": "app/Listeners/SendInvoiceListener.php",
          "line": 14,
          "snippet": "public function handle(OrderPlaced $event): void"
        }
      ],
      "from": "listener:App\\Listeners\\SendInvoiceListener",
      "id": "listener:App\\Listeners\\SendInvoiceListener|listens|event:App\\Events\\OrderPlaced#>handle",
      "meta": {
        "method": "handle",
        "via": "type-hint"
      },
      "to": "event:App\\Events\\OrderPlaced",
      "type": "listens"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ModelExtractor",
          "file": "app/Models/Order.php",
          "line": 9,
          "snippet": "class Order extends Model"
        }
      ],
      "from": "model:App\\Models\\Order",
      "id": "model:App\\Models\\Order|maps_to_table|table:orders",
      "meta": {
        "table": "orders",
        "via": "convention"
      },
      "to": "table:orders",
      "type": "maps_to_table"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "BladeExtractor",
          "file": "resources/views/checkout.blade.php",
          "line": 18,
          "snippet": "<button type=\"submit\">Confirm order</button>"
        }
      ],
      "from": "page:checkout",
      "id": "page:checkout|contains|ui_element:checkout:button:POST:orders.store",
      "meta": {},
      "to": "ui_element:checkout:button:POST:orders.store",
      "type": "contains"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "BladeExtractor",
          "file": "resources/views/checkout.blade.php",
          "line": 1,
          "snippet": "@extends('layouts.app')"
        }
      ],
      "from": "page:checkout",
      "id": "page:checkout|includes|page:layouts.app",
      "meta": {
        "directive": "extends"
      },
      "to": "page:layouts.app",
      "type": "includes"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "RouteExtractor",
          "file": "routes/web.php",
          "line": 14,
          "snippet": "Route::post('/orders', [OrderController::class, 'store'])->name('orders.store')->middleware(['auth', 'verified']);"
        }
      ],
      "from": "route:POST:/orders",
      "id": "route:POST:/orders|handled_by|controller_action:App\\Http\\Controllers\\OrderController@store",
      "meta": {},
      "to": "controller_action:App\\Http\\Controllers\\OrderController@store",
      "type": "handled_by"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "RouteExtractor",
          "file": "routes/web.php",
          "line": 14,
          "snippet": "Route::post('/orders', [OrderController::class, 'store'])->name('orders.store')->middleware(['auth', 'verified']);"
        }
      ],
      "from": "route:POST:/orders",
      "id": "route:POST:/orders|protected_by|middleware:auth",
      "meta": {
        "parameters": [],
        "position": 0
      },
      "to": "middleware:auth",
      "type": "protected_by"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "RouteExtractor",
          "file": "routes/web.php",
          "line": 14,
          "snippet": "Route::post('/orders', [OrderController::class, 'store'])->name('orders.store')->middleware(['auth', 'verified']);"
        }
      ],
      "from": "route:POST:/orders",
      "id": "route:POST:/orders|protected_by|middleware:verified",
      "meta": {
        "parameters": [],
        "position": 1
      },
      "to": "middleware:verified",
      "type": "protected_by"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "EventExtractor",
          "file": "app/Services/OrderService.php",
          "line": 19,
          "snippet": "event(new OrderPlaced($order));"
        }
      ],
      "from": "service:App\\Services\\OrderService",
      "id": "service:App\\Services\\OrderService|dispatches|event:App\\Events\\OrderPlaced#create>",
      "meta": {
        "from_method": "create"
      },
      "to": "event:App\\Events\\OrderPlaced",
      "type": "dispatches"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ServiceExtractor",
          "file": "app/Services/OrderService.php",
          "line": 17,
          "snippet": "$order = Order::create($data);"
        }
      ],
      "from": "service:App\\Services\\OrderService",
      "id": "service:App\\Services\\OrderService|writes|model:App\\Models\\Order#create>create",
      "meta": {
        "from_method": "create",
        "method": "create"
      },
      "to": "model:App\\Models\\Order",
      "type": "writes"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "BladeExtractor",
          "file": "resources/views/checkout.blade.php",
          "line": 14,
          "snippet": "<form method=\"POST\" action=\"{{ route('orders.store') }}\">"
        }
      ],
      "from": "ui_element:checkout:button:POST:orders.store",
      "id": "ui_element:checkout:button:POST:orders.store|submits_to|route:POST:/orders",
      "meta": {
        "http_method": "POST",
        "route_name": "orders.store"
      },
      "to": "route:POST:/orders",
      "type": "submits_to"
    }
  ],
  "metadata": {
    "app_name": "shop",
    "extractors": [
      "BladeExtractor",
      "ControllerExtractor",
      "EventExtractor",
      "FormRequestExtractor",
      "MigrationExtractor",
      "ModelExtractor",
      "RouteExtractor",
      "ServiceExtractor"
    ],
    "laravel_version": "12.4.1",
    "mapit_version": "0.1.0",
    "php_version": "8.4.27",
    "scanned_at": "2026-12-06T15:30:00Z",
    "stats": {
      "duration_ms": 412,
      "edges": 13,
      "edges_by_type": {
        "calls": 1,
        "contains": 1,
        "dispatches": 1,
        "handled_by": 1,
        "includes": 1,
        "listens": 1,
        "maps_to_table": 1,
        "protected_by": 2,
        "renders": 1,
        "submits_to": 1,
        "validated_by": 1,
        "writes": 1
      },
      "files_from_cache": 0,
      "files_scanned": 11,
      "inferred_edges": 0,
      "nodes": 14,
      "nodes_by_type": {
        "controller_action": 2,
        "event": 1,
        "form_request": 1,
        "listener": 1,
        "middleware": 2,
        "model": 1,
        "page": 2,
        "route": 1,
        "service": 1,
        "table": 1,
        "ui_element": 1
      }
    }
  },
  "nodes": [
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ControllerExtractor",
          "file": "app/Http/Controllers/CheckoutController.php",
          "line": 10,
          "snippet": "public function show(): View"
        }
      ],
      "file": "app/Http/Controllers/CheckoutController.php",
      "id": "controller_action:App\\Http\\Controllers\\CheckoutController@show",
      "label": "CheckoutController@show",
      "line": 10,
      "meta": {
        "class": "App\\Http\\Controllers\\CheckoutController",
        "method": "show"
      },
      "type": "controller_action"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ControllerExtractor",
          "file": "app/Http/Controllers/OrderController.php",
          "line": 22,
          "snippet": "public function store(StoreOrderRequest $request, OrderService $orders): RedirectResponse"
        },
        {
          "extractor": "RouteExtractor",
          "file": "routes/web.php",
          "line": 14,
          "snippet": "Route::post('/orders', [OrderController::class, 'store'])->name('orders.store')->middleware(['auth', 'verified']);"
        }
      ],
      "file": "app/Http/Controllers/OrderController.php",
      "id": "controller_action:App\\Http\\Controllers\\OrderController@store",
      "label": "OrderController@store",
      "line": 22,
      "meta": {
        "class": "App\\Http\\Controllers\\OrderController",
        "method": "store"
      },
      "type": "controller_action"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "EventExtractor",
          "file": "app/Events/OrderPlaced.php",
          "line": 9,
          "snippet": "class OrderPlaced"
        },
        {
          "extractor": "EventExtractor",
          "file": "app/Services/OrderService.php",
          "line": 19,
          "snippet": "event(new OrderPlaced($order));"
        }
      ],
      "file": "app/Events/OrderPlaced.php",
      "id": "event:App\\Events\\OrderPlaced",
      "label": "OrderPlaced",
      "line": 9,
      "meta": {},
      "type": "event"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ControllerExtractor",
          "file": "app/Http/Controllers/OrderController.php",
          "line": 22,
          "snippet": "public function store(StoreOrderRequest $request, OrderService $orders): RedirectResponse"
        },
        {
          "extractor": "FormRequestExtractor",
          "file": "app/Http/Requests/StoreOrderRequest.php",
          "line": 8,
          "snippet": "class StoreOrderRequest extends FormRequest"
        }
      ],
      "file": "app/Http/Requests/StoreOrderRequest.php",
      "id": "form_request:App\\Http\\Requests\\StoreOrderRequest",
      "label": "StoreOrderRequest",
      "line": 8,
      "meta": {
        "rule_fields": [
          "address_id",
          "items"
        ]
      },
      "type": "form_request"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "EventExtractor",
          "file": "app/Listeners/SendInvoiceListener.php",
          "line": 10,
          "snippet": "class SendInvoiceListener implements ShouldQueue"
        }
      ],
      "file": "app/Listeners/SendInvoiceListener.php",
      "id": "listener:App\\Listeners\\SendInvoiceListener",
      "label": "SendInvoiceListener",
      "line": 10,
      "meta": {
        "queued": true
      },
      "type": "listener"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "RouteExtractor",
          "file": "routes/web.php",
          "line": 14,
          "snippet": "Route::post('/orders', [OrderController::class, 'store'])->name('orders.store')->middleware(['auth', 'verified']);"
        }
      ],
      "file": null,
      "id": "middleware:auth",
      "label": "auth",
      "line": null,
      "meta": {
        "alias": "auth",
        "class": "Illuminate\\Auth\\Middleware\\Authenticate"
      },
      "type": "middleware"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "RouteExtractor",
          "file": "routes/web.php",
          "line": 14,
          "snippet": "Route::post('/orders', [OrderController::class, 'store'])->name('orders.store')->middleware(['auth', 'verified']);"
        }
      ],
      "file": null,
      "id": "middleware:verified",
      "label": "verified",
      "line": null,
      "meta": {
        "alias": "verified",
        "class": "Illuminate\\Auth\\Middleware\\EnsureEmailIsVerified"
      },
      "type": "middleware"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ModelExtractor",
          "file": "app/Models/Order.php",
          "line": 9,
          "snippet": "class Order extends Model"
        },
        {
          "extractor": "ServiceExtractor",
          "file": "app/Services/OrderService.php",
          "line": 17,
          "snippet": "$order = Order::create($data);"
        }
      ],
      "file": "app/Models/Order.php",
      "id": "model:App\\Models\\Order",
      "label": "Order",
      "line": 9,
      "meta": {
        "table": "orders",
        "table_resolved_by": "convention"
      },
      "type": "model"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ControllerExtractor",
          "file": "app/Http/Controllers/CheckoutController.php",
          "line": 12,
          "snippet": "return view('checkout');"
        },
        {
          "extractor": "BladeExtractor",
          "file": "resources/views/checkout.blade.php",
          "line": 1,
          "snippet": "@extends('layouts.app')"
        }
      ],
      "file": "resources/views/checkout.blade.php",
      "id": "page:checkout",
      "label": "checkout",
      "line": 1,
      "meta": {
        "view": "checkout"
      },
      "type": "page"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "BladeExtractor",
          "file": "resources/views/checkout.blade.php",
          "line": 1,
          "snippet": "@extends('layouts.app')"
        },
        {
          "extractor": "BladeExtractor",
          "file": "resources/views/layouts/app.blade.php",
          "line": 1,
          "snippet": "<!DOCTYPE html>"
        }
      ],
      "file": "resources/views/layouts/app.blade.php",
      "id": "page:layouts.app",
      "label": "layouts.app",
      "line": 1,
      "meta": {
        "view": "layouts.app"
      },
      "type": "page"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "BladeExtractor",
          "file": "resources/views/checkout.blade.php",
          "line": 14,
          "snippet": "<form method=\"POST\" action=\"{{ route('orders.store') }}\">"
        },
        {
          "extractor": "RouteExtractor",
          "file": "routes/web.php",
          "line": 14,
          "snippet": "Route::post('/orders', [OrderController::class, 'store'])->name('orders.store')->middleware(['auth', 'verified']);"
        }
      ],
      "file": "routes/web.php",
      "id": "route:POST:/orders",
      "label": "POST /orders",
      "line": 14,
      "meta": {
        "action": "App\\Http\\Controllers\\OrderController@store",
        "methods": [
          "POST"
        ],
        "middleware": [
          "auth",
          "verified"
        ],
        "name": "orders.store",
        "uri": "/orders"
      },
      "type": "route"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ControllerExtractor",
          "file": "app/Http/Controllers/OrderController.php",
          "line": 26,
          "snippet": "$order = $orders->create($request->validated());"
        },
        {
          "extractor": "ServiceExtractor",
          "file": "app/Services/OrderService.php",
          "line": 11,
          "snippet": "class OrderService"
        },
        {
          "extractor": "EventExtractor",
          "file": "app/Services/OrderService.php",
          "line": 19,
          "snippet": "event(new OrderPlaced($order));"
        }
      ],
      "file": "app/Services/OrderService.php",
      "id": "service:App\\Services\\OrderService",
      "label": "OrderService",
      "line": 11,
      "meta": {},
      "type": "service"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "ModelExtractor",
          "file": "app/Models/Order.php",
          "line": 9,
          "snippet": "class Order extends Model"
        },
        {
          "extractor": "MigrationExtractor",
          "file": "database/migrations/2024_01_10_000000_create_orders_table.php",
          "line": 12,
          "snippet": "Schema::create('orders', function (Blueprint $table) {"
        }
      ],
      "file": "database/migrations/2024_01_10_000000_create_orders_table.php",
      "id": "table:orders",
      "label": "orders",
      "line": 12,
      "meta": {},
      "type": "table"
    },
    {
      "confidence": "certain",
      "evidence": [
        {
          "extractor": "BladeExtractor",
          "file": "resources/views/checkout.blade.php",
          "line": 18,
          "snippet": "<button type=\"submit\">Confirm order</button>"
        }
      ],
      "file": "resources/views/checkout.blade.php",
      "id": "ui_element:checkout:button:POST:orders.store",
      "label": "Confirm order",
      "line": 18,
      "meta": {
        "element": "button",
        "form_action_route": "orders.store",
        "form_line": 14,
        "form_method": "POST",
        "page": "checkout"
      },
      "type": "ui_element"
    }
  ],
  "schema_version": 1
}
```

## 13. Versioning

`schema_version` is an integer. It is independent of the package version.

| Change | Bump? |
|---|---|
| New optional field, new `meta` key, new node type, new edge type | No. Consumers must ignore what they do not know. |
| Removing or renaming a field, changing a field's type or meaning, **changing any ID rule or the edge id format** | Yes, `+1`. |

An ID rule change always bumps, because cached graphs and saved diffs are keyed
by ID.

Rules:

- The writer always emits the version it was built for.
- The viewer refuses a `schema_version` higher than it supports, with a message
  saying to upgrade Mapit. It does not guess.
- The incremental cache is invalidated when the schema version changes.
- Every bump needs an ADR and a CHANGELOG entry.
- Within one major version of the package, only one schema version is written. There is no dual output.
