# `inertia-links` fixture: expected links of a Vue page (ground truth)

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
