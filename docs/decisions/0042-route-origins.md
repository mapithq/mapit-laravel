# 0042. Route origins and routes that depend on the host

Status: accepted. `--host`, the static fallback, layers 1 to 3 of route origins, `may_be_generated` and
`group_not_registered` are built.

## Context

Some apps load a route file only when the request host matches a domain, for example `if (request()->getHost() ===
config('shop.panel_host'))` in a route service provider. Under artisan the host is `localhost`, so the file is never
loaded and a runtime scan misses its routes. In one real app a runtime scan found a handful of its several hundred
admin routes, and a few hundred links became placeholders.

The command cannot fix this itself: route files load while the application boots (`RouteServiceProvider` loads them in
a `booted()` callback), before `handle()` runs.

## Spike (2026-12-16, Laravel 11.57.2, 12.77.0 and 13.47.0, the same result on all three)

A probe at the end of `routes/web.php`, run with `php artisan route:list`:

| Child process got | `request()->getHost()` | `$_SERVER['HTTP_HOST']` |
|---|---|---|
| nothing | `localhost` | unset |
| `HTTP_HOST`, `SERVER_NAME`, `HTTPS` in the environment | `localhost` | the host |
| `APP_URL` in the environment (`.env` has another value) | the host, and its scheme | unset |
| both | the host | the host |
| `-d auto_prepend_file=` setting `$_SERVER['HTTP_HOST']` | `localhost` | the host |
| both variables, config cached | `localhost` | the host |

- `SetRequestForConsole` (identical in the three versions) builds `request()` from `config('app.url')`, and
  `Request::create()` overwrites `HTTP_HOST` and `SERVER_NAME` inside that request. Only `APP_URL` changes `request()`.
  The process environment wins over `.env`.
- The PHP CLI puts environment variables into `$_SERVER`, so code that reads `$_SERVER['HTTP_HOST']` sees it without
  any prepend file.
- `-d auto_prepend_file=` replaces one that is already set. Herd sets one (its dump loader).

## Decision

- `mapit:scan --host=<host[:port]>` (repeatable, at most 5) with `--scheme=http|https` (default `http`). Runtime mode
  only.
- Each host gets one child process, `php -d auto_prepend_file=… artisan mapit:scan --internal-host-run`. A second
  application in the same process is rejected: the two would share facades and static state.
- `resources/host-prepend.php` sets `HTTP_HOST`, `SERVER_NAME`, `SERVER_PORT`, `REQUEST_SCHEME` and `HTTPS` in
  `$_SERVER`; `APP_URL` is set in the child's environment. The spike shows that environment variables alone would reach
  `$_SERVER` in the CLI; the prepend file is what the plan decided (owner, 2026-12-16).
- `-d` replaces a prepend file that is already configured, so the parent passes that one along and Mapit's file loads it
  after setting the variables.
- The routes come back in a file named by `MAPIT_HOST_RUN`, so that what the app prints while booting cannot corrupt
  them. What the child prints is passed through as it comes (to stderr with `--json`).
- Values `.env` put into the parent's environment are removed from the child's, so it reads the file again and
  `${APP_URL}` inside it follows the new host.
- The parent merges routes by id: the plain run first, then each host in the order given. A route that only a host run
  loaded has `meta.read_with_host`. `metadata.scan_host` lists the hosts that were read and the scheme. No other value
  from the app or its environment is written; the host is the one the developer passed.
- A host run that fails is reported with the exception class and first line, the plain result is kept, nothing is
  retried, and the command exits with the child's exit code. It exits 1 when the child succeeded but its routes could
  not be added because the parent could not read its own router.
- A warning says when the host may not work: routes cached, config cached, or `request()` in the child did not report
  the host.

## Amendment: the static fallback (route origins PR 8)

A runtime scan that does not load a route file drops the whole file silently. The usual cause is a condition that is
false under the command line, and it is what `--host` is for. Without `--host` the reader now falls back to the code:

- After the router is read (and the `--host` runs merged), a route file the static reader sees loaded, none of whose
  routes the runtime set holds, is read from the code and its routes are added. A route file counts as registered when a
  runtime route names it as its file (the static match, by id, with the same action when two files share a URI), or
  when a booted route the reader could not match by id (an unreadable prefix) has the name, or the methods and the
  action, of one of its routes. With the route trace (layer 1) it also counts as registered when a booted route was
  registered in it (`registered_at.file`); the tests by ids stay for a route with no origin.
- It never replaces a runtime route: only ids the runtime set does not have are added. It never touches a file that
  registered at least one route. With `--host`, a file the host loaded is runtime and is not read statically.
- An added route is `inferred` and carries `meta.not_registered_at_runtime: true`, `meta.not_registered_reason`
  (`condition` when the reader found a condition, else `unknown`) and the condition meta of ADR 0034 (`condition`,
  `condition_kind`, `condition_site`: the `if` that guards the file). Edges that end at such a route are `inferred`.
  `metadata.route_fallback` is `{files, routes}`; it is absent when nothing was added.
- It is on by default, because a scan that silently drops a file is worse than one that adds its routes marked
  inferred. `mapit:scan --no-static-fallback` turns it off (owner decision, 2026-12-16). The `--host` child process
  never uses it.
- `mapit:doctor` still reports `route_file_not_loaded_at_runtime` for such a file: the route nodes it holds are marked
  and do not count as registered.
- `group_not_registered` is in its own amendment below.

## Consequences

- A host run boots the app as a web request for that host would: boot code that needs a database or a request can
  fail. That is reported, not hidden.
- When two hosts load different files with the same method and URI, the first host's route is kept.
- `schema_version` stays 1.
- The fallback can add a file that did load when its routes could not be matched to the router's by id, name or action
  (known issue R18). Such routes carry the mark, so they can be told apart.

## Amendment: route origins, layers 1 to 3 (owner decisions, 2026-12-15)

Layers 1 to 3 and the names that may be generated are built. This fixes the contract for the code; the
keys are in [graph-schema.md](../graph-schema.md), "Route origins".

A developer taking over an app needs to know where each route came from: a route file, a loop over table rows, a config
array, a glob over route files, a package, a macro. Mapit does **not** read seeders, migrations or data files to build
routes. In runtime mode the booted router is the truth; Mapit records where each route was registered and explains the
gaps.

### Layer 1: runtime origin capture

- `Routes\TracingRouteCollection` extends Laravel's `RouteCollection` and records a backtrace (arguments ignored) in
  `add()`, keyed by the `Route` object, since a name is set after `add()`. Every registration in Laravel 11, 12 and 13
  ends there. Routes already in the router are copied with `getRoutes()` and `add()`, never from protected arrays.
- It is installed only in a console run of `mapit:scan`, `mapit:doctor` or `mapit:impact`, read from `argv` (decision 1:
  no env variable). Never in a web request, a queue worker or another command. A `--host` child runs `mapit:scan`, so it
  traces too.
- The site is the first backtrace frame outside `vendor/laravel/framework/` and Mapit. A package route reports the
  package's own route file (decision 2). Up to three further app frames are kept as `registered_via`. The entry script
  (`artisan`) is never a site.
- A route written in a macro's body is registered where the macro is **called**; the lines in the body go to
  `registered_via` when they are in the app. The first frame alone would give the body, so the frames that fall inside
  the macro's body (its file and line range, from reflection; the name is read from the arguments of the router's
  `macroCall()`) are passed over. Inner closures of the body are inside that range. This is how `Route::resource()`
  is already located, and it keeps an app route made by a package's macro (`Route::inertia()`) in the app's file.
- A route written in a closure that the caller passes to a macro (`Route::localized(function () { ... })`) is outside
  the body and keeps its **own** line, with the call in `registered_via` (coordinator's call while building, 2026-12-23;
  one call line for a whole group would not say where a route is). This also holds when the macro and the call are in
  one file, and for code in another file that the body calls. When the body cannot be located, every line up to
  `macroCall()` is passed over, so the route takes the call line.
- `registered_in_vendor` and `registered_package` say who **registered** the route. `vendor` and `package` keep their
  meaning (ADR 0006): whose code **handles** it. The two differ when a package's route file names an app controller, or
  an app loop names a package's, so the plan's `package` key for the first was renamed.
- A route with no frame before the entry script, such as `withRouting(health:)`, gets `registered_by: framework` and no
  `registered_at` (decision 7).
- A runtime route the static reader did not find takes its registration site as the node's `file` / `line`; the action's
  location stays on `handled_by` (decision 3). Such a route is kept even with no action location. Today its node has no
  `file` at all. A route with `vendor` or `registered_in_vendor` still has none: a node's `file` means the app's own
  code, and the doctor and the static fallback rely on it. Its site is in `registered_at` only.
- With a route cache nothing is registered, so nothing is traced: `metadata.route_origins.mode` is `cached` and the
  doctor says to run `php artisan route:clear` (`low`). Mapit never clears the cache.
- A route added before the collection was installed, or after something else replaced it, has no origin and is counted
  in `untraced`. It is never guessed.
- A site outside the app root is written from its `vendor/<vendor>/<package>/` folder, else not written. No absolute
  path reaches the graph.
- Only Laravel's own `RouteCollection` is replaced. An app or a package with a collection of its own keeps it and nothing
  is traced there. `metadata.route_origins` is absent when nothing traced and the routes are not cached (a scan run with
  `Artisan::call()` from another process).
- A backtrace is read 40 frames deep. A site beyond that is not guessed: the route is `untraced`.
- A registration ends where PHP says it did: a `Route::resource()` chain written over several lines is registered on
  the line where the statement ends.

### Layer 2: runtime against static

- A booted route with no static match by id or by the fallback is `dynamic`: "the static reader did not find it". That is
  not proof that it is generated (a module provider or an unreadable `if` also causes it). A route that a package or the
  framework registered is not marked.
- `metadata.route_sites` groups those routes by site, the largest first. A route counts at the classified site (layer 3)
  that its `registered_at` or, failing that, its `registered_via` names, else at its `registered_at`. So the routes of
  files that a `glob()` loop requires count at the `require`.

As built (2026-12-24):

- `dynamic` says only that the static reader did not find the route. Two booted routes that fit one static route (a
  group registered once per locale) get no match, so both are `dynamic`.
- Sites are ordered by `routes` (most first), then `file`, then `line`, and `metadata.route_sites` is absent when
  there is none.
- A route with no origin (untraced, or cached routes) can still be `dynamic`, since the static miss does not depend on
  the trace. It is in no site. Who registered it is unknown, so only its handler tells: a route handled in a package or
  the framework is not marked. A package route whose controller is in the app is therefore marked when there is no
  origin, though it would not be in a traced scan.
- A route read by a `--host` run is booted: the child marks it by the same rule and keeps its origin, and the parent
  counts it with the rest.
- A route the static fallback added comes from the static reader and was not booted: it is never `dynamic`.

### Layer 3: static classification of registration sites

- A `foreach`, `each()` or `array_map()` that registers routes from the loop variable, `Route::{$expr}`, or a `require`
  of a non-literal path is a site. A pure `Routes\RouteSites` classifies what it loops over: `database`, `config`,
  `array`, `files`, `data_file`, `package`, `macro`, `attributes`, `folio`, else `unknown`.
- A site's line is the line of the call that registers (`Route::...`, a macro call, `require`), not of the loop: that is the line a
  backtrace sees, so the static and the runtime entry for one site can be joined.
- Guards around a site (`Schema::hasTable()`, `try`) are recorded as written and never evaluated.
- No edge type fits a table that feeds routes, so it is meta only (decision 4): `feeds_routes` on the table node,
  `generated_from` on the route. A new edge type waits for the next schema change.
- Expanding a literal `glob()` over the app's own route files in static mode is a later change (decision 5).

As built (2026-12-24):

- Where sites are looked for: every route file, `withRouting()` closure and route service provider method the static
  reader walks, and every method of the other service providers in `app/`. A route file the reader does not reach is
  not searched, so a `glob()` loop gives a site at its `require` and none inside the files it loads.
- A registration is a site when a loop's variable, or one the loop body makes from it, is in the URI, the action, the
  view, or the `prefix`, `name` or resource options. A loop that only changes a `domain()` or `middleware()` adds no
  URI or name of its own and is not a site. A group whose prefix, name or file comes from the loop is one site, at the
  `group()` call; the literal routes inside it are not sites.
- `for` and `while` loops, and a `Route::{$expr}` or `require` outside a loop that nothing else explains, are
  `unknown`. In a provider that is not a route provider, a `require` counts only when its path or pattern mentions
  `route`: providers load helper files the same way.
- A variable is followed only when its scope writes it exactly once, by a plain `=`. A loop inside a loop takes the
  source of the outer one when it goes over the outer item; a literal array beside data is ignored; two different
  sources are `unknown`.
- `database` needs a model the app declares and a call that reads rows (`get`, `all`, `cursor`, ...), or
  `DB::table()`. A model's `table` is what the scan mapped the model to; a model whose table is computed has none, and
  then nothing is written on a table or a route.
- A model of a package is `unknown`, also when an app class extends it, and so is that app class. Nothing in the app's
  code proves that the package class is an Eloquent model: `extends`, the namespace `Models` and a call to `all()` are
  true of other classes too. Mapit does not read a package's source to decide what a class is, and the app's subclass
  would not give the table either, since a package may take it from its config.
- **A table with no node** (only `DB::table()` names it: no migration and no model) gets none for this:
  `feeds_routes` is not written, and the routes still say the table in `generated_from`.
- The line of a site is the one a backtrace reports: the registering call's, the last line of a `resource()` or
  `singleton()` chain (registered when the statement ends), the last line of a `require`'s path.
- `attributes` has no registering call in the app, so its one site is the first route attribute (by file and line),
  with the number of classes that have any. `folio` has one site per `Folio::path()` or `Folio::route()` call;
  `withRouting(pages:)` is not one.
- A runtime scan lists every classified site, also with `routes: 0` (a table that was empty is why its names are
  missing). When nothing was traced (cached routes) sites have no `routes`.
- The router, `DB`, `Config`, `File`, `Collection`, `Finder` and `Folio` are known by their full class name or the
  global alias, never by the short name: an app model may be called `Route` or `File` (as in ADR 0038).
  `Routes\FrameworkNames` is that rule, shared with the static route reader. The router is the `Route` facade or alias,
  `Router`, `RouteRegistrar`, or a class of the app that extends one of them. So `Route::get()` on a model registers
  nothing, and neither does `Route` in a namespace that does not import it (PHP fails on that line). A `Route` class of a
  package is not followed, even one that extends the facade: only the app's classes are read.
- A `files` source is `glob()`, `scandir()`, the `Finder`, or `File::files()`, `allFiles()`, `directories()`,
  `allDirectories()` and `glob()`. A loop over the files of each directory is one source, the outer one.
- An absolute path is never written, also one inside an interpolated string. A path given to `base_path()`,
  `app_path()` and the other path helpers is relative, with or without a leading `/`.
- Nothing is evaluated: not a guard, not a pattern, and no migration, seeder, data file or database is read to build
  a route. A source written with an absolute path is left out of the site.
- Not looked for: `map()`, `array_walk()` and `chunk()` callbacks, macros defined with `mixin()` or as a method
  reference.

### Names that may be generated

- When `metadata.route_sites` has a site with a `kind` (`unknown` included), a route name with no route gets
  `target.reason: may_be_generated` and `target.site` `{file, line, kind}`. It replaces `computed_no_route`, also for
  a name an app wrapper built.
- Order of reasons: `may_be_generated`, then `group_not_registered`, then `no_route_anywhere` (the last is no
  `reason` key, as before).
- Severity (owner, 2026-12-24, which replaces decision 6). A booted router already holds the generated routes, so
  lowering every missing name would hide links that are really broken:
  - The app was booted: the name keeps the severity it has without a site (`high` for a link or form, `medium` for
    another reference). When the site reads data, the message also says to check that the data exists here.
  - Only the code was read (a static scan, or the app could not boot): the lower of `medium` and what the name has
    without a site, because Mapit cannot check (owner, 2026-12-24, which replaces `low` of the same day: in a static
    scan of a real app nearly every `high` link dropped to `low` and was lost among about a thousand other `low`
    problems). A link or form goes from `high` to `medium`; nothing is raised.
- With `route_origins.mode: cached` every missing name gets the route-cache hint instead, with or without a site, and
  keeps its code and severity. This is the one case where an app with no generating site reads differently than before.

As built (2026-12-24):

- **The site named** is the first entry of `route_sites` with a `kind`: most routes first in a runtime scan, then
  file and line; by file and line in a static one. The message says how many other classified places there are.
  Data means `database`, `config` or `data_file`; when the named site is none of these and another one is, the message
  names that one too and says to check its data (booted only).
- The message never says that the name exists or that the site makes it: "may", and for `unknown` only that routes
  are generated there.
- The code follows the severity. A booted scan keeps the code too (`broken_link` for a link or form): it is the broken
  link it was, and a filter or a count on `broken_link` must not lose it. Only a scan of the code alone reports the
  name as `unresolved`, at most `medium` (the plan's 3.4 wrote `unresolved` when every such name was `low`).
- No name is reported by both checks: a name a link or form uses is left to `BrokenLinks`.
- Not marked: a name built at run time, a name some route has (with another method, or several routes), and a
  script's name that route names end with. None of these is a name with no route.
- A link through a wrapper that checks `Route::has()` renders empty; it was not reported before and still is not.
  A name with a space in it (ADR 0037) cannot be generated either and stays `broken_link`.

### Consequences

- When only the code was read, a literal `route()` to a name that is really missing is `medium`, not `high`, in an app
  with a generating site, so `mapit:doctor` no longer exits 1 for it. A booted scan keeps `high`.
- One backtrace per route. The cost is measured with the code.
- Routes of one loop now share a `file` and `line`. `variants` (ADR 0034) must keep grouping by the static reader's
  definition, not by the registration site, or unnamed routes of one loop would become variants of one another.
- App routes the static reader did not find gain a `file`, so the doctor checks that only look at the app's own routes
  start to include them.

## Amendment: names of a route file that was not registered (route origins PR 9)

A link to `panel.orders.index` in a runtime scan that did not load `routes/panel.php` is not a plain missing name. It
is when the file was not read from the code either (`--no-static-fallback`), or when an app wrapper built the name and
the file has no such route.

- The static fallback lists the route files nothing was registered from, with their route names and condition, also
  when it is off. Listing adds no route to the graph.
- A route name with no route, written out or built by an app wrapper, is compared with the names of those files and
  with the names the booted router holds, not the ones the fallback added. Closeness is the number of leading
  dot-separated segments of the missing name, its last one left out, that a route name shares; a whole route name may
  be that prefix. Runtime scans only: a static scan reads every file.
- A file that holds the very name is closer than anything: the name is `group_not_registered` even when a registered
  route shares as many segments, and that file is the one named, also in `target.unregistered`. Otherwise, with
  `--no-static-fallback`, the doctor would tell the developer to define a route that exists (owner's rule, "which one
  is it closer to").
- When such a file is strictly closer than every registered route, the name gets `target.reason:
  group_not_registered`; the closest file is named. When a registered route is as close or closer, the name keeps the
  severity, message and suggestion it has without this feature and the message adds the sentence about the file
  (`target.unregistered`). Without the comparison one small unregistered file, holding only `admin.ping`, would lower
  every broken `admin.*` link (owner, 2026-12-26).
- The condition is the one written outside the file that guards its load, else one `if` inside it that holds every
  route. With none, several different ones, or a read with none, no condition is written and `--host` is not promised.
- When the app also generates routes, `may_be_generated` stays the reason and keeps its severity, and the same
  message adds that the file's routes are not registered here (owner, 2026-12-26). Else one generating site anywhere
  would hide the file. The facts are in `target.unregistered`, apart from the generating site.
- `mapit:doctor` reports the name at `low`, with its usual code. Only a `request_host` condition suggests `--host`;
  the names read from the code are the other way to check.
- A computed name is never said to exist: "may point to a route in" the file.
- A name built only in part from a variable is not an unresolved entry, so it gets no reason (known issue R22).
- A wrong name that is closer to the file's names than to any registered route is lowered to `low` too: the run did
  not see the routes that would tell the two apart.

