# 0041. Links to static files are not routes

Status: accepted

## Context

`<a href="/images/menu.pdf">` and `<a href="{{ url('files/terms.pdf') }}">` point at files in `public/`, not at routes.
Mapit gave each a `route:?:` placeholder, an `unresolved` entry (`by: uri`) and a `mapit:doctor` line ("No route for
GET /files/terms.pdf"). In a real app that was noise on every file link.

## Decision

Precision over recall. Element ids do not change. `schema_version` stays 1.

- `Support\StaticFiles` says a path is a static file when its last segment has an extension from a fixed list (images,
  fonts, `pdf`, office files, archives, audio, video, `css`, `js`, `map`, `txt`, `csv`), when it starts with
  `storage/`, `build/` or `vendor/` (folders Laravel serves from `public/`), or when the file exists under `public/`.
  `json`, `xml`, `rss`, `ics` and paths without an extension are static files only by the last rule, because they are
  often routes.
- `TargetParser` gives such a literal the target kind `asset` (the value is the path, as for a URI).
- `BladeExtractor` keeps the element with the id it had, writes `meta.target_kind: asset` and `meta.file`
  (`public/<path>`, only when the file exists), and a `navigates_to` edge to the placeholder with `meta.asset: true`.
- `InertiaExtractor` does the same for a literal target of a link, form or button in a Vue, React or Svelte component
  (a path that starts with `/`, not `//`), with the same element, edge and placeholder meta.
- A route wins. The extractor does not know the routes, so the Resolver decides: when a route has the URI, the edge is
  kept as for any link; otherwise the edge and the placeholder are dropped, with no `unresolved` entry. The doctor then
  sees nothing. A placeholder that something else also points at (a controller `redirect()`) is kept.
- The viewer shows "Static file" and the path in the element's details, and draws no edge.
- `asset()`, `secure_asset()` and `mix()` still give no element, and `Vite::asset()` stays dynamic. Owner decision,
  2026-12-15: no noise and no id change for existing graphs.

## Consequences

- A link to a file that a route also serves (`/sitemap.xml`) keeps its edge. A literal path does not match a route with
  a parameter (`/orders/1/invoice.pdf` against `/orders/{order}/invoice.pdf`, known issue U3), so that link is a file
  with no edge.
- The extension list can hide a real missing route: a link to `/report.csv` whose route was deleted is now silent. It
  was a broken link before and is still one; it just is not reported. A route with that URI still wins.
- `public/` may hold build output that is not in git; the `storage/`, `build/` and `vendor/` rule covers the usual
  folders.
- Script URLs are out of scope here; a later change for rendered views can reuse `StaticFiles`.
