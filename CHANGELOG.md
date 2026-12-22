# Changelog

All notable changes to `mapit` will be documented in this file.

## Unreleased

### Added
- A route read under an `if`, `elseif`, `else`, ternary or loop now says why (ADR 0034, amendment): `meta.condition` (as written; an `else` or the chain held before an `if` is `! (cond)`), `meta.branch`, `meta.condition_site` (the `if`, also for a route file that loads under a condition, in a provider or in `withRouting(then:)`) and `meta.condition_kind` (`request_host`, `console`, `env_config`, `other`, by syntax only). Routes that are one definition read more than once get `meta.variants` and `meta.variant_of`, and the name edges that reach them get `meta.variants`. Nothing is evaluated, so every branch is still read; route ids, edges and `schema_version` (1) do not change.

### Fixed
- Viewer: an Inertia link with a click handler that does not cancel the visit (`<a href="/orders" @click="track()">`) stays on the map. Only script elements with no `navigates_to` or `submits_to` edge are hidden behind **Script buttons**.
- `mapit:doctor` and the viewer now say which domain a route or link is on (ADR 0034). A route with a domain is written `GET admin.example.test/login (admin.login)` in the orphaned-route and missing-auth messages, so two `/login` routes no longer read alike. "No route for GET /pricing" adds ` on <domain>` and, for a relative link, ` (relative to <base route> on <domain>)`, and it prints the path that was asked (`/{locale}/v2/pricing`), not the one written; the unresolved target gains `path`, and an assumed-root link has `base: /`. No base is named when the links disagree. In the viewer a route shows a domain chip in the tree, search, graph and detail panel (domain and how it was written under Details); a link's edge shows `written as <href>` and `relative to <route>`. The graph gains only an additive field: an unresolved target's `path`, and `base: /` on the placeholder and target of an assumed-root relative link; `schema_version` stays 1. The unresolved target gains `several_bases: true` when its links were asked against different bases and so different paths; only then does the message say "the links have several bases". A page with `<base href>` has its own message. `mapit:impact` is unchanged: it does not take a URI.
- The ternary form of a conditional mapper call in a route service provider or in `withRouting(then:)` (`app()->isLocal() ? $this->mapDev() : $this->mapProd();`) is now read on both sides, as an `if` is; before, neither side was read. A provider that has one now replaces the `routes/web.php` convention, so route counts, ids and `mapit:doctor` results can change for such an app. Each route read this way carries `meta.condition` (ADR 0034, amendment).
- A plain `<a>` in a Vue, React or Svelte component is now read (ADR 0027, amendment): a `link` element with an edge to the route its `href` or `route()` names, or to the visit its cancelling click handler makes. Real apps gain elements; no existing `ui_element` id changes, and `schema_version` stays 1. A dead name (`<a :href="route('orders.gone')">`) is now a `broken_link` `high` in `mapit:doctor`, which can exit 1 for an app that passed before. When the Inertia root view's document has a `<base href>`, relative anchors are unresolved (`reason: base-tag`).
- A relative `href` in a Vue, React or Svelte component (`<Link href="settings">`, `router.visit('settings')`, `` :href="`orders/${id}`" ``) now leads to its route: it is resolved against the routes that render the page, as a Blade link is (ADR 0034). Before, the element had no edge and no unresolved entry. Through `<Link>`, `<Form>` or `use:inertia={{ href }}` on a nested page the edge is `inferred`, because `@inertiajs/core` 2.0.15 to 3.9 sends a bare `settings` elsewhere; `./settings` stays `certain`. A relative link that no route answers is now in `metadata.unresolved` and `mapit:doctor`. `schema_version` stays 1 and no `ui_element` id changes.
- A link, form or button in a Vue, React or Svelte component that names a static file (`<Link href="/files/terms.pdf">`) is no longer a `route:?:` placeholder, an unresolved entry and a `mapit:doctor` line, as in Blade since ADR 0041. The element keeps its id and gets `meta.target_kind: asset`, `meta.path` (and `meta.file` when the file exists); a route with the same URI still wins and keeps the edge. `schema_version` stays 1.
- A link is now matched as the browser would reach it from its page (ADR 0034). A relative `href` or `action` (`contact-us`, `../faq`) is resolved against the routes that render the page, or a page that includes it, instead of against `/`; a root path on a page of a domain route is asked on that domain. One route from every base is `certain`; different routes are one `inferred` edge each, up to three. A relative link on a page no route renders is now `inferred` (`meta.via: assumed-root`); it was `certain`. A page with a `<base href>` in its document leaves relative links unresolved (`reason: base-tag`). A relative `Route::redirect()` destination is resolved against its own route. New meta: `relative`, `base_route`, `href`, `via: relative`, and `base` on placeholders and unresolved targets. `schema_version` stays 1 and no `ui_element` id changes.
- Links, `Route::redirect()` and Inertia pattern links now match routes by domain (ADR 0034). A route inside a domain group was never matched by URI; now a lone one is linked `inferred` (`meta.via: any-domain`) when the host is unknown, a full URL reaches the route its host fits (`meta.via: domain-match`), and so does a redirect inside a domain group. A full URL on a route domain (`https://admin.example.test/users`) is now an element with an edge and `meta.href`; before it was treated as another site. A URI that both a route with a domain and another route answer is unresolved when the host is unknown (it used to link `certain` to the one with no domain, whichever page it was on), and two `inferred` edges when the host is known and fits both. A `{param}` segment now matches a `{param}` segment of any name. `schema_version` stays 1. No existing `ui_element` id changes: the new elements are numbered after the others.
- `mapit:doctor` now reports a wrapper call whose strip step puts a space in the route name (ADR 0037 amendment): `broken_link` `high` when the wrapper calls `route()` unguarded, `medium` when it checks `Route::has()` (the link is empty). An unguarded dead name makes `mapit:doctor` exit 1 where it passed before. The element gains `meta.target_name`; no edge and no id change.
- A Blade label with an escaped directive (`<button>@@lang('orders.approve')</button>`) was `@`: the directive was stripped as markup. It is now `@lang('orders.approve')`, what Blade prints and the browser shows, and `@{{ x }}` / `@{!! x !!}` show `{{ x }}` / `{!! x !!}` instead of keeping the `@`. Such a label carries `meta.label_literal: true` and is never translated or called "text built in code".
- `@includeIsolated('view', [...])` (newer Laravel 12 releases and 13) is read as an include: an `includes` edge with `meta.directive: includeIsolated`, and a missing view it names is reported like any `@include`. Laravel 11 has no such directive, so nothing changes there.
- A Blade button or link whose label is `@lang('key', [...])` (a directive with parameters) took the element's `name` attribute as its label (`btn-approve` instead of the text). Translation calls in labels are now parsed with php-parser, so a call with extra arguments, an escaped quote (`__('It\'s done')`), `{!! __('k') !!}`, `Lang::get('k')`, `@choice` and `trans_choice` are all read as calls. HTML inside attributes (`data-loading-text="<span class='spinner'></span> Please wait..."`) was already safe and now has tests.
- A route group whose domain is `env()` or `config()` is no longer merged with a route that has no domain. In static and in runtime mode the route is written as the source says it, `route:GET:env(REPORTS_DOMAIN)/reports`, the same id on every machine (it used to be the plain URI in static mode and the value of the local `.env` in runtime mode). The route gets `meta.domain_source`, and `meta.domain_params` for a wildcard domain. A domain that is neither a literal nor `env()` / `config()` is written `?` (ADR 0034). Ids of such routes change once.
- A route group whose prefix is not a literal (a function call, a constant, `env()`, `config()`, `withRouting(apiPrefix:)`) is no longer read as having no prefix, which put its routes at the wrong URI and let links match them. The unreadable part is a segment that says where it came from: `{config(key)}` for `config('key')`, `{env(KEY)}` for `env('KEY')`, `{?}` for any other expression (`route:GET:/{config(admin.prefix)}/settings`, `route:GET:/{?}/offers`). The route gets `meta.uri_unreadable` and `meta.prefix_source`, and it is not matched to a link by its URI (a link by route name still reaches it). In runtime mode such a route keeps the static id instead of the prefix of this machine. Two routes with the same tail and the same source (or two `{?}`) share one id, and the graph keeps the name of only one of them.
- A non-literal domain or prefix written as `null` (`Route::domain(null)`) is read as absent.
- Runtime mode: when a booted route has no static route with the same id, a unique static route with the same methods, name and action, a fitting domain and a fitting URI now gives it its file and line. Two booted routes that fit the same static route (`/fr/x` and `/en/x`), an unnamed route under an unreadable prefix, and a route with a different action are not matched; they keep what the router reports. A match by id is also refused when both routes are named and the names differ.

### Changed
- A `ui_element` whose `href` or `action` calls an app's own `route()` wrapper now carries the route name the wrapper builds in its id (`ui_element:orders.index:button:POST:panel.orders.update`) instead of `?` (`...:POST:?`), as it does for a literal `route('panel.orders.update')`. Such an element had no target before; an element that calls no wrapper keeps its id (ADR 0037).
- The `nikic/php-parser` requirement is now `^5.6` (it was `^5.10`), so apps that have an older 5.x locked, or tools that pin one (`larastan/larastan` and `driftingly/rector-laravel` both require `^5.6`), can install Mapit without updating the parser. 5.6 is the first release that lexes the syntax of PHP 8.4 and 8.5 (property hooks, `private(set)`, `|>`, `(void)`); older releases throw on it, which would abort a scan. A test now covers that syntax.

### Added
- Viewer: script buttons stay off the tree, map, search, traces and a page's outgoing links until **Script buttons** is ticked, so busy pages read as before. A Livewire view is reached by an edge labelled "embeds" and carries a `‹Livewire›` badge. "What depends on this?" still lists every button.
- `wire:click` and `wire:submit` in a component's view now have a `triggers` edge to the component method, and what the method does (`writes`, `dispatches` and so on) follows, so `mapit:impact` reaches the pages that embed the component. `certain` when one component renders the view, else `inferred`. Magic actions get `meta.livewire.magic` and no edge; a method no component declares is listed as unresolved (`no-method`). No existing node or edge id changes.
- An embedded Livewire component (`@livewire('order-notes')`, `<livewire:order-search />`, `@livewire(Foo::class)`) now `includes` the view it renders, so its elements are in the page's trace, and a full-page component includes its view too (`meta.directive: livewire`, `component`, `name`, `via`). A class found only under the other default namespace is `inferred`. A name with no class, or one built at run time, is listed in `metadata.unresolved` (`kind: livewire`) and by `mapit:doctor` as a low problem. No existing node or edge id changes. A component whose `render()` names a missing view is now reported by `mapit:doctor` (medium).
- `@componentFirst([...])` and `@component(Foo::class, …)` are now `includes` edges (the first `inferred`, to the views that exist; the second to what the class's `render()` returns, with `meta.component`). The edge of a legacy component says what it is given (`meta.passes`: slot names and literal data keys) and whether it is used in a loop (`meta.in_loop`), each only when every use of the edge agrees. No existing node or edge id changes.
- A `<button>` that a script handles (outside a form, or `type="button"`) is now on the map as a `ui_element` of kind `button` and method `JS`, named by the modal it opens, else its `id`, else `?` (`ui_element:orders.show:button:JS:#notesModal`), with `meta.handler: script`, `opens` and `data` (attribute names only). No `navigates_to` or `submits_to` edge. Close and reset buttons, buttons with no text, `title` or `aria-label`, component buttons that take `$attributes` and buttons inside a link are left out. Busy apps gain many elements; the viewer hides them until **Script buttons** is ticked. A submit button outside a form with `form="x"` joins the form with that `id` in the same view; no existing id changes (ADR 0039).
- ADR 0039 and a graph schema section for Livewire embeds and script buttons (documentation only: a scan is unchanged), and the invented `ui-legacy` test fixture with its hand-written `EXPECTED.md`. The code follows in separate changes.
- `mapit:scan --host=<host>` (repeatable, up to 5) and `--scheme`: for apps that load route files only on a certain domain, the app is booted once more per host in a child process and the routes it loads there are added, marked `meta.read_with_host`; `metadata.scan_host` lists the hosts read. Runtime mode only. A host run that does not boot is reported, the plain result is kept and the command exits with that run's code (ADR 0042). `illuminate/process` is now required.
- A link to a static file (`<a href="/images/menu.pdf">`, `url('files/terms.pdf')`, a path under `storage/`, `build/` or `vendor/`, or a file that exists in `public/`) is no longer a `route:?:` placeholder, an unresolved entry and a `mapit:doctor` line. The element keeps its id and gets `meta.target_kind: asset` (and `meta.file` when the file exists); a route with the same URI still wins and keeps the edge. The viewer shows it as a static file (ADR 0041).
- An app's own wrappers around `view()` and `route()` are followed (ADR 0037). A global function in a file of `composer.json` `autoload.files` that ends in `return view('panel.' . $name, ...)` gives the controller that calls `shopView('orders.index')` a `renders` edge to `panel.orders.index` (`meta.via: helper:shopView`; `certain` for that one-line shape, `inferred` for a prefix from another function or `config()`). A function that ends in `route()` (also `Route::has($n) ? route($n) : ''` and a strip of an existing prefix) gives `{{ shopRoute('orders.update', $order) }}` the target `panel.orders.update`: an `inferred` `navigates_to` / `submits_to` edge with `meta.via: helper:shopRoute`, and the route is no longer `POST:?`. Only a call with one string literal is read; a variable, a built name, a condition around `view()`, or a function declared twice is left as before. `ui_element` ids that had `?` as a target now carry the name, as for a literal `route()`. `mapit:doctor` does not report `broken_link` for a wrapper that checks `Route::has()` (its link is empty when the route is missing; its edges have `meta.guarded: true`), and does for one that calls `route()` unguarded (it throws). A name no route has stays a placeholder; its `metadata.unresolved[].target.reason` is `computed_no_route` when every reference to the name came from a wrapper; a wrapper call that gives no name at all says why in `meta.target_reason` of its element (`non_literal_argument`, `no_argument`, `prefix_unreadable`, `strip_leaves_space`). `schema_version` stays 1.
- A label that is one translation call is looked up by any key where Laravel looks (the app's `lang/` and `resources/lang/` files, then the framework's own `auth`, `pagination`, `passwords` and `validation` lines), so JSON keys (`__('Save')` with `lang/en.json`) show their text; before, only dotted keys were looked up. A client's locale JSON under `resources/js` is not used for a Blade call, as Laravel does not read it. The label of `{!! !!}`, `@lang` and `@choice` is the text of the translation's HTML (`meta.label_html`). The element gets `meta.label_call`, `label_params` (names only), and `label_key` when the files give the text. A dotted key with no text keeps the key as the label and gets `meta.label_key_missing: true`; a sentence with no JSON entry is its own text and is not flagged.
- `trans_choice`, `Lang::choice` and `@choice` labels show the plural form Laravel would pick (`{1} :count item|[2,*] :count items`, `item|items`, the locale's rule) with a literal count filled in; with a variable count the last form is shown with `:count` kept (`meta.label_plural`, `label_count`).
- A label that is a ternary of two translation calls shows both texts, `Approve order / Add note`, with `meta.label_variants` and both keys in `label_key` (it was "text built in code").
- ADR 0035 (label translation calls). Graph meta only; `schema_version` stays 1 and no node or edge id changes.
- Static mode now reads routes that `bootstrap/app.php` and a service provider register outside `web:` and `api:`: the closure of `withRouting(then:)`, the closure of `withRouting(using:)` (which replaces `web:`, `api:` and `then:`, as Laravel does, unless `then:` is a callable: then `using:` is ignored), and the route calls of a `RouteServiceProvider` in `app/Providers/` (`boot()`, `map()` only when `boot()` has no `$this->routes(...)` call, and the methods they call, each in the group it is called in). A provider with route calls replaces the `routes/web.php` and `routes/api.php` convention, and its groups are `certain`, not `inferred`. A group kept in a variable (`$admin = Route::middleware('admin')->prefix($p); ... $admin->group(...)`) is followed, and when an `if` assigns the variable again both chains are read. A provider that `bootstrap/providers.php`, `config/app.php` or `bootstrap/app.php` does not list is not read (with neither of the first two present, it counts). Runtime mode is unchanged, but its routes now get their file and line from these static routes. See ADR 0034.
- A link by route name now gets an `inferred` edge to each route when the name matches up to three routes that are one definition (same file, line and name) read under different domains or prefixes. It stayed an unresolved placeholder before. Names that match more than three routes, or different definitions, are unchanged.
- The invented `route-provider` test fixture (a Laravel 10 style app) with its `EXPECTED.md`.
- ADR 0034 and a graph schema section for domain-aware routes and relative links (documentation only: a scan is unchanged), and the invented `multi-domain` test fixture with its hand-written `EXPECTED.md`. The code follows in separate changes.

## 0.1.4

### Fixed
- A plain `.php` view (for example `resources/views/orders/partials/note_box.php`) is now found, as Laravel finds it: `@include('orders.partials.note_box')` and `view()` no longer report `View ... was not found`. A name resolves to `.blade.php` first, then `.php`. A `.php` view is not scanned for links or forms (it is not Blade); the page exists with `meta.plain_php`. `files_scanned` now also counts `.php` views. `.css` and `.html` views are still not found.

### Changed
- README: the first screen now has the install command, a screenshot of the viewer and a sample of each command's output. No code changes.
- The Composer description now matches the GitHub repository description.

### Added
- `SECURITY.md` and issue templates for bug reports and feature requests.

## 0.1.3

### Changed
- The author email in `composer.json` and `LICENSE.md` is now the public contact address `hello@mapithq.com`. No code changes.

## 0.1.2

### Changed
- The Composer package is now `mapithq/mapit-laravel` (was `mapithq/laravel`) and the GitHub repository is `mapithq/mapit-laravel`. Install with `composer require --dev mapithq/mapit-laravel`. The old package is marked abandoned on Packagist. Code and commands are unchanged; to switch, run `composer remove mapithq/laravel` then require the new package.
- `mapit:scan` reports its version from the new package name, falling back to the old one.

## 0.1.1

### Breaking
- The root namespace is now `Mapit\` instead of `AbdullahDheir\Mapit\`. Only code that references Mapit's classes directly needs changing; `php artisan mapit:*` commands work as before.

### Fixed
- `mapit:scan`, `mapit:doctor` and `mapit:impact` raise PHP's memory limit to at least 512M, so large apps no longer stop at the default 128M. A higher or unlimited setting is kept.
- `mapit:scan --open` passes a backslash path to the Windows file handler.

### Changed
- Laravel 11 is now tested in CI, on PHP 8.3. Supported versions are unchanged: Laravel 11, 12 or 13.
- README: the React and Svelte Inertia readers are marked experimental (tested on fixtures only).

## 0.1.0

First release. Requires PHP 8.3+ and Laravel 11, 12 or 13.

### Commands
- `php artisan mapit:scan` writes `storage/mapit/graph.json` and a self-contained `index.html` viewer. Options: `--open`, `--json`, `--output=`.
- `php artisan mapit:doctor` lists likely problems: links and forms naming a missing route, forms without `@csrf`, a route missing the access middleware its siblings have, missing views, models without a migration, orphaned routes, unrouted controller methods and unused tables. Exits 1 on a high severity problem. Options: `--json`, `--severity=`.
- `php artisan mapit:impact {target}` lists the pages, buttons, routes and background tasks that depend on a class, method, model, table, route name or file. Options: `--json`, `--certain`.

### What is mapped
- Routes, middleware, controller actions, FormRequests and their rules, services (including interfaces and their implementations), Eloquent models and relations, tables and foreign keys from migrations.
- Policies, `can:` middleware, and Spatie roles and permissions in middleware and Blade directives.
- Events, listeners, jobs, notifications, mailables and scheduled tasks.
- Calls to external APIs: the HTTP client, Guzzle, Stripe, Twilio, AWS SDK clients and S3 disks.
- Blade views, components, includes, links, forms and buttons.
- Inertia pages with Vue, React or Svelte, including Ziggy and Wayfinder routes.
- Filament 3+ panels, resources, pages and actions.
- Livewire page components. `wire:click` and `wire:submit` are shown but not linked to component methods.

### Viewer
- One offline HTML file: page tree, graph, trace, search, filters, editor links, "View as role", "What depends on this?" and a Problems tab.
- Labels written as translation keys show the text from the app's language files.

### Guarantees
- Static analysis: no HTTP requests, no database queries, no network calls.
- Every node and link carries evidence (file and line); links are marked `certain` or `inferred`.
- Writes only to `storage/mapit/`.
- Graph schema version 1 (`docs/graph-schema.md`).

### Known limitations
- Every run scans the whole app; there is no cache yet.
- See `docs/known-issues.md`.
