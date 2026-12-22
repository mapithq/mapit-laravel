# 0042. Route origins and routes that depend on the host

Status: accepted (the `--host` part; route origin tracing and the static fallback are added with their code)

## Context

Some apps load a route file only when the request host matches a domain, for example `if (request()->getHost() ===
config('shop.panel_host'))` in a route service provider. Under artisan the host is `localhost`, so the file is never
loaded and a runtime scan misses its routes. In one real app a runtime scan found a handful of its several hundred
admin routes, and a few hundred links became placeholders.

The command cannot fix this itself: route files load while the application boots (`RouteServiceProvider` loads them in
a `booted()` callback), before `handle()` runs.

## Spike (2026-12-16, Laravel 11.57.2, 12.77.0 and 13.47.0, the same result on all three)

A probe at the end of `routes/web.php`, run with `php artisan route:list`:

| Child process got | `request()->getHost()` | `$_SERVER['HTTP_HOST']` |
|---|---|---|
| nothing | `localhost` | unset |
| `HTTP_HOST`, `SERVER_NAME`, `HTTPS` in the environment | `localhost` | the host |
| `APP_URL` in the environment (`.env` has another value) | the host, and its scheme | unset |
| both | the host | the host |
| `-d auto_prepend_file=` setting `$_SERVER['HTTP_HOST']` | `localhost` | the host |
| both variables, config cached | `localhost` | the host |

- `SetRequestForConsole` (identical in the three versions) builds `request()` from `config('app.url')`, and
  `Request::create()` overwrites `HTTP_HOST` and `SERVER_NAME` inside that request. Only `APP_URL` changes `request()`.
  The process environment wins over `.env`.
- The PHP CLI puts environment variables into `$_SERVER`, so code that reads `$_SERVER['HTTP_HOST']` sees it without
  any prepend file.
- `-d auto_prepend_file=` replaces one that is already set. Herd sets one (its dump loader).

## Decision

- `mapit:scan --host=<host[:port]>` (repeatable, at most 5) with `--scheme=http|https` (default `http`). Runtime mode
  only.
- Each host gets one child process, `php -d auto_prepend_file=… artisan mapit:scan --internal-host-run`. A second
  application in the same process is rejected: the two would share facades and static state.
- `resources/host-prepend.php` sets `HTTP_HOST`, `SERVER_NAME`, `SERVER_PORT`, `REQUEST_SCHEME` and `HTTPS` in
  `$_SERVER`; `APP_URL` is set in the child's environment. The spike shows that environment variables alone would reach
  `$_SERVER` in the CLI; the prepend file is what the plan decided (owner, 2026-12-16).
- `-d` replaces a prepend file that is already configured, so the parent passes that one along and Mapit's file loads it
  after setting the variables.
- The routes come back in a file named by `MAPIT_HOST_RUN`, so that what the app prints while booting cannot corrupt
  them. What the child prints is passed through as it comes (to stderr with `--json`).
- Values `.env` put into the parent's environment are removed from the child's, so it reads the file again and
  `${APP_URL}` inside it follows the new host.
- The parent merges routes by id: the plain run first, then each host in the order given. A route that only a host run
  loaded has `meta.read_with_host`. `metadata.scan_host` lists the hosts that were read and the scheme. No other value
  from the app or its environment is written; the host is the one the developer passed.
- A host run that fails is reported with the exception class and first line, the plain result is kept, nothing is
  retried, and the command exits with the child's exit code. It exits 1 when the child succeeded but its routes could
  not be added because the parent could not read its own router.
- A warning says when the host may not work: routes cached, config cached, or `request()` in the child did not report
  the host.

## Amendment: the static fallback (route origins PR 8)

A runtime scan that does not load a route file drops the whole file silently. The usual cause is a condition that is
false under the command line, and it is what `--host` is for. Without `--host` the reader now falls back to the code:

- After the router is read (and the `--host` runs merged), a route file the static reader sees loaded, none of whose
  routes the runtime set holds, is read from the code and its routes are added. A route file counts as registered when a
  runtime route names it as its file (the static match, by id, with the same action when two files share a URI), or
  when a booted route the reader could not match by id (an unreadable prefix) has the name, or the methods and the
  action, of one of its routes. There is no route trace yet (layer 1 of the plan), so this is the test by ids.
- It never replaces a runtime route: only ids the runtime set does not have are added. It never touches a file that
  registered at least one route. With `--host`, a file the host loaded is runtime and is not read statically.
- An added route is `inferred` and carries `meta.not_registered_at_runtime: true`, `meta.not_registered_reason`
  (`condition` when the reader found a condition, else `unknown`) and the condition meta of ADR 0034 (`condition`,
  `condition_kind`, `condition_site`: the `if` that guards the file). Edges that end at such a route are `inferred`.
  `metadata.route_fallback` is `{files, routes}`; it is absent when nothing was added.
- It is on by default, because a scan that silently drops a file is worse than one that adds its routes marked
  inferred. `mapit:scan --no-static-fallback` turns it off (owner decision, 2026-12-16). The `--host` child process
  never uses it.
- `mapit:doctor` still reports `route_file_not_loaded_at_runtime` for such a file: the route nodes it holds are marked
  and do not count as registered.
- Not done here: `group_not_registered` (PR 9) and the route trace.

## Consequences

- A host run boots the app as a web request for that host would: boot code that needs a database or a request can
  fail. That is reported, not hidden.
- When two hosts load different files with the same method and URI, the first host's route is kept.
- `schema_version` stays 1.
- The fallback can add a file that did load when its routes could not be matched to the router's by id, name or action
  (known issue R18). Such routes carry the mark, so they can be told apart.
