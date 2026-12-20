# `multi-domain` fixture: expected route and link layer (ground truth)

An invented app, `shop`, with routes on several domains and under a URL prefix, and links that must
be matched to the route a browser would reach. It is the contract for
[ADR 0034](../../../../docs/decisions/0034-domains-and-relative-links.md). Only the route layer and
the Blade link layer are listed: `route`, `page` and `ui_element` nodes, and the edges `renders`,
`includes`, `contains` and `navigates_to`. Middleware (`protected_by`) is left out on purpose.

**Written by hand** from `bootstrap/app.php`, `routes/web.php`, `routes/v2.php` and the views, applying
the rules of the ADR, without looking at extractor output. Paths are relative to this folder.
`file:line` references are checked by `tests/Unit/Fixtures/MultiDomainFixtureTest.php`: if you edit the
fixture, update the lines here in the same change.

**This file describes the finished behaviour.** The scored accuracy test arrives
with the last change of the series. See
[What a scan still gets wrong](#what-a-scan-still-gets-wrong).

Unless a row says otherwise, `confidence` is `certain`.

## Rules used

- A route id is `<METHODS>:<domain?><uri>`. A domain that is not a literal is written as the source says
  it: `env(REPORTS_DOMAIN)`. A wildcard domain keeps its parameter: `{tenant}.example.test`.
- A group prefix that is not a literal is never dropped and never read as empty. Its place in the URI is a
  segment that says where it came from: `{config(key)}` for `config('key')`, `{env(KEY)}` for `env('KEY')`,
  `{?}` for any other expression (a function call, a constant). So `prefix(config('shop.prefix'))` gives
  `route:GET:/{config(shop.prefix)}/settings` and `prefix(app_locale_prefix())` gives `route:GET:/{?}/offers`.
  The route has `meta.uri_unreadable` and `meta.prefix_source`, and is never matched to a link by URI (it is
  matched by name). The id is the same on every machine, in static and in runtime mode. Only two routes with the
  same tail and the same source (or two `{?}`) share one id.
- `Route::view` is `GET` only and `renders` the view's `page`.
- `bootstrap/app.php` registers `routes/v2.php` through `withRouting(then:)` under the prefix `{locale}/v2`.
  That group has no domain.
- `ui_element` ids do not change: a relative `href="contact-us"` has the key `/contact-us`. A repeat
  of a key in one view gets `~2`. The full URL `https://admin.example.test/login` keeps the key `/login`.
- A relative link is resolved against the route that renders its page (its base), the way a browser does.
  A page that is only extended (`layouts.app`) has the bases of the pages that extend it.
- An absolute link is matched to the routes with that method and URI whose domain is none, or the page's
  domain, or a pattern that domain fits. A route whose domain is `env(...)` fits no literal domain.
- A route with no domain matches any host. Mapit does not model registration order, so when a route
  on the page's domain and a route with no domain both match, both edges are `inferred`.
- Edge `meta`: `via` is `relative`, `domain-match`, `any-domain` or `assumed-root`; `base_route` is the
  route that rendered the page, used as the base of a relative link.

## Totals

| Node type | Count | | Edge type | Count |
|---|---|---|---|---|
| `route` | 16 | | `renders` | 16 |
| `page` | 18 | | `includes` | 2 |
| `ui_element` | 12 | | `contains` | 12 |
| | | | `navigates_to` | 16 |
| **Total** | **46** | | **Total** | **47** |

Two more nodes are unresolved placeholders (`route:?:/pricing`, `route:?:/login`), listed below.

---

## Nodes

### `route`

| id | meta | defined at |
|---|---|---|
| `route:GET:/login` | no domain | `routes/web.php:5` |
| `route:GET:/about` | no domain | `routes/web.php:6` |
| `route:GET:/contact-us` | no domain (a decoy for the relative link on `v2.products`) | `routes/web.php:7` |
| `route:GET:/faq` | no domain | `routes/web.php:8` |
| `route:GET:/help` | no domain | `routes/web.php:9` |
| `route:GET:shop.example.test/{locale}/v2/products` | `domain` shop.example.test, `domain_source` literal | `routes/web.php:12` |
| `route:GET:shop.example.test/{locale}/v2/contact-us` | `domain` shop.example.test, `domain_source` literal | `routes/web.php:13` |
| `route:GET:shop.example.test/help` | `domain` shop.example.test, `domain_source` literal | `routes/web.php:17` |
| `route:GET:admin.example.test/login` | `domain` admin.example.test, `domain_source` literal | `routes/web.php:21` |
| `route:GET:admin.example.test/users` | `domain` admin.example.test, `domain_source` literal | `routes/web.php:22` |
| `route:GET:env(REPORTS_DOMAIN)/reports` | `domain` env(REPORTS_DOMAIN), `domain_source` env:REPORTS_DOMAIN | `routes/web.php:26` |
| `route:GET:env(REPORTS_DOMAIN)/login` | `domain` env(REPORTS_DOMAIN), `domain_source` env:REPORTS_DOMAIN | `routes/web.php:27` |
| `route:GET:{tenant}.example.test/dashboard` | `domain` {tenant}.example.test, `domain_source` literal, `domain_params` tenant | `routes/web.php:31` |
| `route:GET:/{locale}/v2/faq` | no domain, read through `then:` | `routes/v2.php:5` |
| `route:GET:/{?}/offers` | no domain, `uri_unreadable` true, `prefix_source` expression (the prefix is a function call) | `routes/web.php:35` |
| `route:GET:/{config(shop.prefix)}/settings` | no domain, `uri_unreadable` true, `prefix_source` config:shop.prefix | `routes/web.php:39` |

### `route` placeholders (unresolved, `inferred`, no definition)

| id | meta | defined at |
|---|---|---|
| `route:?:/pricing` | `domain` shop.example.test, `base` /{locale}/v2/products, no route exists at /{locale}/v2/pricing | — |
| `route:?:/login` | no `domain`, no `base`: three routes match, none can be chosen | — |

### `page`

| id | defined at |
|---|---|
| `page:layouts.app` | `resources/views/layouts/app.blade.php:1` |
| `page:login` | `resources/views/login.blade.php:1` |
| `page:about` | `resources/views/about.blade.php:1` |
| `page:contact` | `resources/views/contact.blade.php:1` |
| `page:faq` | `resources/views/faq.blade.php:1` |
| `page:help` | `resources/views/help.blade.php:1` |
| `page:v2.products` | `resources/views/v2/products.blade.php:1` |
| `page:v2.contact` | `resources/views/v2/contact.blade.php:1` |
| `page:v2.faq` | `resources/views/v2/faq.blade.php:1` |
| `page:shop.help` | `resources/views/shop/help.blade.php:1` |
| `page:admin.login` | `resources/views/admin/login.blade.php:1` |
| `page:admin.users` | `resources/views/admin/users.blade.php:1` |
| `page:reports` | `resources/views/reports.blade.php:1` |
| `page:reports-login` | `resources/views/reports-login.blade.php:1` |
| `page:dashboard` | `resources/views/dashboard.blade.php:1` |
| `page:orphan` | `resources/views/orphan.blade.php:1` |
| `page:offers` | `resources/views/offers.blade.php:1` |
| `page:settings` | `resources/views/settings.blade.php:1` |

### `ui_element`

| id | label | defined at |
|---|---|---|
| `ui_element:layouts.app:link:GET:/faq` | FAQ | `resources/views/layouts/app.blade.php:5` |
| `ui_element:v2.products:link:GET:/contact-us` | Contact us | `resources/views/v2/products.blade.php:5` |
| `ui_element:v2.products:link:GET:/pricing` | Pricing | `resources/views/v2/products.blade.php:6` |
| `ui_element:v2.products:link:GET:/login` | Log in | `resources/views/v2/products.blade.php:7` |
| `ui_element:v2.products:link:GET:/help` | Help | `resources/views/v2/products.blade.php:8` |
| `ui_element:v2.products:link:GET:/login~2` | Admin | `resources/views/v2/products.blade.php:9` |
| `ui_element:v2.products:link:GET:/users` | Users | `resources/views/v2/products.blade.php:10` |
| `ui_element:admin.login:link:GET:/login` | Customer log in | `resources/views/admin/login.blade.php:2` |
| `ui_element:orphan:link:GET:/login` | Log in | `resources/views/orphan.blade.php:2` |
| `ui_element:orphan:link:GET:/about` | About | `resources/views/orphan.blade.php:3` |
| `ui_element:orphan:link:GET:/dashboard` | Dashboard | `resources/views/orphan.blade.php:4` |
| `ui_element:orphan:link:GET:/reports` | Reports | `resources/views/orphan.blade.php:5` |

## Edges

### `renders`

| from | to |
|---|---|
| `route:GET:/login` | `page:login` |
| `route:GET:/about` | `page:about` |
| `route:GET:/contact-us` | `page:contact` |
| `route:GET:/faq` | `page:faq` |
| `route:GET:/help` | `page:help` |
| `route:GET:shop.example.test/{locale}/v2/products` | `page:v2.products` |
| `route:GET:shop.example.test/{locale}/v2/contact-us` | `page:v2.contact` |
| `route:GET:shop.example.test/help` | `page:shop.help` |
| `route:GET:admin.example.test/login` | `page:admin.login` |
| `route:GET:admin.example.test/users` | `page:admin.users` |
| `route:GET:env(REPORTS_DOMAIN)/reports` | `page:reports` |
| `route:GET:env(REPORTS_DOMAIN)/login` | `page:reports-login` |
| `route:GET:{tenant}.example.test/dashboard` | `page:dashboard` |
| `route:GET:/{locale}/v2/faq` | `page:v2.faq` |
| `route:GET:/{?}/offers` | `page:offers` |
| `route:GET:/{config(shop.prefix)}/settings` | `page:settings` |

### `includes`

| from | to |
|---|---|
| `page:login` | `page:layouts.app` |
| `page:v2.products` | `page:layouts.app` |

### `contains`

| from | to |
|---|---|
| `page:layouts.app` | `ui_element:layouts.app:link:GET:/faq` |
| `page:v2.products` | `ui_element:v2.products:link:GET:/contact-us` |
| `page:v2.products` | `ui_element:v2.products:link:GET:/pricing` |
| `page:v2.products` | `ui_element:v2.products:link:GET:/login` |
| `page:v2.products` | `ui_element:v2.products:link:GET:/help` |
| `page:v2.products` | `ui_element:v2.products:link:GET:/login~2` |
| `page:v2.products` | `ui_element:v2.products:link:GET:/users` |
| `page:admin.login` | `ui_element:admin.login:link:GET:/login` |
| `page:orphan` | `ui_element:orphan:link:GET:/login` |
| `page:orphan` | `ui_element:orphan:link:GET:/about` |
| `page:orphan` | `ui_element:orphan:link:GET:/dashboard` |
| `page:orphan` | `ui_element:orphan:link:GET:/reports` |

### `navigates_to`

`confidence` and the `meta` keys that matter are in the last two columns.

| from | to | confidence | meta |
|---|---|---|---|
| `ui_element:layouts.app:link:GET:/faq` | `route:GET:/faq` | inferred | `via` relative, `base_route` `route:GET:/login`, `relative` true |
| `ui_element:layouts.app:link:GET:/faq` | `route:GET:/{locale}/v2/faq` | inferred | `via` relative, `base_route` `route:GET:shop.example.test/{locale}/v2/products`, `relative` true |
| `ui_element:v2.products:link:GET:/contact-us` | `route:GET:shop.example.test/{locale}/v2/contact-us` | certain | `via` relative, `base_route` `route:GET:shop.example.test/{locale}/v2/products`, `relative` true, `href` contact-us |
| `ui_element:v2.products:link:GET:/pricing` | `route:?:/pricing` | inferred | `relative` true, `href` pricing |
| `ui_element:v2.products:link:GET:/login` | `route:GET:/login` | certain | none: only one route fits `shop.example.test` |
| `ui_element:v2.products:link:GET:/help` | `route:GET:/help` | inferred | none |
| `ui_element:v2.products:link:GET:/help` | `route:GET:shop.example.test/help` | inferred | `via` domain-match |
| `ui_element:v2.products:link:GET:/login~2` | `route:GET:/login` | inferred | `href` https://admin.example.test/login |
| `ui_element:v2.products:link:GET:/login~2` | `route:GET:admin.example.test/login` | inferred | `via` domain-match, `href` https://admin.example.test/login |
| `ui_element:v2.products:link:GET:/users` | `route:GET:admin.example.test/users` | certain | `via` domain-match, `href` https://admin.example.test/users |
| `ui_element:admin.login:link:GET:/login` | `route:GET:/login` | inferred | none |
| `ui_element:admin.login:link:GET:/login` | `route:GET:admin.example.test/login` | inferred | `via` domain-match |
| `ui_element:orphan:link:GET:/login` | `route:?:/login` | inferred | `relative` true, `href` login |
| `ui_element:orphan:link:GET:/about` | `route:GET:/about` | inferred | `via` assumed-root, `relative` true, `href` about |
| `ui_element:orphan:link:GET:/dashboard` | `route:GET:{tenant}.example.test/dashboard` | inferred | `via` any-domain |
| `ui_element:orphan:link:GET:/reports` | `route:GET:env(REPORTS_DOMAIN)/reports` | inferred | `via` any-domain |

Why each row is what it is:

- `layouts.app` is extended by `login` (served at `/login`, base `/`) and by `v2.products` (base
  `/{locale}/v2/`). `faq` gives `/faq` and `/{locale}/v2/faq`, both real routes, so there is one
  `inferred` edge each. Never a `certain` edge.
- `contact-us` on `v2.products` resolves to `/{locale}/v2/contact-us`, not to the root `/contact-us`.
- `/login` on `v2.products` (domain `shop.example.test`): only the route with no domain fits. The routes on
  `admin.example.test` and `env(REPORTS_DOMAIN)` do not.
- `/help` on `v2.products`: a route on the page's own domain and a route with no domain both fit.
- `https://admin.example.test/login` is a local link: its host is the domain of a route. The route with no
  domain also answers on that host, so there are two `inferred` edges. `https://admin.example.test/users` has
  one candidate, so it is `certain`.
- `/login` on `admin.login` (domain `admin.example.test`): the same two candidates as above.
- `orphan` is rendered by no route, so its domain and base are unknown. `about` is resolved against `/`
  (`assumed-root`). `/dashboard` and `/reports` each fit one route that has a domain: `inferred`, `any-domain`.
  `login` fits three routes (no domain, `admin.example.test`, `env(REPORTS_DOMAIN)`), so no route is
  chosen and the edge goes to the placeholder.
- `pricing` has no route at `/{locale}/v2/pricing`; the placeholder says which domain and base were assumed.

## Must NOT be emitted

1. A merged node for the plain `/login` and the `env(REPORTS_DOMAIN)` `/login`: they are two routes.
2. An edge from `contact-us` on `v2.products` to `route:GET:/contact-us`.
3. `/login` on `admin.login` linked to `route:GET:/login` as `certain`, or to anything on `shop.example.test`.
4. A `certain` edge from `layouts.app`'s `faq`.
5. A `certain` edge to `route:GET:{tenant}.example.test/dashboard` from `orphan`.
6. A route id that spells an `env(...)` domain by its run-time value, or drops the domain
   (`route:GET:/reports`).
7. An element for `https://other.test/login` (an external host).
8. An edge from `/login` on `v2.products` to `route:GET:admin.example.test/login`.
9. An edge from `orphan`'s `login` to any real route.
10. A route for `/offers` or `/settings` at the bare URI (`route:GET:/offers`, `route:GET:/settings`), or any
    link matched to the `{?}` or `{config(shop.prefix)}` route by its URI.

## What a scan still gets wrong

The nodes and links above are what a scan gives. Each change of the series removes something here; the last one
deletes this section.

- `mapit:doctor` does not yet name the domain or the base in its "no route" message.
- There is no scored accuracy test for this file yet.
