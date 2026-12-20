# 0027. Inertia URLs and the component graph

Status: accepted

## Context

PRs 2 to 4 read links, forms and router calls from Vue, React and Svelte files, but an app that
builds URLs with Ziggy (`route('orders.show', id)`) or Wayfinder (`import { store } from
'@/actions/...'`) gave elements with no edge, and a link in a layout or child component was on no page.

## Decision

- **Ziggy**: a target that is exactly one `route('name', ...)` call (also `this.route`, and with a
  `+ '?query'` tail) is a `route` target. It becomes a `route:?:{name}` placeholder; the Resolver links it by name, as for Blade.
- **Wayfinder**: imports are read per file. A specifier ending in `actions/<Namespace/Controller>`
  gives the action `Class@method` (named import = method; default import plus `.method`, or
  `__invoke`); one ending in `routes[/a/b]` gives a route name `a.b.name`. `.url()`, `.get()`,
  `.form()` and so on are ignored. The element's method comes from the surrounding verb; when
  the code does not state one (`router.visit(store())`, `<Form {...store.form()}>`), the
  element is marked `meta.method_guessed` and the route's own method wins.
- **Spread forms**: `{...x.form()}` (React, Svelte) and `v-bind="x.form()"` (Vue) are read like `action`.
- **Names built by the app**: Ziggy names may carry a prefix the static route list does not
  show. A script route name that matches nothing may match the one route whose name ends with
  `.<name>`; the edge is `inferred` with `meta.resolved_by = name-suffix`. Two matches leave it unresolved.
- **Component graph**: components imported (by relative path or alias, extension probed) and
  used as a tag, and layouts named by `defineOptions({ layout })`, `export const layout`,
  `Page.layout =` or `export { default as layout }`, become `page:inertia::@/<path>` nodes
  (`meta.kind` component or layout) reached from the page by `includes` (`meta.via`). A
  component's own elements belong to it once (the Blade partial rule). Search is breadth first, capped at 400 files.

## Consequences

Components outside `resources/js` and dynamic tags (`<component :is>`) are not followed
(known-issues). The suffix match can pick the wrong one of several apps' routes only when exactly one name ends with it.

## Amendment: plain anchors (2026-12-20)

`<a>` is read in Vue, React and Svelte files, its `href` as `<Link href>` is. External URLs, `mailto:`, `#`,
`javascript:` and an empty `href` give nothing. What the click handler does decides the rest:

| The `<a>` | Result |
|---|---|
| no click handler | `link` element and edge |
| the handler visits a URL | elements from the calls; the `href` is ignored |
| cancels the click (`.prevent`, `preventDefault`) and visits nothing | no element |
| any other click handler | element with an `inferred` edge to the `href`, `meta.handler: script` |

A `preventDefault` inside a named function is not seen. Elements from anchors are numbered after all other elements
of their file, so no existing id changes. An anchor follows `<base href>` and an Inertia visit does not: when a view
with `@inertia` or `<x-inertia::app>` is part of a document with `<base href>`, relative anchors are unresolved
(`reason: base-tag`) and other relative links resolve as before. `router.on()` listeners are not read.
