# `shop-panel` fixture: expected route layer (ground truth)

An invented Laravel 10 style app, `shop`, whose `RouteServiceProvider::boot()` loads one route file or the other
depending on the request host:

```php
if (request()->getHost() === config('shop.panel_host')) { $this->mapPanelRoutes(); } else { $this->mapStorefrontRoutes(); }
```

Written by hand from the provider (ADR 0034, amendment). Mapit never evaluates the condition, so both files are read.

| Route | File | `condition` | `branch` | `condition_kind` | `condition_site` |
|---|---|---|---|---|---|
| `GET /dashboard`, `GET /orders` | `routes/panel.php` | `request()->getHost() === config('shop.panel_host')` | `if` | `request_host` | `app/Providers/RouteServiceProvider.php:13` |
| `GET /`, `GET /cart` | `routes/storefront.php` | the same | `else` | `request_host` | the same |

No route has `variants`: each is defined once. `config/shop.php` reads the host from `env()`, so nothing could be
decided from it even if Mapit decided conditions.
