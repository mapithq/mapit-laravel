# shop-panel: ground truth for `--host`

`app/Providers/RouteServiceProvider.php` loads `routes/panel.php` only when the request host is
`config('shop.panel_host')` (`panel.shop.test`), and `routes/api.php` only when `$_SERVER['HTTP_HOST']` is
`config('shop.api_host')` (`api.shop.test`).

| Run | Routes from `routes/panel.php` |
|---|---|
| `mapit:scan` | none: under artisan the host is `localhost` |
| `mapit:scan --host=panel.shop.test` | `panel.orders.index` (`/panel/orders`), `panel.orders.show` (`/panel/orders/{order}`), both `meta.read_with_host` |
| `mapit:scan --host=api.shop.test` | none; `api.orders.index` (`/api/orders`) from `routes/api.php`, `meta.read_with_host` |
| `mapit:scan --host=other.shop.test` | none, reported as no new routes |
| `mapit:scan --host=reports.shop.test` | the app does not boot (a controller reads a missing database while booting) |

## Missing names (`resources/views/home.blade.php`)

In a plain runtime scan `routes/panel.php` is not registered. Its load is guarded by
`request()->getHost() === config('shop.panel_host')` (`app/Providers/RouteServiceProvider.php:15`).

| Reference | Static fallback on | `--no-static-fallback` |
|---|---|---|
| `route('panel.orders.index')` (line 1) | the route, `inferred` | `group_not_registered`, `low` |
| `panelRoute('reports.index')` (line 2) | `group_not_registered`, `computed`, `low` | the same |
| `route('admin.users.index')` (line 3) | no file shares `admin.`: `high`, as before | the same |
