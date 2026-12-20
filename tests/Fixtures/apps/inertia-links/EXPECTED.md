# `inertia-links` fixture: expected links of Vue, React and Svelte pages (ground truth)

Hand-written from the fixture files. The app is `shop`; `/orders` renders `Orders/Index`.

A link, button or form that names a file in `public/` (ADR 0041) is an element with `target_kind: asset`
and no edge: the file exists (`/files/terms.pdf`), has a file extension (`/files/price-list.pdf`,
`/uploads/old.zip`) or sits under `storage/`. It is no route, no unresolved entry and no doctor problem.
A route with the same URI wins (`/reports/orders.csv`). A path that is neither stays unresolved (`/suppliers`).

## Elements

| id | target_kind | file |
|---|---|---|
| `ui_element:inertia::Orders/Index:link:GET:/files/terms.pdf` | `asset` | `public/files/terms.pdf` |
| `ui_element:inertia::Orders/Index:link:GET:/files/price-list.pdf?v=2` | `asset` | |
| `ui_element:inertia::Orders/Index:link:GET:/storage/reports/latest` | `asset` | |
| `ui_element:inertia::Orders/Index:link:DELETE:/uploads/old.zip` | `asset` | |
| `ui_element:inertia::Orders/Index:button:GET:/files/terms.pdf` | `asset` | `public/files/terms.pdf` |
| `ui_element:inertia::Orders/Index:link:GET:/reports/orders.csv` | `asset` | |
| `ui_element:inertia::Orders/Index:link:GET:/orders` | `literal` | |
| `ui_element:inertia::Orders/Index:link:GET:/suppliers` | `literal` | |

## Relative links

A literal target without a leading `/` is resolved against the routes that render the page, or a page that
includes it (ADR 0034). `<Link>`, `<Form>` and `use:inertia={{ href }}` are rewritten by Inertia, and some
versions send a bare `settings` on a nested page elsewhere, so they are `certain` only for `./x` without `..`
or when every base is at the root. `router.*` and `<a use:inertia>` resolve as a browser does.

`AppLayout` is used by `/admin/users` and `/users`: one edge to each place. `Panel4` sits four includes deep, so no route
is known for it (R11).
`missing` names no route. A pattern that starts with a hole (`${base}/edit`) has no edge.

## Plain anchors

A plain `<a>` loads the whole page, so it resolves as a browser does: `settings` on `/admin/users` is `/admin/settings`,
`certain`. A click handler that cancels the click replaces the href with the visit it makes (`Save settings`). One that
does not cancel it, or is not followed, leaves the href `inferred` (`Tracked settings`). An anchor whose click is only
cancelled (`Not followed`), an external one and `router.on()` give nothing. `/login` on a page of the admin domain
has a plain route and a domain route: both, `inferred` (ADR 0034).

## Edges

### `navigates_to`

| from | to | confidence | via |
|---|---|---|---|
| `ui_element:inertia::Orders/Index:link:GET:/reports/orders.csv` | `route:GET:/reports/orders.csv` | certain |  |
| `ui_element:inertia::Orders/Index:link:GET:/orders` | `route:GET:/orders` | certain |  |
| `ui_element:inertia::Orders/Index:link:GET:/suppliers` | `route:?:/suppliers` | inferred |  |
| `ui_element:inertia::Admin/Users:link:GET:settings` | `route:GET:/admin/settings` | inferred | relative |
| `ui_element:inertia::Admin/Users:link:GET:./settings?tab=team` | `route:GET:/admin/settings` | certain | relative |
| `ui_element:inertia::Admin/Users:link:GET:../settings` | `route:GET:/settings` | inferred | relative |
| `ui_element:inertia::Admin/Users:button:GET:settings` | `route:GET:/admin/settings` | certain | relative |
| `ui_element:inertia::Admin/Users:link:GET:missing` | `route:?:/missing` | inferred |  |
| `ui_element:inertia::Admin/Users:link:GET:reports/{}` | `route:GET:/admin/reports/{report}` | inferred | url-pattern |
| `ui_element:inertia::Admin/Users:link:GET:settings~2` | `route:GET:/admin/settings` | certain | relative |
| `ui_element:inertia::Admin/Users:link:GET:/admin/settings` | `route:GET:/admin/settings` | inferred |  |
| `ui_element:inertia::Admin/Panel:link:GET:/login` | `route:GET:/login` | inferred |  |
| `ui_element:inertia::Admin/Panel:link:GET:/login` | `route:GET:admin.shop.example.test/login` | inferred | domain-match |
| `ui_element:inertia::@/Layouts/AppLayout.vue:link:GET:settings` | `route:GET:/admin/settings` | inferred | relative |
| `ui_element:inertia::@/Layouts/AppLayout.vue:link:GET:settings` | `route:GET:/settings` | inferred | relative |
| `ui_element:inertia::Users:link:GET:settings` | `route:GET:/settings` | certain | relative |
| `ui_element:inertia::@/Components/Panel4.vue:link:GET:settings` | `route:GET:/settings` | inferred | assumed-root |
| `ui_element:inertia::Admin/Products:link:GET:settings` | `route:GET:/admin/settings` | inferred | relative |
| `ui_element:inertia::Admin/Products:button:GET:settings` | `route:GET:/admin/settings` | certain | relative |
| `ui_element:inertia::Admin/Stock:link:GET:settings` | `route:GET:/admin/settings` | inferred | relative |
| `ui_element:inertia::Admin/Stock:link:GET:settings~2` | `route:GET:/admin/settings` | certain | relative |
| `ui_element:inertia::Admin/Stock:button:GET:settings` | `route:GET:/admin/settings` | inferred | relative |

### `submits_to`

| from | to | confidence | via |
|---|---|---|---|
| `ui_element:inertia::Admin/Users:form:POST:settings` | `route:POST:/admin/settings` | inferred | relative |
| `ui_element:inertia::Admin/Users:link:POST:settings` | `route:POST:/admin/settings` | certain | relative |
