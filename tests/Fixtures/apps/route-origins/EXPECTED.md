# route-origins: where each route came from

An invented shop. It holds one of each way of registering a route that a reader of the code cannot list, and the keys
ADR 0042 says Mapit writes about them. The keys are in `docs/graph-schema.md`, "Route origins". **No scan writes them
yet**; the last section says what a scan reports today.

`shop-panel/` in this folder is a separate app, for `mapit:scan --host`, with its own `EXPECTED.md`.

## How it is booted

The fixture has no autoloader of its own: a test loads `App\`, `Database\Seeders\` and `Acme\Shopkit\`, and
`bootstrap/providers.php` lists the providers. Before a runtime scan the test creates `menu_items` in an in-memory sqlite
database and inserts two rows. Mapit never runs a migration or a seeder.

| `verb` | `url` | `controller` | `method` | `route_name` |
|---|---|---|---|---|
| `get` | `admin/orders` | `App\Http\Controllers\Admin\OrderController` | `index` | `admin.orders.index` |
| `post` | `admin/orders` | `App\Http\Controllers\Admin\OrderController` | `store` | `admin.orders.store` |

`database/seeders/MenuItemSeeder.php:14` holds a third row, `admin.orders.export`. It is never inserted.

## Runtime scan

`metadata.route_origins`: `{mode: traced, untraced: 0}`.

### Routes of the app

The static reader finds only `/`. Every other route here is `dynamic`, and its node's `file` / `line` are its
`registered_at`.

| Route | Name | `registered_at` | `registered_via` | `dynamic` |
|---|---|---|---|---|
| `GET /` | `home` | routes/web.php:6 | | |
| `GET /reports/sales` | `reports.sales` | routes/web.php:9 | | `true` |
| `GET /reports/returns` | `reports.returns` | routes/web.php:9 | | `true` |
| `GET /blog` | `blog.index` | routes/modules/blog.php:6 | routes/web.php:13 | `true` |
| `GET /stock` | `stock.index` | routes/modules/stock.php:6 | routes/web.php:13 | `true` |
| `GET /admin/orders` | `admin.orders.index` | routes/menu.php:9 | bootstrap/app.php:11 | `true` |
| `POST /admin/orders` | `admin.orders.store` | routes/menu.php:9 | bootstrap/app.php:11 | `true` |

The two `/admin/orders` routes have `generated_from: {kind: database, table: menu_items}`, and `table:menu_items` has
`feeds_routes: [routes/menu.php:9]`.

`Route::shopResource('orders')` (routes/web.php:16) registers `GET /orders` and `GET /orders/{id}` through the macro in
app/Providers/AppServiceProvider.php:13. Both are `dynamic`.

### Routes of packages and the framework

| Route | Where | Expected |
|---|---|---|
| `GET /shopkit/status` | vendor/acme/shopkit/routes/shopkit.php:6, loaded at vendor/acme/shopkit/src/ShopkitServiceProvider.php:11 | `registered_in_vendor: true`; its `registered_at` is the package's route file, not the provider; not `dynamic` |
| `GET /up` | bootstrap/app.php:9 (`health:`) | `registered_by: framework`, no `registered_at` |

The framework may add routes of its own (`/storage/{path}`, by Laravel version): they are `registered_by: framework` too.

## Sites

| Site | Code | `kind` | Recorded | Routes at runtime |
|---|---|---|---|---|
| routes/menu.php:9 | loop at routes/menu.php:8 | `database` | `model: App\Models\MenuItem`, `table: menu_items`, `guard: [Schema::hasTable('menu_items')]` (routes/menu.php:7) | 2 |
| routes/web.php:9 | loop at routes/web.php:8 | `config` | `key: shop.reports` | 2 |
| routes/web.php:13 | loop at routes/web.php:12 | `files` | `pattern: base_path('routes/modules/*.php')` | 1 per module file, joined by `registered_via` |
| the `shopResource` macro | app/Providers/AppServiceProvider.php:13, called at routes/web.php:16 | `macro` | `macro: shopResource` | 2 |

A static scan writes the same sites without `routes`, and `metadata.route_origins.mode: static`. The package's
`loadRoutesFrom()` is not a site: it is in a package, and the `package` kind is for an app provider.

## Missing names

`resources/views/home.blade.php`:

| Reference | Runtime scan | Static scan |
|---|---|---|
| `route('home')` (resources/views/home.blade.php:1) | the route | the route |
| `route('admin.orders.index')` (resources/views/home.blade.php:2) | the route, from the row | `may_be_generated` |
| `route('admin.orders.export')` (resources/views/home.blade.php:3) | `may_be_generated`, `low` | `may_be_generated`, `low` |

`target.site` is the first site with a `kind` in `route_sites`.

## Must not be emitted

- A route built from a seeder, a migration or a data file: no `admin.orders.export` route in any mode.
- The tracing collection outside `mapit:scan`, `mapit:doctor` and `mapit:impact`.
- `dynamic` on `GET /`, which the static reader found.
- `may_be_generated` when no site has a `kind`, and never `high` or `medium` for a name with that reason.
- A cleared route cache.

## Today

A runtime scan already lists these routes. The `dynamic` ones have no `file` / `line` and none of the keys above, and
`route('admin.orders.export')` is `broken_link`, `high`. A static scan reads only `GET /`.
