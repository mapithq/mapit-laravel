# 0037. Rendered fragments, script requests and the app's own view and route helpers

Status: accepted. The first part (app view and route helpers), "Rendered fragments" (step 3 of the plan) and
"`renders` from a service" (step 4) are built. The sections from "Script requests" to "The viewer and `mapit:impact`"
are decided and **not built yet**: the
[`fragments` fixture](../../tests/Fixtures/apps/fragments/EXPECTED.md) states what a scan must find once they are.
They come from `docs/plans/2026-12-14-rendered-view-responses.md` and the owner's decisions on it
(2026-12-14 and 2026-12-15).

## Context

Many apps wrap `view()` and `route()` in their own global functions:

```php
function shopView(string $view, $data = [], $mergeData = []) { return view('panel.' . $view, $data, $mergeData); }

function shopRoute($route, $parameters = [], bool $absolute = true): string {
    $route = Str::startsWith($route, panelGuard() . '.') ? str_replace(panelGuard() . '.', '', $route) : $route;
    $route = panelGuard() . '.' . $route;

    return Route::has($route) ? route($route, $parameters, $absolute) : '';
}
```

Mapit did not follow them. A controller that returns `shopView('orders.index')` had no `renders` edge, so Trace showed no
route or service for that page. A link written `{{ shopRoute('orders.update', $order) }}` had no target (`POST:?`).
Counts from one real app, read by the code of this decision in static mode (the app is not named in the repository): two `route()`
wrappers called with a literal name 1,047 times in 242 view files, and two `view()` wrappers called 60 times in classes under `app/`
(55 with a literal name).

## Decision

**What is a wrapper.** A function declared in a file that `composer.json` lists in `autoload.files` (or `autoload-dev.files`; not in
`vendor/`), found by its name, with no app-specific names. It is read, never run. Its body is plain assignments and one `return`,
and the first argument of the `view()` / `route()` call in that `return` is, in order:

- literals: a string, a zero-argument app function whose whole body is `return '<literal>';` (one level), or
  `config('key', '<literal>')` / `env('KEY', '<literal>')` (the default is the value; the function may also return that call;
  `env()` is read like `config()` because a real app used it for its prefix; the edge is `inferred` anyway);
- then the first parameter of the function, either as it is or after
  `Str::startsWith($p, P) ? str_replace(P, R, $p) : $p` (or `str_starts_with`), where `P` is also the literal prefix that is added back.

A `route()` wrapper may be `Route::has(<same name>) ? route(<name>, ...) : ''`. The parameter handed on as the second argument of
`route()` is the route's parameters. Anything else is not a wrapper: a condition, a second statement that is not an assignment,
a call on the name (`strtoupper($name)`), text after the name, `->with()` after `view()`, a function declared twice, a variadic or
by-reference first parameter. A call to such a function is left as it is today.

**The name for a call.** Only a call whose first argument is one string literal is read; any other argument leaves the call as
today (a controller gives no edge, a Blade target is dynamic). The name is computed as the code would run for that literal: with the
strip step, a name that already has the prefix keeps it once. A strip step that puts a space in the name
(`str_replace('panel.', ' ', ...)` gives `panel. orders.show`) builds a name that is computable but that no route can have: Laravel
looks route names up exactly, so the link in the app is empty (`Route::has()` is false) or `route()` throws. That is a dead link in the app,
not a gap in Mapit. No edge is drawn, and the element says `target_reason: strip_leaves_space`.

**Confidence and meta.**
- `renders` from a `view()` wrapper: `certain` when the wrapper is exactly one `return view('<literal>' . $name, ...)` or `return view($name, ...)`
  (what the code states), `inferred` for any other wrapper (a prefix from a function or from `config()`, a local assignment, the strip step).
- `navigates_to` / `submits_to` from a `route()` wrapper: always `inferred`, because the name is built by app code that may change.
  The resolver keeps it `inferred` when it finds the route by name.
- Every such edge has `meta.via: helper:<function>` (the function as declared). An edge from a ternary whose branches call wrappers also has `meta.ternary: true`.
- A wrapper that checks `Route::has($n) ? route($n) : ''` gives an empty link for a missing route, so the page still renders: its edges
  have `meta.guarded: true` and `mapit:doctor` does not report `broken_link` for them. An unguarded wrapper (`return route('panel.' . $name)`)
  throws `RouteNotFoundException` for a missing route, so its edge is reported like a literal `route()`. Doctor does not report the
  `strip_leaves_space` case (no edge); whether it should is open (answered in the amendment below).

**Ids.** A `ui_element` id contains its target, so an element that had no target (`...:POST:?`) now has the route name
(`...:POST:panel.orders.update`), as it would for a literal `route('panel.orders.update')`. A node or an edge that does not call a wrapper keeps its id. `schema_version`
stays 1.

## Decisions of the owner (2026-12-14)

- `env('KEY', '<literal>')` is a prefix source like `config('key', '<literal>')`; the edges stay `inferred`.
- A `ui_element` id carries the route name a wrapper builds, as for a literal `route()`. An element that calls no wrapper keeps its id.
- A wrapper name that no route has stays an `inferred` `route:?:` placeholder. The placeholder tells two cases apart:
  a name that was computed but no route was read (`reason: computed_no_route` in `metadata.unresolved[].target`, only when every
  reference to the name came from a wrapper; a name that a literal `route()` also uses has no reason, and the placeholder node never has one), and a call whose name could not be computed (`meta.target_reason` and `meta.target_via` of the
  element: `non_literal_argument`, `no_argument`, `prefix_unreadable`, `strip_leaves_space`). A function whose shape is a wrapper
  but whose prefix is not readable (a call, a property) is therefore known as a wrapper that gives no name; any other function is not.

## Consequences

- Where a wrapper is read, the controller reaches its page and the button reaches its route, so Trace shows route, services and models for these pages.
- The prefix of a route wrapper is a reading of the code, not a fact, hence `inferred`; a wrong guess shows as an unresolved placeholder, not as a wrong link.
- A name no route has stays a `route:?:` placeholder (`inferred`) and is listed in `metadata.unresolved`. On the app measured for this
  decision, in static mode, the routes of one area of the app were not in the graph (they are registered only behind a request check), so
  every wrapper link stayed a placeholder: the link gets its target as soon as those routes are read (plan open question 1).
- Cost: `composer.json` and the autoloaded files are parsed once per extractor that walks controllers or Blade.

## Not done

- Wrappers that are methods (`$this->view('x')`, a base controller method), macros, or functions in files Composer does not autoload.
- Names that are not one literal (`shopView($name)`, `shopView("orders.{$type}")`): they stay unresolved, as `view($name)` does.
- Wrappers that choose between several names, or that call another wrapper.
- A route name parameter that is not the first parameter.

## Amendment: a dead name from a strip step is reported (plan: wrapper follow-ups, part a)

The first version left open whether a `strip_leaves_space` name should be reported. It is now, because Laravel looks route names up
exactly: `panel. orders.show` never exists, so the link is dead in the app whatever Mapit reads.

- `NameWrapper::deadName()` returns the name as built. The element's target stays dynamic (`strip_leaves_space`, id still `...:?`,
  no edge) but keeps that name in its value, and the element's meta gains `target_name` (the built name), `target_call` (the call as
  written), `target_wrapper_at` (`file:line` of the wrapper) and `target_guarded` (when the wrapper checks `Route::has()`).
- `mapit:doctor` (`broken_link`) reads those off the element: an unguarded wrapper is `high` ("so the page fails to render"), the same
  as a literal `route()` to a missing name; a guarded one is `medium` (owner decision, 2026-12-15): the page renders, the link is empty.
- An app that passed `mapit:doctor` because of this gap can now exit 1: an unguarded dead name is a real `RouteNotFoundException`.

# Rendered views and the pages that fetch them

Many pages load HTML or data from a route by script (`$.get`, `fetch`, `axios`, `$.ajax`, `.load`, DataTables), and
the action turns a view into a string. A scan has the action's `renders` edge but not the request, so the buttons of
the fetched view are not under the page that shows them. Precision over recall: an edge is `certain` only when the
code states it, `inferred` for a URL pattern or a loose selector, and absent for a name or URL held in a variable.
Everything is additive and `schema_version` stays 1.

## Rendered fragments

| `renders` meta | When |
|---|---|
| `fragment: true` | the view is turned into a string in the same expression: `->render()`, `->toHtml()`, `->renderSections()`, `->fragment()`, `->fragments()`, a `(string)` cast or concatenation (`.` and `.=`). `->with…()` and `->nest()` may come between |
| `blade_fragment` | the `@fragment` name of `->fragment('rows')` |
| `via: view()->first` | `view()->first([...])`. Only the views of the list that exist get an edge, each `inferred`, as for `@componentFirst` |

One edge stands for every render of a view by one method, so `fragment` and `blade_fragment` are written only when
all of them agree (the rule `includes` meta already follows). `response()->view()` and a returned `view()` are full
responses. `fragmentIf()` and `fragmentsIf()` give no `fragment` (decided 2026-12-27): with a false condition they
return the whole view. Neither does a view held in a variable and rendered later, or one that passes through a call
Mapit does not know to hand the view back. PHP interpolation starts with a variable, so a `view()` call cannot be
interpolated. A wrapper call (`shopView('cart')->render()`) keeps its `via: helper:<function>`. No new
`metadata.unresolved` entry: a view name built at run time stays a known limit.

## `renders` from a service

A service method that renders a view (`return view('x')->render()`) is a fact, so `renders` may start at a
`service`, with `meta.from_method`. A trace reaches it only through the `calls` edge to that method
([section 9](../graph-schema.md#9-tracing-method-aware)). This includes a service that only an artisan command
calls. A `renders` edge from a command, job, listener, mailable or notification itself stays out.

`mapit:impact` lists the page an affected service method renders, as it does for an affected controller action
(ADR 0033): only the renders of that method, or all of them when the service as a whole is the target.

## Script requests

A request in an inline `<script>` is a `ui_element` of kind `script`, with a `contains` edge from its page. Not
read: a script whose `type` is not JavaScript (`text/template`), one with `src`, `@verbatim` blocks, comments and
strings. Blade echoes are swapped for same-length placeholders before the JavaScript is tokenised, so offsets and
lines stay exact, and an echo in URL position goes through the same parser as a link (route wrappers included).

- **Id:** `ui_element:<view>:script:<METHOD>:<target>`, `~2` for a repeat. The target is the route name, else the
  literal URI or pattern (`/orders/{}/modal`), else `?`.
- **Meta:** `kind: script`, `client` (`jquery`, `fetch`, `axios`, `datatables`), `target_kind` (`literal`,
  `pattern`, `asset`), `function` (the enclosing named function), `method_guessed` when the verb is not a literal
  and GET is assumed. **Label:** `GET orders.rows`, or the function name.
- **Edge:** `navigates_to` for GET, `submits_to` otherwise, `meta.via: script`; a more precise reading replaces it
  (`url-pattern`, `helper:<function>`, `relative` and the other values of ADR 0034). A route name and a literal
  path are `certain`, as for a link; a URL with `${}` or a concatenation is `inferred` and needs exactly one route.
  Literal paths, relative paths, asset files (ADR 0041), domains and missing routes (`broken_link`, ADR 0042)
  follow the rules of links.

| URL as written | Target |
|---|---|
| `"{{ route('orders.data') }}"` | the name |
| `'{{ route('orders.approve', ':id') }}'.replace(':id', id)` | the name; the placeholder is a parameter |
| `"{{ shopRoute('rows') }}"` | the name the wrapper builds, `inferred`, guarded as above |
| `"{{ url('/orders') }}"`, `'/orders'` | literal URI |
| `'/orders/' + id`, `` `/orders/${id}/approve` `` | pattern |
| `"{{ route('orders.show', '') }}/" + id` | none, `route_with_suffix` |
| a variable, `$(this).data('url')`, `$(el).attr('href')` | none, `variable` |

A request whose URL gives no target is still an element, with `?` and `meta.target_reason` (`variable`,
`route_with_suffix`, `template_literal`, `concatenation`): a linked button should show that it calls the server.
Name targets land first. Until literal paths and patterns get their edge, they keep their URI in the id, so it
does not change later, and carry `target_reason: uri_matching_pending`.

## Script handlers

An element that a handler binds gets a `triggers` edge to the `script` element of the request the handler makes, so
Trace goes button, request, route. `triggers` may then run from a `ui_element` to a `ui_element`, only one with
`meta.kind: script`.

- **Forms read:** jQuery `.on()`, `.click()`, `.submit()`, `.change()`, delegated `.on(event, selector, fn)`,
  `addEventListener` and `on<event> =` on `getElementById` / `querySelector`, `querySelectorAll(...).forEach`, and an
  `onclick` attribute. Events `click`, `submit`, `change`; others are counted.
- **Body:** a request belongs to the innermost handler that contains it. One level of calls to a function of the
  same view is followed (`via: function:<name>`); two levels, or two functions of one name, give no link.
- **Selectors:** `#id` is `certain`; classes (at most 5 matches), attributes, descendant selectors (last part only,
  `selector_partial`) and delegated selectors are `inferred`. `:not()`, other pseudo-classes and operators, variables
  and concatenations give nothing.
- **Where:** the same view first; then the views it directly includes, and for `onclick` the views that include it.
  Never a layout. These links are `inferred` with `cross_view`.
- **Forms:** a submit handler adds `triggers` from the form's submit buttons (or the `form` element). The HTML
  `submits_to` stays. A request whose URL is the form's own action takes that target, `inferred`, `via: form-action`.
- **Elements:** script buttons already exist (ADR 0039). Elements that exist only because a handler names them
  (`<a href="#">`, `<a>` without a real `href`, any other tag with a matched selector or a linking `onclick`) use the
  same id rule (modal target, else own `#id`, else `?`) and `handler: script`, and are numbered after the elements a
  scan has today, so no id changes. A tag that no handler links is not an element.
- **Edge meta:** `event`, `selector`, `delegated`, `via` (`handler`, `onclick`, `function:<name>`, `form-submit`,
  `datatables`), `prevent_default`, `cross_view`. Evidence is the binding line, then the request line.
- **Counts:** each page gets `meta.script_handlers`, outcomes to counts. A handler Mapit cannot read is not an app
  defect, so `mapit:doctor` reports nothing about it.

## DataTables

`.DataTable()`, `.dataTable()` and `new DataTable()` with a literal options object: `ajax` (a string, or `url` with
`type` / `method`) and the legacy `sAjaxSource` / `sServerMethod` are a `script` element (`client: datatables`,
`purpose: data`, `server_side`, `legacy_api`). The `<table>` the selector matches is an element of kind `table`,
method `JS`, labelled by its `<caption>`, `aria-label`, else `table #<id>`, with `triggers` (`via: datatables`,
`event: load`). An `ajax` function or variable, or options in a variable, give no request and are counted
(`datatables_unreadable`).

## The viewer and `mapit:impact`

- A `renders` edge is not a leaf when it has `fragment` without `blade_fragment`, or when the trace reached its
  route through a `script` element: then the view's `contains` and `includes` are followed. A full page reached by
  an `<a href>` stays a leaf. Walking backwards (impact) mirrors this.
- A page whose `renders` edges all have `fragment` (at least one) is a part (ADR 0031), listed under
  "Layouts & components".
- A `script` element that an element of the same page `triggers` is shown under that element, not also directly
  under the page. A JS button with a `triggers` edge is shown even when "Script buttons" is off.
- The detail text says "rendered to a string" and "loaded by script".

## Not done

Out of scope: external `.js` files, selectors or URLs held in variables, more than one level of function calls,
handlers in layouts, `table.ajax.url(...).load()`, `Blade::render()` in a controller, mail and notification views,
and a literal bound to an app method's parameter (`$this->partial('x')`, moved to the wrapper follow-ups plan).

## Open points (to decide before the step that needs them)

2. **Buttons ADR 0039 leaves out** (no text, `title` or `aria-label`; close buttons; `$attributes`) that a handler
   links. Proposed: an icon-only button or a close button becomes an element once a handler links it; a component's
   `$attributes` button stays out.
3. **A URL that starts with a hole** (`` `${base}/rows` ``). The pattern matcher would let the hole stand for one
   segment of any route. Proposed: no pattern, `?` with `template_literal` or `concatenation`.
4. **A pattern that fits several routes or none.** Proposed: no edge, and the element says
   `target_reason: pattern_not_unique` in place of `uri_matching_pending`.

## Consequences

- Pages with many requests get more elements; a data-only endpoint adds one that opens nothing.
- A literal path in a script that no route has becomes a `broken_link` (`high`), so `mapit:doctor` can start to
  fail for an app that passed.
- A view turned into a string for something else (a PDF, a cached page) is also marked `fragment`.
- A relative link inside a fetched view is still resolved against the route that renders it, not the page that
  shows it (ADR 0034).
