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

## Edges from the elements

| from | type | to |
|---|---|---|
| `ui_element:inertia::Orders/Index:link:GET:/reports/orders.csv` | `navigates_to` | `route:GET:/reports/orders.csv` |
| `ui_element:inertia::Orders/Index:link:GET:/orders` | `navigates_to` | `route:GET:/orders` |
| `ui_element:inertia::Orders/Index:link:GET:/suppliers` | `navigates_to` | `route:?:/suppliers` |

## Relative links

A literal target without a leading `/` is resolved against the routes that render the page, or a page that
includes it (ADR 0034). `<Link>`, `<Form>` and `use:inertia={{ href }}` are rewritten by Inertia, and some
versions send a bare `settings` on a nested page elsewhere, so they are `certain` only for `./x` without `..`
or when every base is at the root. `router.*` and `<a use:inertia>` resolve as a browser does.

`AppLayout` is used by `/admin/users` and `/users`: one edge to each place. `Panel4` sits four includes deep, so no route
is known for it (R11).
`missing` names no route. A pattern that starts with a hole (`${base}/edit`) has no edge.

| element (without `ui_element:inertia::`) | to | confidence | via |
|---|---|---|---|
| `Admin/Users:link:GET:settings` | `route:GET:/admin/settings` | inferred | relative |
| `Admin/Users:link:GET:./settings?tab=team` | `route:GET:/admin/settings` | certain | relative |
| `Admin/Users:link:GET:../settings` | `route:GET:/settings` | inferred | relative |
| `Admin/Users:button:GET:settings` | `route:GET:/admin/settings` | certain | relative |
| `Admin/Users:form:POST:settings` | `route:POST:/admin/settings` | inferred | relative |
| `Admin/Users:link:GET:missing` | `route:?:/missing` | inferred | |
| `Admin/Users:link:GET:reports/{}` | `route:GET:/admin/reports/{report}` | inferred | url-pattern |
| `@/Layouts/AppLayout.vue:link:GET:settings` | `route:GET:/admin/settings` | inferred | relative |
| `@/Layouts/AppLayout.vue:link:GET:settings` | `route:GET:/settings` | inferred | relative |
| `Users:link:GET:settings` | `route:GET:/settings` | certain | relative |
| `@/Components/Panel4.vue:link:GET:settings` | `route:GET:/settings` | inferred | assumed-root |
| `Admin/Products:link:GET:settings` | `route:GET:/admin/settings` | inferred | relative |
| `Admin/Products:button:GET:settings` | `route:GET:/admin/settings` | certain | relative |
| `Admin/Stock:link:GET:settings` | `route:GET:/admin/settings` | inferred | relative |
| `Admin/Stock:link:GET:settings~2` | `route:GET:/admin/settings` | certain | relative |
| `Admin/Stock:button:GET:settings` | `route:GET:/admin/settings` | inferred | relative |
