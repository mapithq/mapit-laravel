# `fragments` fixture: rendered views and script requests (ground truth)

An invented shop whose pages fetch HTML and data from its routes by script, and whose actions turn views into
strings. It is the contract for the rendered view sections of
[ADR 0037](../../../../docs/decisions/0037-rendered-fragments-and-script-requests.md).

**Written by hand** from the source of this folder, applying the rules of the ADR. Paths are relative to this
folder. `file:line` references are checked by `tests/Unit/Fixtures/FragmentsFixtureTest.php`: if you edit the
fixture, update the lines here in the same change.

**This is the final result, not today's.** Step 3 is built. A scan today has no `renders` edge from a service, and
no `script` element, `table` element or `triggers` edge to an element. Each section names the step that delivers
it, by its number in the plan's PR table:

| Step | Delivers |
|---|---|
| 3 | `meta.fragment`, `meta.blade_fragment`, `view()->first()` |
| 4 | `renders` from a service |
| 5 | `script` elements, and their edges when the target is a route name |
| 6 | `triggers` edges to `script` elements, and the elements that only a handler names |
| 7 | DataTables requests and `table` elements |
| 8 | edges of literal paths, relative paths and URL patterns |
| 9 | Trace, parts and impact rules in the viewer and `mapit:impact` |
| 10 | scored accuracy test |

Ids are short below: `ca:` stands for `controller_action:App\Http\Controllers\`, `ui:` for `ui_element:`, and
`script:`, `link:`, `button:`, `table:` are the middle of an element id (`ui:<view>:<kind>:<METHOD>:<target>`).

## `renders` edges (steps 3 and 4)

A blank meta cell means the edge has neither `fragment` nor `blade_fragment`.

| from | page | confidence | meta | evidence | step |
|---|---|---|---|---|---|
| `ca:OrderController@index` | `orders.index` | certain | | `app/Http/Controllers/OrderController.php:16` | today |
| `ca:OrderController@show` | `orders.show` | certain | | `app/Http/Controllers/OrderController.php:21` | today |
| `ca:OrderController@rows` | `orders.partials.rows` | certain | `fragment` | `app/Http/Controllers/OrderController.php:31` | 3 |
| `ca:OrderController@row` | `orders.partials.row` | certain | `fragment` | `app/Http/Controllers/OrderController.php:36` | 3 |
| `ca:OrderController@make` | `orders.partials.made` | certain | `fragment` | `app/Http/Controllers/OrderController.php:41` | 3 |
| `ca:OrderController@modal` | `orders.partials.modal` | certain | | `app/Http/Controllers/OrderController.php:46` | today |
| `ca:OrderController@first` | `orders.partials.summary` | inferred | `fragment`, `via: view()->first` | `app/Http/Controllers/OrderController.php:51` | 3 |
| `ca:OrderController@section` | `orders.index` | certain | `fragment`, `blade_fragment: table` | `app/Http/Controllers/OrderController.php:56` | 3 |
| `ca:OrderController@cast` | `orders.partials.cast` | certain | `fragment` | `app/Http/Controllers/OrderController.php:61` | 3 |
| `ca:OrderController@html` | `orders.partials.html` | certain | `fragment` | `app/Http/Controllers/OrderController.php:66` | 3 |
| `ca:OrderController@both` | `orders.show` | certain | | `app/Http/Controllers/OrderController.php:72` | 3 |
| `ca:OrderController@viaWrapper` | `shop.cart` | certain | `fragment`, `via: helper:shopView` | `app/Http/Controllers/OrderController.php:90` | 3 |
| `ca:OrderController@conditional` | `orders.index` | certain | | `app/Http/Controllers/OrderController.php:125` | 3 |
| `ca:OrderController@conditionals` | `orders.index` | certain | | `app/Http/Controllers/OrderController.php:130` | 3 |
| `service:App\Services\OrderHtml` | `orders.partials.service-row` | certain | `fragment`, `from_method: row` | `app/Services/OrderHtml.php:11` | 4 |
| `service:App\Services\OrderHtml` | `orders.partials.export` | certain | `fragment`, `from_method: export` | `app/Services/OrderHtml.php:16` | 4 |

`both` renders `orders.show` twice, once into a string (`app/Http/Controllers/OrderController.php:72`) and once as
the response (`app/Http/Controllers/OrderController.php:75`). One edge stands for both, and `fragment` is written
only when every render of the edge is a fragment. `export` is called only by the `orders:export` command.
`conditional` and `conditionals` use `fragmentIf()` and `fragmentsIf()`, which return the whole view when the
condition is false, so their edges have no `fragment`.
The seven `Route::view` routes of `routes/web.php` keep their `renders` edges, unchanged.

## `script` elements and their route edges (steps 5 and 8)

`navigates_to` for GET, `submits_to` otherwise. `meta.via` is `script`, unless a more precise reading applies
(`helper:<function>`, `url-pattern`, `relative`). A dash is no edge.

| id | route | confidence | meta | evidence | step |
|---|---|---|---|---|---|
| `ui:layouts.app:script:POST:orders.approve` | `orders.approve` | certain | | `resources/views/layouts/app.blade.php:7` | 5 |
| `ui:orders.index:script:GET:orders.rows` | `orders.rows` | certain | `function: loadRows`, `client: jquery` | `resources/views/orders/index.blade.php:13` | 5 |
| `ui:orders.index:script:GET:/orders/row` | `orders.row` | certain | `client: fetch`, `target_kind: literal` | `resources/views/orders/index.blade.php:16` | 8 |
| `ui:orders.index:script:POST:orders.approve` | `orders.approve` | certain | `client: axios` | `resources/views/orders/index.blade.php:17` | 5 |
| `ui:orders.index:script:GET:/orders/{}/modal` | `orders.modal` | inferred | `via: url-pattern`, `target_kind: pattern` | `resources/views/orders/index.blade.php:18` | 8 |
| `ui:orders.index:script:GET:?` | - | | `target_reason: variable` | `resources/views/orders/index.blade.php:19` | 5 |
| `ui:orders.index:script:POST:orders.approve~2` | `orders.approve` | certain | | `resources/views/orders/index.blade.php:22` | 5 |
| `ui:orders.list:script:POST:orders.approve` | `orders.approve` | certain | `function: approveOrder` | `resources/views/orders/list.blade.php:15` | 5 |
| `ui:orders.inline:script:POST:orders.approve` | `orders.approve` | certain | `function: approveOrder` | `resources/views/orders/inline.blade.php:7` | 5 |
| `ui:orders.inline:script:POST:orders.cancel` | `orders.cancel` | certain | `function: cancelOrder` | `resources/views/orders/inline.blade.php:11` | 5 |
| `ui:orders.listeners:script:POST:orders.approve` | `orders.approve` | certain | | `resources/views/orders/listeners.blade.php:10` | 5 |
| `ui:orders.listeners:script:POST:orders.cancel` | `orders.cancel` | certain | | `resources/views/orders/listeners.blade.php:14` | 5 |
| `ui:orders.listeners:script:POST:orders.approve~2` | `orders.approve` | certain | | `resources/views/orders/listeners.blade.php:18` | 5 |
| `ui:orders.listeners:script:POST:orders.cancel~2` | `orders.cancel` | certain | | `resources/views/orders/listeners.blade.php:21` | 5 |
| `ui:orders.listeners:script:GET:orders.data` | `orders.data` | certain | | `resources/views/orders/listeners.blade.php:24` | 5 |
| `ui:orders.form:script:POST:orders.approve` | `orders.approve` | inferred | `via: form-action` on the element | `resources/views/orders/form.blade.php:9` | 6 |
| `ui:orders.urls:script:GET:orders.data` | `orders.data` | certain | | `resources/views/orders/urls.blade.php:2` | 5 |
| `ui:orders.urls:script:POST:orders.approve` | `orders.approve` | certain | | `resources/views/orders/urls.blade.php:3` | 5 |
| `ui:orders.urls:script:POST:orders.cancel` | `orders.cancel` | certain | | `resources/views/orders/urls.blade.php:4` | 5 |
| `ui:orders.urls:script:GET:orders.rows` | `orders.rows` | inferred | `via: helper:shopRoute` | `resources/views/orders/urls.blade.php:5` | 5 |
| `ui:orders.urls:script:GET:/orders` | `orders.index` | certain | | `resources/views/orders/urls.blade.php:6` | 8 |
| `ui:orders.urls:script:GET:/orders/data` | `orders.data` | certain | | `resources/views/orders/urls.blade.php:7` | 8 |
| `ui:orders.urls:script:POST:/orders/{}/approve` | `orders.approve` | inferred | `via: url-pattern` | `resources/views/orders/urls.blade.php:8` | 8 |
| `ui:orders.urls:script:POST:/orders/{}/cancel` | `orders.cancel` | inferred | `via: url-pattern` | `resources/views/orders/urls.blade.php:9` | 8 |
| `ui:orders.urls:script:GET:/orders/{}` | - | | several routes fit | `resources/views/orders/urls.blade.php:10` | 8 |
| `ui:orders.urls:script:GET:?` | - | | `target_reason: route_with_suffix` | `resources/views/orders/urls.blade.php:11` | 5 |
| `ui:orders.urls:script:GET:?~2` | - | | `target_reason: variable` | `resources/views/orders/urls.blade.php:12` | 5 |
| `ui:orders.urls:script:GET:?~3` | - | | `target_reason: variable` | `resources/views/orders/urls.blade.php:13` | 5 |
| `ui:orders.urls:script:GET:?~4` | - | | `target_reason: variable` | `resources/views/orders/urls.blade.php:14` | 5 |
| `ui:orders.urls:script:GET:orders.make` | `orders.make` | certain | `method_guessed` | `resources/views/orders/urls.blade.php:15` | 5 |
| `ui:orders.urls:script:GET:/rows` | `orders.rows` | as a relative link | `via: relative` | `resources/views/orders/urls.blade.php:16` | 8 |
| `ui:orders.urls:script:GET:/reports/daily` | placeholder | inferred | no such route: `broken_link` | `resources/views/orders/urls.blade.php:17` | 8 |
| `ui:orders.urls:script:GET:/files/orders.json` | - | | `target_kind: asset` (ADR 0041) | `resources/views/orders/urls.blade.php:18` | 8 |
| `ui:orders.decoys:script:POST:orders.approve` | `orders.approve` | certain | | `resources/views/orders/decoys.blade.php:19` | 5 |
| `ui:orders.decoys:script:POST:orders.approve~2` | `orders.approve` | certain | | `resources/views/orders/decoys.blade.php:21` | 5 |
| `ui:orders.decoys:script:POST:orders.approve~3` | `orders.approve` | certain | | `resources/views/orders/decoys.blade.php:23` | 5 |
| `ui:orders.decoys:script:POST:orders.approve~4` | `orders.approve` | certain | | `resources/views/orders/decoys.blade.php:24` | 5 |
| `ui:orders.decoys:script:POST:orders.approve~5` | `orders.approve` | certain | | `resources/views/orders/decoys.blade.php:25` | 5 |
| `ui:orders.decoys:script:POST:orders.approve~6` | `orders.approve` | certain | `function: second` | `resources/views/orders/decoys.blade.php:28` | 5 |
| `ui:orders.decoys:script:POST:orders.approve~7` | `orders.approve` | certain | `function: again` | `resources/views/orders/decoys.blade.php:31` | 5 |
| `ui:orders.decoys:script:POST:orders.cancel` | `orders.cancel` | certain | `function: again` | `resources/views/orders/decoys.blade.php:32` | 5 |
| `ui:orders.decoys:script:POST:orders.cancel~2` | `orders.cancel` | certain | | `resources/views/orders/decoys.blade.php:39` | 5 |
| `ui:orders.decoys:script:GET:orders.data` | `orders.data` | certain | | `resources/views/orders/decoys.blade.php:43` | 5 |
| `ui:orders.decoys:script:POST:orders.cancel~3` | `orders.cancel` | certain | | `resources/views/orders/decoys.blade.php:54` | 5 |

Before step 8 the literal and pattern targets keep the same ids, have no edge and carry
`target_reason: uri_matching_pending`. Every element above has a `contains` edge from its page.

## Elements that only a handler names (step 6)

They do not exist today. Elements a scan already has keep their ids; these are numbered after them.

| id | tag | evidence |
|---|---|---|
| `ui:orders.inline:link:JS:?` | `<a href="#">` | `resources/views/orders/inline.blade.php:1` |
| `ui:orders.inline:button:JS:?` | `<i>` | `resources/views/orders/inline.blade.php:2` |
| `ui:orders.partials.inline-row:link:JS:?` | `<a href="javascript:...">` | `resources/views/orders/partials/inline-row.blade.php:1` |
| `ui:orders.listeners:button:JS:#only-approved` | `<input type="checkbox">` | `resources/views/orders/listeners.blade.php:5` |

## `triggers` edges to a `script` element (step 6)

| element | script element | confidence | meta | bound at | request at |
|---|---|---|---|---|---|
| `ui:orders.index:button:JS:#approve-btn` | `orders.index:script:POST:orders.approve~2` | certain | `event: click`, `selector: #approve-btn`, `via: handler` | `resources/views/orders/index.blade.php:21` | `resources/views/orders/index.blade.php:22` |
| `ui:orders.list:button:JS:?` | `orders.list:script:POST:orders.approve` | inferred | `delegated`, `via: function:approveOrder` | `resources/views/orders/list.blade.php:10` | `resources/views/orders/list.blade.php:15` |
| `ui:orders.partials.list-row:button:JS:?` | `orders.list:script:POST:orders.approve` | inferred | `delegated`, `cross_view` | `resources/views/orders/list.blade.php:10` | `resources/views/orders/list.blade.php:15` |
| `ui:orders.inline:link:JS:?` | `orders.inline:script:POST:orders.approve` | certain | `via: onclick` | `resources/views/orders/inline.blade.php:1` | `resources/views/orders/inline.blade.php:7` |
| `ui:orders.inline:button:JS:?` | `orders.inline:script:POST:orders.cancel` | certain | `via: onclick` | `resources/views/orders/inline.blade.php:2` | `resources/views/orders/inline.blade.php:11` |
| `ui:orders.partials.inline-row:link:JS:?` | `orders.inline:script:POST:orders.cancel` | inferred | `via: onclick`, `cross_view` | `resources/views/orders/partials/inline-row.blade.php:1` | `resources/views/orders/inline.blade.php:11` |
| `ui:orders.listeners:button:JS:#approve-one` | `orders.listeners:script:POST:orders.approve` | certain | `event: click` | `resources/views/orders/listeners.blade.php:9` | `resources/views/orders/listeners.blade.php:10` |
| `ui:orders.listeners:button:JS:?` | `orders.listeners:script:POST:orders.cancel` | inferred | `selector: .cancel` | `resources/views/orders/listeners.blade.php:13` | `resources/views/orders/listeners.blade.php:14` |
| `ui:orders.listeners:button:JS:#approve-two` | `orders.listeners:script:POST:orders.approve~2` | certain | | `resources/views/orders/listeners.blade.php:17` | `resources/views/orders/listeners.blade.php:18` |
| `ui:orders.listeners:button:JS:#cancel-one` | `orders.listeners:script:POST:orders.cancel~2` | certain | | `resources/views/orders/listeners.blade.php:21` | `resources/views/orders/listeners.blade.php:21` |
| `ui:orders.listeners:button:JS:#only-approved` | `orders.listeners:script:GET:orders.data` | certain | `event: change` | `resources/views/orders/listeners.blade.php:23` | `resources/views/orders/listeners.blade.php:24` |
| `ui:orders.form:button:POST:orders.approve` | `orders.form:script:POST:orders.approve` | certain | `event: submit`, `via: form-submit`, `prevent_default` | `resources/views/orders/form.blade.php:7` | `resources/views/orders/form.blade.php:9` |
| `ui:orders.decoys:button:JS:#inner` | `orders.decoys:script:POST:orders.cancel~2` | certain | | `resources/views/orders/decoys.blade.php:38` | `resources/views/orders/decoys.blade.php:39` |
| `ui:orders.decoys:button:JS:#mini` | `orders.decoys:script:POST:orders.cancel~3` | certain | | `resources/views/orders/decoys.blade.php:54` | `resources/views/orders/decoys.blade.php:54` |

The submit button of `orders.form` also keeps its `submits_to` edge to `orders.approve`
(`resources/views/orders/form.blade.php:1`).

`meta.script_handlers` of `page:orders.decoys`:

| outcome | count | where |
|---|---|---|
| `linked` | 2 | `resources/views/orders/decoys.blade.php:38`, `resources/views/orders/decoys.blade.php:54` |
| `unmatched_selector` | 1 | `resources/views/orders/decoys.blade.php:19` |
| `dynamic_selector` | 1 | `resources/views/orders/decoys.blade.php:21` |
| `variable_receiver` | 1 | `resources/views/orders/decoys.blade.php:23` |
| `unsupported_selector` | 1 | `resources/views/orders/decoys.blade.php:24` |
| `too_many_matches` | 1 | `resources/views/orders/decoys.blade.php:25` |
| `deep_call` | 1 | `resources/views/orders/decoys.blade.php:29` |
| `ambiguous_function` | 1 | `resources/views/orders/decoys.blade.php:33` |
| `no_request` | 2 | `resources/views/orders/decoys.blade.php:8`, `resources/views/orders/decoys.blade.php:37` |
| `other_event` | 1 | `resources/views/orders/decoys.blade.php:43` |

`$('#fire').click()` (`resources/views/orders/decoys.blade.php:35`) binds nothing and is not counted.

## DataTables (step 7)

The request is a `script` element with `client: datatables` and `purpose: data`. The `<table>` is an element of
kind `table` with a `triggers` edge to it (`via: datatables`, `event: load`), `certain` here because each is
named by its `#id`.

| table element | label | script element | route | meta | evidence |
|---|---|---|---|---|---|
| `ui:orders.tables:table:JS:#orders-table` | Orders | `orders.tables:script:GET:orders.data` | `orders.data` | `server_side` | `resources/views/orders/tables.blade.php:7` |
| `ui:orders.tables:table:JS:#lines-table` | Order lines | `orders.tables:script:POST:orders.approve` | `orders.approve` | | `resources/views/orders/tables.blade.php:8` |
| `ui:orders.tables:table:JS:#history-table` | table #history-table | `orders.tables:script:GET:orders.rows` | `orders.rows` | | `resources/views/orders/tables.blade.php:9` |
| `ui:orders.tables:table:JS:#legacy-table` | table #legacy-table | `orders.tables:script:GET:orders.make` | `orders.make` | `server_side`, `legacy_api` | `resources/views/orders/tables.blade.php:10` |

`page:orders.decoys` counts `datatables_unreadable: 2`: `ajax` is a function
(`resources/views/orders/decoys.blade.php:45`) and the options are a variable
(`resources/views/orders/decoys.blade.php:46`). The client-side table
(`resources/views/orders/decoys.blade.php:47`) gives nothing. None of the three is a `table` element.

## Trace, parts and impact (step 9)

- Trace of `page:orders.index` reaches, through a script element, its route and its action, the `Approve` buttons
  of `orders.partials.rows`, `orders.partials.row` and `orders.partials.modal`, and the link of
  `orders.partials.badge`. `modal` is a full response: it opens because a script element led to it.
- Trace of `ui:orders.index:button:JS:#approve-btn` reaches `table:orders`. Its script element is shown under the
  button only, not also directly under the page.
- The `orders.show` link of `orders.index` is an `<a href>`: `page:orders.show` stays a leaf.
- A route reached without a script element does not open a `renders` edge that has `blade_fragment`
  (`orders.section`).
- Parts: `orders.partials.rows`, `.row`, `.made`, `.summary`, `.cast`, `.html`, `.service-row`, `.export` and
  `shop.cart`, each rendered only as a fragment. `orders.index`, `orders.show` and `orders.partials.modal` are not.
- `mapit:impact` for `page:orders.partials.rows` lists `orders.index` through its script element.
- `mapit:doctor` no longer reports `orders.data` as `orphaned_route`.

## Must NOT be emitted

1. A `renders` edge from `view("orders.partials.{$type}")` (`app/Http/Controllers/OrderController.php:100`) or
   from `view($name)` (`app/Http/Controllers/OrderController.php:120`), and none from `viaHelper`
   (`app/Http/Controllers/OrderController.php:80`): a literal bound to a method's parameter is not read.
2. A `renders` edge to `orders.partials.missing`.
3. A `renders` edge through `shopViewIf` (`app/helpers.php:13`, `app/Http/Controllers/OrderController.php:95`).
4. An element for the request in the `text/template` script (`resources/views/orders/index.blade.php:27`), in the
   `@verbatim` block (`resources/views/orders/index.blade.php:31`, `resources/views/orders/index.blade.php:33`),
   in the `<script src>` (`resources/views/orders/index.blade.php:37`), in a JavaScript comment
   (`resources/views/orders/urls.blade.php:19`) or string (`resources/views/orders/urls.blade.php:20`), and no
   `triggers` for the handler of the template script (`resources/views/orders/decoys.blade.php:51`).
5. A `certain` edge from a URL with `${}` or a concatenation.
6. `meta.fragment` on `index`, `modal`, `both`, `conditional` or `conditionals`.
7. Expansion of `orders.index` in the Trace of `orders.section`, or of any full page reached by an `<a href>`.
8. A `renders` edge from the job (`app/Jobs/SendOrderSummaryJob.php:17`) or from the command itself
   (`app/Console/Commands/ExportOrdersCommand.php:15`).
9. A `triggers` edge from the layout's script (`resources/views/layouts/app.blade.php:6`), or to anything that is
   not a `script` element.
10. A `certain` edge from a class, attribute or delegated selector.
11. A `triggers` edge for the decoy handlers counted above, or from the outer handler to the nested handler's request.
12. A `submits_to` or `navigates_to` edge from a `JS` element.
13. An element for a tag that no handler links (the six `span.many` tags,
    `resources/views/orders/decoys.blade.php:3`).
14. A change to the id of an element, `renders` edge or route that a scan has today.
