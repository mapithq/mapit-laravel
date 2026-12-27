# Known issues

Gaps found by running `mapit:scan` on real apps. The examples are illustrative. None of them crashes the scan or
produces a wrong edge; each one means a link is missing or less precise than it could
be. They are deferred to P12 (real-app hardening) or v0.2 (new features).

## Controllers and services

| # | Issue | Example | Target |
|---|---|---|---|
| C1 | Inline validation is not a node: `$request->validate([...])` and `Validator::make(...)` give no `validated_by` edge and no field list. | `$request->validate([...])` in `store()` | v0.2 |
| C2 | Calls on the authenticated user are untyped: `auth()->user()->x()`, `$request->user()->update()` give no edge, even when `x` is a model write. | `auth()->user()->update([...])` | P12 |
| C3 | Relation queries are not followed: `$user->notifications()->delete()`, `->update()` give no `writes` / `reads` (already noted in ADR 0007). | `$user->notifications()->delete()` | P12 |
| C4 | Service nodes are per class, not per method. A controller that calls one method of a service shows every edge the service has from any followed method, so a route can appear to reach an event that only another method dispatches. The edge meta (`method`) and evidence lines are correct; the viewer needs to filter by method. | `OrderController@store` → `OrderService` | P12 (viewer) |
| C5 | A route to a method the controller does not declare gives a `controller_action` node with no file and no warning. Useful as a dead-route finding. | A route to `OrderController@export`, which is not declared | P12 |
| C6 | Package controllers (Fortify, Passkeys, Sanctum) are nodes with no body analysis, and the app's own Fortify actions (`app/Actions/Fortify/*`) are not linked to their routes (they are bound through `Fortify::createUsersUsing(...)`). | `POST /register` → `RegisteredUserController@store` stops there | v0.2 |
| C8 | String and wildcard events (`Event::listen('order.*', …)`) and `Event::subscribe()` give no `listens` edge. | — | v0.2 |
| C9 | A mailable's view is not linked. | `Mail::to($u)->send(new OrderShipped)` reaches the mailable, not its view | v0.2 |
| C12 | A call to an artisan command draws no edge. | `Artisan::call('orders:prune')`, `$this->call('orders:prune')` | v0.2 |
| C13 | A command whose name is not a string written out has no node, so what it does is not on the map (listed in `metadata.unresolved`). | `$signature = self::PREFIX.'prune'`, `$this->setName(...)` in `configure()` | v0.2 |
| C14 | Not read as commands: a package's commands, a command outside a `Console` namespace that extends a package's command class, and `Artisan::command()` outside the route files. Two classes with one name share a node. | `class Sync extends Vendor\BaseCommand` in `app/Tools` | v0.2 |
| C15 | The viewer's tree lists scheduled tasks only: an unscheduled command is found by search, or from what it uses. | `orders:import` | v0.2 (viewer) |
| C10 | App wrappers around `view()` are followed only as global functions in files `composer.json` autoloads (`autoload.files`), with a literal name (ADR 0037). Methods (`$this->view('x')`, a base controller method), macros, wrappers that call other wrappers, and `shopView($name)` give no `renders` edge. | `$this->render('orders.index')` | v0.2 |
| C16 | A view is marked as turned into a string only in the expression that names it, and `view()->first()` is read for a literal list of the app's own views. `view()->make()` gives no `renders` edge. | `$v = view('rows'); return $v->render();`, `view()->first(['shop::rows'])` | v0.2 |
| C11 | A prefix read from `config('key', 'x')` or `env('KEY', 'x')` in an app wrapper is the literal default, even when the app's config or `.env` sets the key to something else. The edge is `inferred`; a wrong default shows as an unresolved placeholder. | `view(config('shop.view_prefix', 'panel.') . $name)` | v0.2 |

## Database queries

Queries that bypass models (ADR 0038). None of these gives a wrong table name.

| # | Issue | Example | Target |
|---|---|---|---|
| D1 | A query builder given to an Eloquent builder is not read: the inner table has no edge and no unresolved entry. | `Order::whereIn('id', DB::table('order_notes')->select('order_id'))` | v0.2 |
| D2 | Model methods are not followed, so a query in a scope or a custom model method has no edge. | `$order->archive()` running `DB::table('order_archive')->insert(...)` | v0.2 |
| D3 | Raw SQL is read only as a plain literal holding one statement of a small grammar. A variable, a constant or interpolation, a CTE, `union`, a subquery, `truncate`, `natural` or `lateral` joins, index hints and `schema.table` give no edge and an unresolved entry. | `DB::select('select * from orders union select * from orders')` | — |
| D4 | A `schema.table` name given to the query builder gives no edge and no unresolved entry. | `DB::table('shop.orders')->delete()` | v0.2 |
| D5 | Tables joined by an Eloquent builder and `DB::raw()` fragments are not read. | `Order::join('order_notes', ...)` | v0.2 |
| D6 | `DB::connection()` naming the default connection gives a second node for one table, as `Schema::connection()` does in migrations. | `DB::connection('mysql')->table('orders')` is `table:mysql.orders` | — |
| D7 | `mapit:impact` keeps one step per caller, so a method with two different writes to one table shows only one of them. | `update()` and `delete()` of `order_notes` in one method | v0.2 |
| D8 | `mapit:doctor` can report a false `table_without_migration` (`low`): migrations in module folders are not read, a migration that takes the table name from config does not name it, and a temporary table has no migration. | `Modules/Shop/database/migrations` | v0.2 |

## Filament

| # | Issue | Example | Target |
|---|---|---|---|
| F1 | Tenancy, clusters, nested resources and relation managers are not read. | `->tenant(Team::class)` | v0.2 |
| F2 | Actions a page declares as `xAction()` methods (`InteractsWithActions`) are not found; only header, record, bulk and toolbar actions are. | `public function approveAction(): Action` | v0.2 |
| F3 | The built-in create, edit and delete modals (Manage pages, `DeleteAction`) have no `writes` edge, only their permission. | `DeleteAction::make()` | v0.2 |
| F4 | Panel auth pages, widgets and an action's `->url()` are not linked. | `->url(fn ($record) => ...)` | v0.2 |
| F5 | In an overridden save handler `$record` is typed `Model`, so a write through it has no edge. | `$record->update($data)` | v0.2 |

## Inertia

The server side is read (ADR 0025), and so is Vue (ADR 0026); React and Svelte too (ADR 0026). Size is the work to fix it:
S under a day, M a few days, L a week or more.

| # | Issue | Example | Target | Size |
|---|---|---|---|---|
| I2 | A route name built at run time (`route(name)`, `route(`${x}.show`)`), an action called through a variable, and a Wayfinder import from a barrel file stay dynamic: the element has no edge. | `route(name)` | v0.2 | M |
| I3 | A page name that is not a literal gives no page. | `Inertia::render($component)`, `Route::inertia('/x', config('app.page'))` | — | S |
| I4 | `Inertia::share()` in a service provider is not read, and neither is a `share()` that returns a variable or calls a helper. | `Inertia::share('flash', ...)` | v0.2 | S |
| I5 | `Inertia::location()` with a URL string, and `redirect()->away()`, are not followed. | `Inertia::location('/orders')` | v0.2 | S |
| I6 | `Inertia::render()` reached through a typed `ResponseFactory` or `app(ResponseFactory::class)` is not read. | `$factory->render('Home')` | v0.2 | S |
| I7 | An alias built by a function, a variable or a `tsconfig` `extends` is not read, and a page resolver that is a hand-written map is not understood (the `Pages` convention is tried instead). | `resolve: (name) => pages[name]` | v0.2 | M |
| I8 | A page file that no route or controller renders is not listed. | `resources/js/Pages/Old.vue` | v0.2 | S |
| I9 | `files_scanned` does not count `resources/js`. | — | v0.2 | S |
| I10 | A page rendered by a closure a package calls has no routed action, so no `renders` edge (see also C6). | `Fortify::loginView(fn () => Inertia::render('Login'))` | v0.2 | M |

## Migrations and models

| # | Issue | Example | Target |
|---|---|---|---|
| M1 | Table names built from variables or config are skipped (no node, no warning). | `Schema::create($tableNames['roles'], …)` | P12 (warn), v0.2 (Spatie config) |
| M2 | `morphs()` / `nullableMorphs()` give columns but no `references` edge (the target depends on the row). | `likes.likeable` | v0.2 (`inferred` edges from `morphMany` / `morphTo` on models) |

## UI layer

| # | Issue | Example | Target |
|---|---|---|---|
| U2 | A `wire:click` / `wire:submit` in a partial that a component's view includes, or in a component's inline template, has no edge to the method. A method a package's trait or base class provides is reported as `no-method`. | `wire:click="save"` | Livewire adapter |
| U10 | A `type="submit"` button (or one with no type) in a partial that a parent view includes inside its `<form>` is listed as a script button (`JS`): Mapit reads one view at a time. | `@include('orders.partials.save-button')` inside `<form>` | v0.2 |
| U11 | The handler of a script button is not followed, and a modal's contents are not linked to its toggle. A `<button>` in a component view whose tag holds `$attributes`, and an `<x-…button>` outside a form, whatever its type, give no script element. | `$('#print').on('click', ...)` | v0.2 |
| U12 | A submit button inside a `<form>` stays with it even when its `form=` names another form, where HTML would send it. | `<form><button form="other">` | v0.2 |
| U13 | An `<x-…>` link or form component opened in both `@if` branches and closed once stays open, so later script buttons in the view are not listed. | `@if($a)<x-form method="PUT">@else<x-form>@endif … </x-form>` | v0.2 |
| U14 | `meta.passes` of a legacy component misses `<x-slot>` tags written inside it, and counts a `@slot` written inside an `<x-…>` tag nested in it as its own. | `@component('a') <x-slot:title>…</x-slot> @endcomponent` | v0.2 |
| U15 | A Livewire component gives no view when `render()` returns an inline template or a computed name, or when its view relies on a changed `livewire.view_path`. A component a package registers, or one registered outside `app/`, is reported as `no-class`. | `return view($this->view);` | v0.2 |
| U5 | A query-only link (`?sort=top`) points at the current page but gets no edge. | `<a href="?sort=top">` | P12 |
| U6 | A form with no `action` that JavaScript submits has no edge. | `<form method="POST">` sent by JavaScript | v0.2 |
| U7 | A `.php` view (plain PHP and HTML, no `.blade.php`) is a page that exists, so an include of it resolves, but it is not read: its links, forms and includes give no elements or edges (`meta.plain_php`). `.css` and `.html` views, which Laravel's finder also accepts, are not found. Links and forms inside a `.php` view are not read, so `mapit:doctor` can show a false `orphaned_route` for a route used only from `.php` views, and broken links and missing CSRF in them are missed. | `resources/views/orders/partials/note_box.php` | v0.2 |
| U3 | A literal path with a filled-in parameter does not match its route: `/posts/1` stays an unresolved placeholder instead of linking to `/posts/{post}`. | `<a href="/posts/1">` | P12 |
| U9 | A link to a static file (`/images/logo.png`, `url('files/a.pdf')`, a path under `storage/`, `build/` or `vendor/`, or a file in `public/`) is an element with `meta.target_kind: asset` and no edge, not a route (ADR 0041). `json`, `xml`, `rss`, `ics` and paths without an extension count only when the file exists. `asset()`, `secure_asset()` and `mix()` give no element. | `<a href="/files/terms.pdf">` | — |
| U4 | Components registered with `Blade::component()`, or living outside `App\View\Components`, are not followed. | — | P12 |
| U8 | An app function that wraps `route()` is followed when it is a global function in an autoloaded file, called with a literal name, and builds the name as `<prefix>.<name>` (ADR 0037). Other helpers (a method, a name from a variable, a `url()` wrapper, a helper that picks between names) leave the target dynamic (`POST:?`). | `{{ $app->link('orders.update') }}` | v0.2 |

## Routes

| # | Issue | Example | Target |
|---|---|---|---|
| R1 | Routes whose group prefix is an expression Mapit cannot name share one id when their tail is the same, so the graph holds one node and keeps one name (ADR 0034). Different `config()` or `env()` keys stay apart. | `prefix(a())->get('/x')->name('a.x')` and `prefix(b())->get('/x')->name('b.x')` are both `route:GET:/{?}/x`; `prefix(config('a.prefix'))` and `prefix(config('b.prefix'))` are not | v0.2 |
| R2 | Two non-literal domains that are expressions are both written `?`, so their routes with the same URI share one id. `env('A')` and `env('B')` stay apart. | `domain($a)->get('/x')` and `domain($b)->get('/x')` are both `route:GET:?/x` | v0.2 |
| R3 | A route under an unreadable prefix is matched to a link only by its route name, never by its URI. | `<a href="/fr/offers">` does not reach `route:GET:/{?}/offers` | v0.2 |
| R4 | A `then:` or `using:` that is not a closure (an array callable, a variable) is not read, and neither is a `$this->booted(...)` callback in a route service provider. | `withRouting(then: [ShopRoutes::class, 'register'])` | v0.2 |
| R5 | A `RouteServiceProvider` is read only from `app/Providers/`. When `bootstrap/providers.php` or `config/app.php` exists, it must be listed there or in `bootstrap/app.php`; with neither file, it counts. One in a module folder is not read. | `app/Modules/Shop/Providers/RouteServiceProvider.php` | v0.2 |
| R6 | A provider's conditions and loops are not evaluated (each route says which condition it was read under: `meta.condition`), so every branch is read as if it ran, and a group variable that an `if` assigns again gives the file once under each chain (two ids for one route). The `$namespace` property is not read: an action written as `'Controller@method'` is assumed under `App\Http\Controllers` (`inferred`). | `if (config('shop.beta')) { $this->mapBetaRoutes(); }` | v0.2 |
| R8 | A full URL in a Vue, React or Svelte component gives no element, even when its host is a route domain. | `<Link href="https://admin.example.test/users">` | v0.2 |
| R9 | A route file that loads only for a certain host is missed by a runtime scan without `--host`. With `--host`, the app's boot code runs as for that host, so an app that needs a database or a real request to boot can fail (reported, plain result kept). A cached config or an `app.url` that does not read `APP_URL` keeps `request()` on the old host (warned). | `if (request()->getHost() === config('shop.panel_host'))` | — |
| R10 | A route a `--host` run loads with the same method, domain and URI as one of the plain run, or of an earlier host, is not added and not counted: the first one stays. | two mapper files chosen by host | v0.2 |
| R11 | A page served through more than three levels of includes takes no base or domain from the routes above the third. | a partial four includes deep | v0.2 |
| R12 | `<base href>` is not modelled: relative links of a document that has one stay unresolved. In a Vue, React or Svelte component only plain `<a>` anchors are affected, when the Inertia root view (`@inertia`, `<x-inertia::app>`) is part of such a document; which root view renders a page is not known, so one is enough. `<Link>` and `router.*` resolve against the current URL. | `<base href="/app/">` | v0.2 |
| R13 | A bare relative `href` on `<Link>`, `<Form>` or `use:inertia={{ href }}` goes elsewhere with `@inertiajs/core` 2.0.15 to 3.9 on a nested page. Mapit does not read the installed version: it draws the browser's destination, `inferred`. | `<Link href="settings">` on `/admin/users` visits `/admin/admin/settings` | — |
| R14 | `router.on()` listeners are not read: they run for every visit, not for an element a person uses. | `router.on('before', …)` | — |
| R15 | A route file loaded with `$this->loadRoutesFrom(...)` (a package-style provider call) is not read in static mode, so its conditions are not marked either. Inside `switch`, `match` and `try`, routes are read but carry no condition: only `if`, `elseif`, `else`, the ternary and loops are marked. | `switch (config('shop.mode')) { case 'a': Route::...; }` | — |
| R16 | When the host is unknown and several routes with a domain answer a URI, the link is unresolved and the "No route for GET /login" message of `mapit:doctor` does not list the domains that would answer. | `<a href="/login">` on a page no route renders, with `/login` on two domains | v0.2 |
| R17 | When two route files define the same method and URI with the same action, a runtime route is credited to the first one read, so the file that did not load can look loaded. `route_file_not_loaded_at_runtime` is decided by whether a runtime route carries the file's name. A file that did load but whose routes the runtime scan could not match to the static ones (a prefix set inside a loop, an unreadable prefix on an unnamed route) is reported as not loaded. The message is a hint: check the viewer for the file's routes. A helper longer than one `return` makes the condition `other`, which is not reported. | `foreach ($locales as $locale) { Route::prefix($locale)->group(base_path('routes/panel.php')); }` under a host condition | — |
| R18 | The static fallback decides that a route file registered nothing from the runtime routes' files, registration sites, names and actions. A file whose booted routes match by none of these is read from the code although it loaded, and a file that shares a URI and an action with a loaded one counts as loaded. Added routes are marked `not_registered_at_runtime`, so they can be told apart. A route with no origin (cached routes, a route collection of the app's own) is judged by files, names and actions only. | `foreach (['en', 'ar'] as $l) Route::prefix($l)->group(base_path('routes/web.php'))` is read from the code although it loaded | when a route has no origin |
| R19 | When a route domain is `env('KEY')` and the variable is empty in the environment of a runtime scan, the router registers two routes with the same key (`GET` and the URI, no domain) and keeps the later one. The map then lacks the `env` route, and the survivor is matched by id to the plain route at that URI: a wrong `certain` edge from the plain route to the later route's page, and the plain route's own page loses its `renders` edge. A static scan is not affected. | `Route::view('/login', 'login')` and `Route::domain(env('REPORTS_DOMAIN'))->group(fn () => Route::view('/login', 'reports-login'))` with `REPORTS_DOMAIN` unset: `route:GET:/login -renders-> page:reports-login`, and `page:login` has no route | — |
| R20 | Route registration order and a wildcard domain's `where()` constraint are not modelled: a route on the page's domain and a route with no domain at the same path are both `inferred`, and `{tenant}.example.test` fits any host of that shape. | `/help` on `shop.example.test` and with no domain | — |
| R21 | A route whose conditions hold a term and its negation (`config('a') && ! (config('a'))`, from an `if` nested in the same `if`) is still listed: the map shows the code as it is and never decides that a condition cannot hold. Its `meta.condition` says so, `meta.condition_conflict` names both `if` lines, and `mapit:doctor` adds one `low` problem, `route_conditions_conflict`, worded as a possibility. The check is narrow on purpose and says nothing for: a condition with a variable, a property, an array read, a call on a call, a call with a non-literal argument or a call that changes between two reads (`now()`); the same name in two namespaces; different literals of one key (`=== 'live'` against `=== 'beta'`), `env('X')` against `config('x')`, a repeated condition in an `elseif`, or `a() && ! a()` inside one condition; a route whose group variable was assigned inside a `switch` case or a `try` block; a `config()` key the code sets; a booted runtime route. A call that answers differently the second time (it reads state that changes in between) is reported although the route registers: that is why it is `low`. | `if (shop_enabled()) { if (shop_enabled()) {...} else { Route::get('/x'); } }` | — |
| R22 | `group_not_registered` compares names by their leading segments, unless a file holds the very name. A really wrong name that starts more like the names of an unregistered route file than like any registered route is `low`, not `high`, unless a site that generates routes keeps it `may_be_generated`. A name the reader could not read from the file stays `high` when a registered route is as close, with a sentence about the file. A name built only in part from a variable is not listed at all, so it gets neither the reason nor the sentence. | `route('panel.ordres.index')` with `routes/panel.php` not loaded; `route('panel.'.$resource.'.index')` | a follow-up for names built in part |
| R23 | A view that only a service renders takes no base or domain from the routes that call the service: a relative link on it resolves against the root, as on a page no route renders (`inferred`). | `app(OrderHtml::class)->row()` returns `view('orders.row')->render()`, and `orders.row` has `href="edit"` | v0.2 |

## Permissions

| # | Issue | Example | Target |
|---|---|---|---|
| P1 | `Gate::define` abilities, `#[UsePolicy]` and `guessPolicyNamesUsing()` are not read. | `Gate::define('admin', …)` | v0.2 |
| P2 | `$user->hasRole()` and other checks written in PHP or `@if` give no rule, so "View as" does not dim what they hide. | `@if(auth()->user()->hasRole('admin'))` | v0.2 |
| P3 | Middleware aliases registered by a package provider have no class; `role` is then only `inferred`. | — | v0.2 |
| P4 | Roles set with `RoleMiddleware::using()`, in controller `middleware()` methods in static scans, or removed with `withoutMiddleware()` from inside a group are not followed. | — | P12 |

## Viewer and output

| # | Issue | Example | Target |
|---|---|---|---|
| V1 | `index.html` contains the app's absolute path, for the "open in editor" links (ADR 0013). A future "shareable report" mode must strip it, and review source snippets and other app details, before a file is meant to leave the machine. | any `index.html` | v0.2 (shareable report) |
| I11 | A Vue element whose props are spread, whose tag is dynamic or whose handler is passed through `v-bind` is skipped. | `<component :is="Link">`, `<Link v-bind="props">` | v0.2 | M |
| I12 | `form.submit(method, url)`, a `useForm` form held in a store, and `this.$inertia.form()` are not followed; neither is a handler imported from another module. | `import { save } from './save'` | v0.2 | M |
| I13 | `<Link>` inside a loop over a literal array is one element, not one per item. | `v-for="item in [a, b]"` | v0.2 | S |
| I14 | `authorized_by` is only read for a `share()` key set to `can('ability', Model::class)` and used as `$page.props.<path>` in `v-if`. A `can` object built in a helper, or a check on `$page.props.user.role`, is only `meta.visible_if`. | `v-if="$page.props.auth.is_admin"` | v0.2 | M |
| I15 | The Node parser path of ADR 0026 is not built; a page read only by the PHP scanner says `meta.scan = php`. | — | if JSX or Svelte need it | L |
| I16 | React: JSX is found by its tags, not parsed. A `<` in a string or comment of the script can look like a tag, and a condition is only read when it is the `{cond && (` or `{cond ? (` right before the element; an `if` that returns early, or `cond && <Link/>` without braces, is not. | `if (!user) return null` | v0.2 | M |
| I17 | React: a verb renamed out of `useForm` (`const { post: save }`), a form passed in as a prop, and handlers made with `useCallback` are not followed. | `const { post: save } = useForm()` | v0.2 | S |
| I18 | The React reader has only been measured on its fixture and unit tests: no real React app was available to count against a parser. | — | when one is | S |
| I19 | Svelte: `{#if}` conditions are read, but `{#each}` bodies are one element per tag, `{:else if}` does not negate the branches before it, and a `{#snippet}` or `{@render}` child is not followed. | `{#snippet row()}<Link href="/x"/>{/snippet}` | v0.2 | M |
| I20 | Svelte: `use:inertia` options held in a variable, a `<Link {...props}>` spread, and `form` stores passed to a child component are not followed. | `use:inertia={options}` | v0.2 | S |
| I21 | The Svelte reader has only been measured on its fixture and unit tests, as React was (I18). | — | when an app is at hand | S |
| I22 | A Wayfinder action whose method the code does not state (`router.visit(store())`, `<Form {...store.form()}>`) takes the verb of the context, marked `meta.method_guessed`; the route's own method wins only when the resolver finds one. | `router.visit(store())` | v0.2 | S |
| I23 | Components outside `resources/js` (a package, a `Modules/` folder) and dynamic tags (`<component :is>`, `React.createElement(x)`) are not followed; neither is a layout set once in `createInertiaApp`. | `<component :is="view">` | v0.2 | M |
| I24 | A script route name is matched by the end of the name (`name-suffix`, inferred) when nothing matches it whole; it is skipped when two routes end with it. | `route('orders.index')` with `web.orders.index` | v0.2 | S |
| I25 | A script route name is looked up in an alias map found in `app/` (a literal array of short names to route names, `resolved_by = alias`, inferred); a map built at run time or kept in config is not read. | `'start' => 'welcome'` in `ShopRoutes` | v0.2 | S |
| I26 | Labels are translated from language files only: text kept in a database or fetched at run time and `:placeholders` are shown as written, and a locale is chosen once per scan (the app default, then `en`), so a plural form follows that locale's rule. A label that is one translation call is translated, JSON keys and `trans_choice` included (ADR 0035); text around a call (`Delete {{ __('k') }}`), several calls in one label, a call wrapped in another function (`e(__('k'))`) and an app helper (`translate('k')`) are not. | `{{ __('Welcome back, :name') }}` | v0.2 | S |
