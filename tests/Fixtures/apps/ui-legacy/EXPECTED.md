# `ui-legacy` fixture: expected UI layer (ground truth)

An invented app, `shop`, on Laravel 12 and Livewire 3 (`composer.lock`), with legacy `@component`, embedded Livewire
components and buttons in every shape. It is the contract for
[ADR 0039](../../../../docs/decisions/0039-livewire-embeds-and-script-buttons.md) and ADR 0035 (labels).

**Written by hand** from the routes, classes and views, without looking at extractor output. Paths are relative to
this folder. `file:line` references are checked by `tests/Unit/Fixtures/UiLegacyFixtureTest.php`: if you edit the
fixture, update the lines here in the same change.

**This file describes the finished behaviour** of script buttons, labels and Livewire. Script buttons and the
Livewire edges arrive in separate changes; until then a scan does not match those parts. The legacy component
cases (`@componentFirst`, class components, `passes`, `in_loop`) are in `orders.summary`.

Unless a row says otherwise, `confidence` is `certain`. `config/livewire.php` is absent on purpose.

## Nodes

### `page`

| id | defined at |
|---|---|
| `page:components.order-banner` | `resources/views/components/order-banner.blade.php:1` |
| `page:components.order-empty` | `resources/views/components/order-empty.blade.php:1` |
| `page:components.order-row` | `resources/views/components/order-row.blade.php:1` |
| `page:components.order-stamp` | `resources/views/components/order-stamp.blade.php:1` |
| `page:components.order-total` | `resources/views/components/order-total.blade.php:1` |
| `page:livewire.order-badge` | `resources/views/livewire/order-badge.blade.php:1` |
| `page:livewire.order-history` | `resources/views/livewire/order-history.blade.php:1` |
| `page:livewire.order-notes` | `resources/views/livewire/order-notes.blade.php:1` |
| `page:livewire.order-search` | `resources/views/livewire/order-search.blade.php:1` |
| `page:orders.actions` | `resources/views/orders/actions.blade.php:1` |
| `page:orders.show` | `resources/views/orders/show.blade.php:1` |
| `page:orders.summary` | `resources/views/orders/summary.blade.php:1` |
| `page:livewire::App\Livewire\OrderNotes` | `app/Livewire/OrderNotes.php:8` |

### `ui_element`

| id | label | defined at |
|---|---|---|
| `ui_element:components.order-row:link:GET:orders.show` | `Open` | `resources/views/components/order-row.blade.php:3` |
| `ui_element:components.order-row:button:JS:#copy-row` | `Copy row` | `resources/views/components/order-row.blade.php:4` |
| `ui_element:orders.show:link:GET:orders.show` | `Details` | `resources/views/orders/show.blade.php:9` |
| `ui_element:orders.show:button:POST:orders.approve` | `Approve now` | `resources/views/orders/show.blade.php:22` |
| `ui_element:orders.show:button:POST:orders.approve~2` | `Approve order` | `resources/views/orders/show.blade.php:23` |
| `ui_element:orders.show:button:POST:orders.approve~3` | `Reject order` | `resources/views/orders/show.blade.php:25` |
| `ui_element:orders.show:button:POST:orders.approve~4` | `Cancel order` | `resources/views/orders/show.blade.php:26` |
| `ui_element:orders.show:button:POST:orders.approve~5` | `Export orders` | `resources/views/orders/show.blade.php:27` |
| `ui_element:orders.show:button:POST:orders.approve~6` | `Print order` | `resources/views/orders/show.blade.php:28` |
| `ui_element:orders.show:button:POST:orders.approve~7` | `Cancel action` | `resources/views/orders/show.blade.php:29` |
| `ui_element:orders.show:button:POST:orders.approve~8` | `Confirm order` | `resources/views/orders/show.blade.php:30` |
| `ui_element:orders.show:button:POST:orders.approve~9` | `Delete order` | `resources/views/orders/show.blade.php:31` |
| `ui_element:orders.show:button:POST:orders.approve~10` | `Hello, :name` | `resources/views/orders/show.blade.php:32` |
| `ui_element:orders.show:button:POST:orders.approve~11` | `Save changes` | `resources/views/orders/show.blade.php:33` |
| `ui_element:orders.show:button:POST:orders.approve~12` | `3 items` | `resources/views/orders/show.blade.php:34` |
| `ui_element:orders.show:button:POST:orders.approve~13` | `It's done` | `resources/views/orders/show.blade.php:35` |
| `ui_element:orders.show:button:POST:orders.approve~14` | `Ship order` | `resources/views/orders/show.blade.php:36` |
| `ui_element:orders.show:button:POST:orders.approve~15` | `Assign to :name` | `resources/views/orders/show.blade.php:37` |
| `ui_element:orders.show:button:POST:orders.approve~16` | `Approve order / Add note` | `resources/views/orders/show.blade.php:38` |
| `ui_element:orders.show:button:POST:orders.approve~17` | `orders.missing` | `resources/views/orders/show.blade.php:39` |
| `ui_element:orders.show:button:JS:#notesModal` | `Notes` | `resources/views/orders/show.blade.php:42` |
| `ui_element:orders.show:button:JS:?` | `Refresh totals` | `resources/views/orders/show.blade.php:43` |
| `ui_element:orders.actions:button:JS:#preview-order` | `Preview` | `resources/views/orders/actions.blade.php:3` |
| `ui_element:orders.actions:button:JS:?` | `Recalculate` | `resources/views/orders/actions.blade.php:4` |
| `ui_element:orders.actions:form:POST:orders.approve` | `Reject` | `resources/views/orders/actions.blade.php:1` |
| `ui_element:orders.actions:button:JS:#print-order` | `Print` | `resources/views/orders/actions.blade.php:9` |
| `ui_element:orders.actions:button:JS:?~2` | `Highlight` | `resources/views/orders/actions.blade.php:10` |
| `ui_element:orders.actions:button:JS:#helpModal` | `Help` | `resources/views/orders/actions.blade.php:11` |
| `ui_element:orders.actions:button:JS:?~3` | `Filters` | `resources/views/orders/actions.blade.php:12` |
| `ui_element:orders.actions:button:JS:?~4` | `More` | `resources/views/orders/actions.blade.php:13` |
| `ui_element:orders.actions:button:JS:?~5` | `Pin` | `resources/views/orders/actions.blade.php:14` |
| `ui_element:orders.actions:link:GET:orders.show` | `Open order` | `resources/views/orders/actions.blade.php:20` |
| `ui_element:livewire.order-notes:livewire:POST:addNote` | `Add note` | `resources/views/livewire/order-notes.blade.php:2` |
| `ui_element:livewire.order-notes:livewire:POST:save` | `Save note` | `resources/views/livewire/order-notes.blade.php:3` |
| `ui_element:livewire.order-notes:livewire:POST:$toggle` | `Show all` | `resources/views/livewire/order-notes.blade.php:6` |
| `ui_element:livewire.order-notes:livewire:POST:archive` | `Archive` | `resources/views/livewire/order-notes.blade.php:7` |
| `ui_element:livewire.order-search:livewire:POST:search` | `Search` | `resources/views/livewire/order-search.blade.php:2` |
| `ui_element:livewire.order-history:livewire:POST:reload` | `Reload history` | `resources/views/livewire/order-history.blade.php:2` |

### `script`

The script buttons above (method `JS`) and their meta. `handler` is `script` for each.

| id | opens | data |
|---|---|---|
| `ui_element:components.order-row:button:JS:#copy-row` | — | — |
| `ui_element:orders.show:button:JS:#notesModal` | `#notesModal` | `data-bs-target,data-bs-toggle` |
| `ui_element:orders.show:button:JS:?` | — | `data-order-id` |
| `ui_element:orders.actions:button:JS:#preview-order` | — | — |
| `ui_element:orders.actions:button:JS:?` | — | — |
| `ui_element:orders.actions:button:JS:#print-order` | — | — |
| `ui_element:orders.actions:button:JS:?~2` | — | — |
| `ui_element:orders.actions:button:JS:#helpModal` | `#helpModal` | `data-target,data-toggle` |
| `ui_element:orders.actions:button:JS:?~3` | — | `data-bs-target,data-bs-toggle,data-state` |
| `ui_element:orders.actions:button:JS:?~4` | — | — |
| `ui_element:orders.actions:button:JS:?~5` | — | — |

`ui_element:orders.actions:form:POST:orders.approve` is `reject-form`: it has no submit button of its own, so it stays
a `form` element, and the `form="reject-form"` button (`resources/views/orders/actions.blade.php:8`) gives it its label.

## Edges

### `submits_to`

`ui_element:orders.show:button:POST:orders.approve` and its `~2` to `~17` repeats, and
`ui_element:orders.actions:form:POST:orders.approve`, submit to `route:POST:/orders/{order}/approve`.
No script button has a `submits_to` or `navigates_to` edge.

### `navigates_to`

| from | to | confidence |
|---|---|---|
| `ui_element:components.order-row:link:GET:orders.show` | `route:GET:/orders/{order}` | certain |
| `ui_element:orders.show:link:GET:orders.show` | `route:GET:/orders/{order}` | certain |
| `ui_element:orders.actions:link:GET:orders.show` | `route:GET:/orders/{order}` | certain |
| `controller_action:App\Http\Controllers\OrderController@approve` | `route:GET:/orders/{order}` | certain |

The last row is the controller's redirect after approving; the other three are the `Open`, `Details` and `Open order` links.
No script button and no Livewire element has a `navigates_to` edge.

### `includes`

| from | to | directive | via | confidence |
|---|---|---|---|---|
| `page:orders.show` | `page:components.order-row` | `component` | — | certain |
| `page:orders.show` | `page:orders.actions` | `include` | — | certain |
| `page:orders.show` | `page:livewire.order-notes` | `livewire` | — | certain |
| `page:orders.show` | `page:livewire.order-search` | `livewire` | `legacy-namespace` | inferred |
| `page:orders.show` | `page:livewire.order-badge` | `livewire` | `namespace` | certain |
| `page:orders.show` | `page:livewire.order-history` | `livewire` | `registered` | certain |
| `page:livewire::App\Livewire\OrderNotes` | `page:livewire.order-notes` | `livewire` | `class` | certain |

`order-notes` is embedded twice, by name (`resources/views/orders/show.blade.php:47`) and by class (`resources/views/orders/show.blade.php:56`): the two disagree on `via`, so the edge
has none.

### `legacy_includes`

The legacy component edges and their meta. `order-row` is used twice by `orders.show`, once in a loop with two slots and
a data key and once outside with one slot, so its edge has neither `passes` nor `in_loop`.
`order-banner-custom` does not exist, so it gives no edge.

| from | to | directive | component | passes | in_loop | confidence | written at |
|---|---|---|---|---|---|---|---|
| `page:orders.show` | `page:components.order-row` | `component` | — | — | — | certain | `resources/views/orders/show.blade.php:4` |
| `page:orders.summary` | `page:components.order-total` | `component` | — | `amount,currency` | `true` | certain | `resources/views/orders/summary.blade.php:2` |
| `page:orders.summary` | `page:components.order-empty` | `component` | — | — | — | certain | `resources/views/orders/summary.blade.php:18` |
| `page:orders.summary` | `page:components.order-banner` | `componentFirst` | — | `title,tone` | — | inferred | `resources/views/orders/summary.blade.php:22` |
| `page:orders.summary` | `page:components.order-stamp` | `component` | `App\View\Components\OrderStamp` | `state` | — | certain | `resources/views/orders/summary.blade.php:28` |

### `triggers`

| from | to |
|---|---|
| `ui_element:livewire.order-notes:livewire:POST:addNote` | `controller_action:App\Livewire\OrderNotes@addNote` |
| `ui_element:livewire.order-notes:livewire:POST:save` | `controller_action:App\Livewire\OrderNotes@save` |
| `ui_element:livewire.order-search:livewire:POST:search` | `controller_action:App\Http\Livewire\OrderSearch@search` |
| `ui_element:livewire.order-history:livewire:POST:reload` | `controller_action:App\Widgets\OrderHistory@reload` |

All are `certain`: `OrderSearch` renders its view itself, so that `triggers` edge does not depend on how the name in
`orders.show` was resolved.

`addNote` and `save` write `model:App\Models\OrderNote` (table `order_notes`), so `mapit:impact order_notes` reaches
`page:orders.show` through the embed.

### `unresolved`

| name | reason | written at |
|---|---|---|
| `legacy-widget` | `no-class` | `resources/views/orders/show.blade.php:53` |
| `dynamic-component` | `dynamic` | `resources/views/orders/show.blade.php:54` |
| `$widget` | `dynamic` | `resources/views/orders/show.blade.php:55` |
| `archive` | `no-method` | `resources/views/livewire/order-notes.blade.php:7` |

## Must not be emitted

- An element written inside a `@slot` copied into the component's page (`page:components.order-row`): the `Details` link
  (`resources/views/orders/show.blade.php:9`) belongs to `page:orders.show` only.
- An `includes` edge for `<livewire:legacy-widget />`, `@livewire($widget)` or `<livewire:dynamic-component>`.
- A `certain` edge reached only through the legacy namespace.
- A `triggers` edge for `$toggle`, or for `archive`, which the class does not declare.
- A label with `Processing`, `spinner` or `<span` in it, or a label taken from `name` when the text is a translation call.
- A raw plural string or a raw `{{ __(...) }}` as a label.
- A script button for: `type="reset"` (`resources/views/orders/actions.blade.php:5`), a button with only an icon
  (`resources/views/orders/actions.blade.php:15`), `data-dismiss` / `data-bs-dismiss`
  (`resources/views/orders/actions.blade.php:16`, `resources/views/orders/show.blade.php:46`), `wire:key`
  (`resources/views/orders/actions.blade.php:17`), `formaction` (`resources/views/orders/actions.blade.php:18`),
  `$attributes` (`resources/views/orders/actions.blade.php:19`) or a button inside a link
  (`resources/views/orders/actions.blade.php:20`).
