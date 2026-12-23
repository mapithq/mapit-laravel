# 0034. Domains, prefixes and relative links

Status: accepted

## Context

Mapit matched a link to a route by URI alone. That is wrong for an app with several domains or a URL
prefix, and it is wrong in a way that looks certain:

- A route whose domain is `env()` or `config()` lost its domain in static mode, so it got the id of a
  route with no domain and the two merged into one node. In runtime mode the same route got the value
  from the local `.env`, a different id on every machine.
- A route group whose prefix was not a literal lost the prefix, so the route sat at the wrong URI.
- Every `href` became a root path: `contact-us` on `/{locale}/v2/products` matched `/contact-us`.
- Routes with a domain were skipped when matching, so `/dashboard` on `{tenant}.example.test` stayed
  unresolved, and a link on `admin.example.test` matched the plain `/login` as `certain`.
- Routes registered by `withRouting(then:)`, `using:` or `RouteServiceProvider` were not read in
  static mode.

The fixture `tests/Fixtures/apps/multi-domain` (an invented app) and its `EXPECTED.md` hold the exact
expected result.

## Decision

Precision over recall: when Mapit does not know the page's route or domain, the edge is `inferred` or
left unresolved, never a confident guess. `schema_version` stays 1.

**Route ids.**
- The rule `<METHODS>:<domain?><uri>` does not change. A domain that is not a literal is written as the
  source says it, in static and in runtime mode: `env(KEY)`, `config(key)`, otherwise `?`. So
  `Route::domain(env('REPORTS_DOMAIN'))` gives `route:GET:env(REPORTS_DOMAIN)/reports` on every machine.
- This is a bug fix, not an ID rule change, so there is no bump: the old ids were wrong (two routes in
  one node) or depended on the machine. They change once, in the release that ships it.
- A route's `meta` gets `domain_source`, `domain_params`, `prefix_source` and `uri_unreadable`
  (graph schema, "Domains, prefixes and relative links").

**Page base.** The routes that serve a page are the routes that `render` it, directly or through a
controller action. For a layout or partial, the routes of the pages that `include` it, at most three
levels up. Each serving route gives a base: its domain, and its URI without the last segment.

**Relative href** (`contact-us`, `./x`, `../x`) is resolved the way a browser does it, against each base,
and never above `/`.
- One base: `certain`, `via: relative`, `base_route` set.
- Several bases that give the same route: `certain`.
- Several bases that give different routes (a layout used under `/` and under `/{locale}/v2`): one
  `inferred` edge per route, at most three. More than three: no edge, unresolved.
- No route renders the page: resolve against `/`, `inferred`, `via: assumed-root`. Before this, such a
  link was `certain`.
- No route at the resolved path: the placeholder, with the domain and base it assumed.
- `ui_element` and placeholder ids do not change. The raw href goes in edge meta.

**Absolute path** (`/login`). The candidates are the routes with that method and URI whose domain is none,
or equal to the page's domain, or a pattern that the page's domain fits (`{tenant}.example.test`). A route
whose domain is `env(...)` or `config(...)` fits no literal domain.
- Page domain known, one candidate: `certain`.
- Page domain known, one route on that domain and one with no domain: two `inferred` edges. Laravel takes
  the first one registered and Mapit does not model order.
- Page domain unknown, only routes with no domain match: as before (`certain` when exactly one).
- Page domain unknown, only one route with a domain matches: `inferred`, `via: any-domain`.
- Page domain unknown, several routes match and at least one has a domain: no edge, unresolved. The
  doctor lists the domains. (The approved plan listed "only domain routes" and "only routes with no
  domain", not the mix; the owner confirmed this row on 2026-12-16.)

**Cases the rules above meet in practice** (added with the change that follows the page):
- A page served on several domains asks a root path on each. It is `certain` only when every one gives the
  same route.
- A route with an optional last parameter (`/list/{page?}`) is served with and without it: two bases.
- A route under a prefix that cannot be read gives no base. With no other, a relative link is unresolved; it
  is not resolved against `/`, which is for a page no route renders. With another, what that one gives is
  `inferred`.
- A `<base href>` in a view, or in one it includes or is included by, leaves the relative links of all of
  them unresolved (`reason: base-tag`).
- `url('x')` and `route()` make root URLs: they are not relative.

**Full URL** (`https://admin.example.test/login`). It is a local link when its host equals the domain of
a route or fits a wildcard domain. It is then matched like an absolute path on that host. Any other host
is external and gives no element, as before.

**Routes in static mode.** A domain or prefix that cannot be read is never silently replaced by the
parent's. `withRouting(then:)`, `using:` and the groups of `app/Providers/RouteServiceProvider.php` are
read; if that provider has route calls, they replace the `routes/web.php` convention. In runtime mode, when
the id lookup fails, a unique static match on methods, URI and name gives the file and line.

**Same rules elsewhere.** Inertia `<Link href>` and `Route::redirect()` use the same matcher. A
redirect's base is its own route.

**Doctor, impact and viewer** name the domain and base: "No route for GET /{locale}/v2/pricing
(relative to /{locale}/v2/products on shop.example.test)", and `GET admin.example.test/login`.

## Routes whose prefix cannot be read

A group prefix that is not a literal (`prefix(Locale::prefix())`, a constant, `env()`, `config()`,
`withRouting(apiPrefix: ...)`) is never dropped. Its place in the URI is a segment that says where it came
from, chosen by the owner on 2026-12-14 so that two prefixes that differ do not collapse into one id:
- `config('key')` gives `{config(key)}`, `env('KEY')` gives `{env(KEY)}`: a plain call with a literal key of
  letters, digits, `_`, `.` and `-`. The same rule gives a domain `env(KEY)` or `config(key)`; any other key is an
  expression (`{?}` or `?`).
  `route:GET:/{config(admin.prefix)}/settings` and `route:GET:/{config(account.prefix)}/settings` are two
  nodes. The same source is on every machine, and the value is never read.
- Any other expression (a function call, a constant, a variable) gives `{?}`: `route:GET:/{?}/offers`.
- The segment stands for any number of segments, none included, because a locale package may return an
  empty string. It has parentheses or a `?`, so it is never a route parameter (`{locale}`).

Then:
- The route has `meta.uri_unreadable` and `meta.prefix_source` (`env:<KEY>`, `config:<key>` or
  `expression`). It is left out of matching a link by URI, so a link can never reach it by a path it does
  not have, and it is never at a bare URI. A link by route name still reaches it.
- The id is the same on every machine. In runtime mode, when the static reader found the route, the id and
  the URI are the static ones (`/{config(admin.prefix)}/settings`), not the booted `admin/settings`, which
  depends on the machine. A route the static reader could not read keeps the URI the router reports.
- The runtime match is by id first, refused when both routes are named and the names differ. When the id
  misses (an `env()` domain, an unreadable prefix), the static route with the same methods, name and
  action, a domain that fits (a non-literal domain fits any booted value, an empty one included) and a URI
  that fits (an unreadable segment matches any segments) is the match, if exactly one id fits. The action
  must agree: the same controller method, the same closure file and line, or the same view, page or
  destination. A route under an unreadable prefix must also be named. If two booted routes fit the same
  static route (`/fr/x` and `/en/x` from one loop), neither gets it. Otherwise the booted route stays as the
  router reports it.
- **Name loss.** Two routes with the same tail and the same source share one id, and so do two
  expressions (`prefix(a())->get('/x')->name('a.x')` and `prefix(b())->get('/x')->name('b.x')`: both
  `route:GET:/{?}/x`; a non-literal domain that is an expression is `?` the same way). The graph holds one
  node, and when nodes with one id merge, only one name survives (the other name no longer resolves). This
  applies to the same source or to `{?}` only; different `config()` or `env()` keys stay apart.

## Routes registered outside the route files

Decided with the plan (2026-12-14, owner decision 5) and built in the third change of the series. The static
reader (`StaticRouteReader`) starts from more places than `web:` and `api:`:

- **`withRouting(then:)`**: the closure (or arrow function) is read after `web:` and `api:`. It has no group of
  its own: the groups are the `Route::middleware(...)->prefix(...)->group(...)` calls it makes, so their middleware
  is `certain` and its evidence is that call's line in `bootstrap/app.php`. A route written inside the closure is
  defined in `bootstrap/app.php`. A `then:` that is not a closure (`[Class::class, 'method']`, a variable) is not read.
- **`withRouting(using:)`**: the closure replaces `web:`, `api:` and `then:`, as Laravel does: with `using:` they
  are not loaded unless the closure loads them. The exception is `ApplicationBuilder::withRouting()`'s own
  condition: when `then:` is a callable (a closure, an array callable, anything but `null`), Laravel ignores
  `using:` and builds `web:`, `api:` and `then:`, so Mapit does the same. A `using:` that is not a closure cannot
  be read, so the other arguments stand.
- **`RouteServiceProvider`**: a class in `app/Providers/` that extends the framework's `RouteServiceProvider`
  (any alias or class name). Reading starts at `boot()`, and at `map()` only when no `$this->routes()` call is found: Laravel's
  `loadRoutes()` runs the `routes()` callback when there is one, else `map()`. It follows `$this->routes(<closure>)`
  and the provider's own methods that they call (`$this->mapWebRoutes()`): a method nothing calls is not read. A
  method called inside a group is read in that group (its prefix, domain, name and middleware), with its own
  variables. A method that is already being read (a recursive call) is skipped, and one provider reads at most 500
  method calls, so methods that call each other many times cannot make a scan unbounded. Conditions and loops are
  not evaluated; their bodies are read as written.
  - It is read only when the app registers it: with `bootstrap/providers.php` or `config/app.php` present, the
    class must appear in one of them or in `bootstrap/app.php` (`withProviders()`); with neither file, no registry
    exists and it counts. A provider left behind by an upgrade does not add routes.
  - **If the provider has route calls, they replace the `routes/web.php` and `routes/api.php` convention** (a
    route or a route file it loads is a route call). The files it does not load are not read, and the middleware
    of its groups is `certain`, not `inferred`. A provider with none leaves the convention as it was.
  - With `withRouting(web:, api:)` as well (an app upgraded to Laravel 11), both are read; a route file that both
    load under the same group is one route.
- **A group kept in a variable** (`$admin = Route::middleware('admin')->prefix($prefix);` and later
  `$admin->name('admin.')->group(base_path('routes/admin.php'));`) is followed, in a provider and in a route file.
  Only a chain of group attributes (`prefix`, `name`, `as`, `domain`, `namespace`, `controller`, `middleware`,
  `withoutMiddleware`) is kept. When an `if` or a loop assigns the variable again, Mapit does not know which
  assignment runs, so the variable holds both and the file is read once under each: a route may then exist twice,
  on the two ids the two chains give. A variable set in another method or file is not visible, and a group closure
  sees only the variables it names in `use`.
- Domains and prefixes in these places follow the same rules as in a route file: a non-literal one is kept as
  the source says it, and a route under an unreadable prefix is matched by name only.

**A name that matches one definition read several times.** A route written once can exist as two or three nodes
(the two chains of a variable, a file loaded under two groups), so a link by its name matched several routes and
stayed unresolved. When every route a name matches is one definition (same file, line, registering call and name, differing only in
domain or prefix), the link gets an `inferred` edge to each, up to three (plan decisions 3 and 4); more than
three, or routes that are different definitions, stay unresolved. Links by URI are not split.

Not read: a provider outside `app/Providers/` (a module's), a `$this->booted(...)` callback, a route registered
by a package provider (runtime mode sees those), and the `$namespace` property of a provider (an action written as
`'Controller@method'` is assumed under `App\Http\Controllers`, as without a namespace).

## Amendment: relative links in Vue, React and Svelte (2026-12-20)

A literal target in a component that does not start with `/` (and is not empty or only a query) is resolved as a
relative href is above, against the routes that render the page: the same placeholder a Blade link gets, with
`meta.href` and `meta.relative` on the edge. `router.visit('x')`, `form.post('x')` and `<a use:inertia href="x">`
resolve as a browser does.

`<Link>`, `<Form>` and `use:inertia={{ href }}` rewrite the string before visiting it, and `@inertiajs/core` 2.0.15
to 3.9 sends a bare `settings` on `/admin/users` to `/admin/admin/settings`. Mapit does not read the installed
version. The destination drawn is the browser's, which is what the author meant, and it is `certain` only when every
version agrees: the href starts with `./` and has no `..`, or every base sits at the root (`/users`, not
`/admin/users`). Otherwise the edge is `inferred`.

A relative pattern (`` `orders/${id}` ``) is resolved against each base, then matched as other patterns are: one
`inferred` edge only when exactly one route fits, with `meta.relative` and `meta.base_route`. A pattern that starts
with a hole is skipped, because the hole may be a whole URL. A page with a `<base href>` gives no edge.

## Amendment: routes read under a condition (2026-12-22)

Mapit still reads every branch of an `if`, `elseif`, `else`, ternary or loop (a condition is never evaluated), so one
route definition can give two or three route nodes. Each route read under a condition now says why:

- `meta.condition`: the condition as the source writes it, on one line (`config('shop.beta')`). Nested conditions are
  joined with ` && `, outermost first, three at most. An `else` (and the chain a variable held before an `if`
  assigned it again) is written `! (cond)`, the `if` condition false; an `elseif` is its own condition. A loop gives `foreach (<expr> as ...)` or `while (<expr>)`.
- `meta.branch`: the branch of the last condition joined: `if`, `elseif`, `else`, `loop`, `after-if` for the chain a
  group variable held before an `if` assigned it again, or `after-loop` for one held before a loop (its text stays the
  loop header, not a negated expression).
- `meta.condition_site`: `{file, line}` of the outermost `if`. When the condition decides whether a route file loads
  (`if (...) { $this->mapPanelRoutes(); }`, an `if` in the `then:` closure of `withRouting()`), it is that `if`, not
  the route call inside the file.
- `meta.condition_kind`, decided by the syntax of the condition and never by a value: `request_host` (`$_SERVER`,
  `request()`, `Request::`, `$request->`, `url()->`, `app('request')`), `console` (`runningInConsole()`,
  `runningUnitTests()`, `PHP_SAPI`, `php_sapi_name()`), `env_config` (`env()`, `config()`, `app()->environment()`,
  `isLocal()`, `isProduction()`) or `other`. A mixed condition takes the first kind in that order. A helper function of
  the app (declared in a file `composer.json` autoloads) is followed one level when its body is a single `return`; a
  longer body is `other`.
- `meta.variants` and `meta.variant_of`: routes that are one definition (the same file, line, registering call and name; the call is told apart by its position in the file, so two routes written on one line are not variants and `/` under two prefixes is) read more
  than once get the count and the id of the one read first. An edge that a route name splits over such routes gets
  `meta.variants` too; it stays `inferred`.

A route read in the plain context has none of these. A route read both plain and under a condition is plain, because
it runs whatever the condition says; so is one read under every arm of one `if` chain: the `if`, each `elseif` and the `else` (a chain with an
arm missing is not, nothing may run). The ternary form `cond ? $this->mapA() : $this->mapB()` is read on both
sides, which it was not before. In runtime mode a booted route that matches a static route by id carries the same meta. Route ids do not change and `schema_version` stays 1.

A chain a variable held before an `if` assigned it again is read under the outer conditions it was made under and the
negation of the `if`: `config('a') && ! (config('b'))`. A mapper called under `if (x())` that holds a chain and assigns
it again under `if (x())` gives `x() && ! (x())`; before, a chain that already had outer conditions lost the negation and
was recorded as `x()` alone. The negation is written only when the assignment is directly in the arm of the one
condition that follows the outer ones; deeper (inside a further `if`, a `switch` or a `try` in the arm) the chain
keeps the conditions it had, because the negation of the last one is then not what decides it. No route is dropped:
the map shows the code as it is, so a route whose conditions hold a term and its negation (`x() && ! (x())`) is still
listed, with the condition it was read under (known issue R21).

Each arm of an `if` (`if`, `elseif`, `else`) starts from the variables as they were before the `if`: an arm never
runs after another arm, so it does not read what that arm assigned. Before, `if (a()) { $r = Route::prefix('q'); }
else { $r->group(...) }` read the `else` routes under `q` as well, under `a() && ! (a())`, a path no code takes. After the
`if`, a variable holds what any arm made of it, and a variable no arm touched stays as it was. Where one pass can run an arm
and a later pass another, or Mapit cannot tell, the arms stay in order as before: inside a loop, in a closure that takes
a variable by reference inside a loop, in a file that `include` or `require` loads (it runs in the scope of the code that
loads it), and in a whole file, method or closure body that holds a `goto` label, a `static` or
`global` variable, a reference (`=&`, `&$param`, `use (&$x)`) or a variable variable (found by searching the body,
nested closures included). Such a scope can still list a route no code path reads; losing a reachable one is the worse
error. A method called in a loop with none of those has its own variables, so its arms are read apart. Routes that were only reachable through such
an invented path (`q/...` in the example) are no longer listed; no route a code path reads is dropped. `switch` and
`try` blocks are still read in order (known issue R21 covers what that can still give).

The chain a variable held before an `if` that an arm assigns again is kept for after the `if` (as `after-if`, under the
negated condition). The arm itself does not read that copy: inside it the variable is the one the arm assigned. Before,
`if (a()) { $r = Route::prefix('q'); $r->group('a.php'); }` also read `a.php` under `p` and `! (a()) && a()`, a path no
code takes (an `elseif` arm gave `! (b) && b`). Only the invented path is no longer listed.
Where the assignment may not run (inside a `switch` or `try` in the arm) or the arm may run again (a loop, a `goto`, an
included file), the copy is still read in the arm, as before: a route that may be reachable is never dropped.

A condition that decides whether a route file loads is recorded with its site and kind and never evaluated: the
existing rule that `env()`, environment and request checks are not decided stands. A runtime scan runs from the command
line, where `$_SERVER['HTTP_HOST']` is not set and `request()` is built from the app URL, so a file guarded by a `request_host` condition is missing from it; the doctor says so
(`route_file_not_loaded_at_runtime`, below).

The doctor reports it: `route_file_not_loaded_at_runtime` (`medium`), runtime mode only. A route file whose every read is
guarded by conditions written outside the file (the ones that decide whether it loads, not the `if`s or loops inside it),
all of them `request_host` or `console`, and from which the runtime scan registered no route, is named with the condition
and the `if` that guards it (file and line). The check reads the condition from the source and the registered routes
from the graph; it never evaluates anything. A static scan reads every branch, so it reports nothing there; neither
does a file with a read guarded by `env_config` or `other` (the command line can satisfy those too), one that
registered at least one route, or one that is also loaded without a condition. `mapit:doctor` has no `--host`: the fix
is `mapit:scan --host=<host>`. When two files define the same URI, a booted route takes the static definition whose
action is the same, so the file that loaded is the one credited (route ids do not change).

### A route read under a condition and under its negation

A route can be read under `shop_enabled()` (the `if` that loads its file) and under `! (shop_enabled())` (the chain a
variable held before an inner `if` assigned it again). Taken at face value the route is registered only if the call
answers differently the second time. Mapit never evaluates a condition, so it keeps the route on the map exactly as
read and says so on the node: `meta.condition_conflict` (`condition`, `site`, `negation`, `negation_site`: the two
texts, each with the file and line of its `if`). Route ids and `schema_version` (1) do not change; no route is dropped.

The conflict is set only when Mapit can say the two conditions ask the same thing (`Routes\ConditionIdentity`): a
function, a static method or `$this->method()` with no arguments, `config()` or `env()` with literal arguments, and
`app()->environment()` with literal arguments, optionally negated or compared with `==`, `!=`, `===` or `!==` to a
literal. They are compared by the name PHP resolves them to, not by the printed text: the same written name in two
namespaces, or imported from two places, is two calls. A variable, a property, an array read, a call on a call, a call
with an argument that is not a literal, a call that changes between two reads (`now()`, `random_int()`, ...), `&&` and
`||` have no identity and are never compared. Loose and strict comparison are never mixed.

It is also left unset where Mapit's own reading of the path may be wrong. The negation `! (cond)` of the chain a
variable held before an `if` is a fact only when the assignment sits directly in that `if`'s arm: one more condition
than the chain was made under (the test `madeBeforeThisIf()` uses), outside a `switch`, `try` or loop, and not behind
an `elseif`. Otherwise the text stays as it was, but it has no identity and is never compared. A chain assigned, or
changed for after an `if`, inside a `switch`, a `try`, a loop or a scope read in order is `approximate`, and so is any
route read through it. Also left out: a booted runtime route and a vendor route. A route read twice, once with a
conflict and once without, has none: the clean read registers it.

## Consequences

- Ids of routes with a non-literal domain change once. Saved graphs and diffs that hold them will show
  those routes as removed and added.
- A big app may report more unresolved links than before: a nav link in a layout that is used under
  many prefixes is unresolved when more than three bases give different routes. That is the honest result.
- `<base href>`, `URL::forceRootUrl`, route registration order, a literal against a route parameter
  (known issue U3) and reading `.env` beyond `APP_URL` stay out of scope.
- The change is made in a series of small pull requests. Until the last one, a scan does not match the
  fixture's `EXPECTED.md`; its section "What a scan still gets wrong" says what remains.
