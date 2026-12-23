# 0032. Doctor: problems found in the graph

Status: accepted

## Context

The graph already holds what is needed to spot common mistakes: a link to a route name that does
not exist, a route nothing links to, a model with no migration. Users asked for one command that
lists them and can fail a CI job, and for the same list in the viewer.

## Decision

- `Doctor\Doctor` runs after the resolver, inside `Scanner`, and stores its result in
  `metadata.problems`. The viewer and `mapit:doctor` read the same list, so they never disagree.
  Checks read the graph; they never add or change nodes or edges.
- One check class per problem `code`. Each problem has `severity`, `message`, `fix`, and `file`,
  `line` and `node` when known.
- Severities. **High** is for what certainly breaks at run time and cannot be a false positive in
  practice: a link, form or button whose literal `route('name')` names no route (the page throws
  when it renders). **Medium** is likely broken or unsafe, but a static reading can be wrong:
  a form without a CSRF token (a script may add it), a route without the access middleware that
  all its controller's other routes have, a missing view or route name used outside a link, a
  model with no migration. **Low** is worth a look: routes nothing in the app leads to, public
  controller methods no route calls, tables no model uses, run-time route names.
- `mapit:doctor` exits 1 when any problem is high, whatever `--severity` lists, and 2 for an
  invalid option. It writes nothing; `mapit:scan` stays the command that writes files.
- Heuristics are narrow on purpose, to keep noise down:
  - Orphaned routes skip API routes (`/api`, `routes/api.php`, the `api` group), the home page and
    package routes; a redirect counts as leading to a route, and so does a panel or resource that
    registers the page the route renders (Filament navigation).
  - Missing auth compares routes of one controller class, and only when exactly one of them is open,
    at least two others are protected and none uses `guest`. Sign-in flows (login, register,
    password reset, verification, OAuth callbacks, webhooks) are skipped by URI or name.
    Controllers that mix public and private routes are not reported.
  - Unrouted actions read `app/Http/Controllers` (the graph has routed actions only); a class with
    no routed method is one problem, not one per method.
  - Models without migrations are skipped when the app has no migrations at all.
  - Tables without models skip framework and common package tables, and pivots (a relation's
    `pivot_table`, the `belongsToMany` naming rule, or two or more foreign keys).
  - A route name that a link uses is reported once, as `broken_link`, not again as `unresolved`.
- Blade forms record a missing token as `meta.csrf: false`: no `@csrf`, no `_token` input and no
  `csrf_field()` / `csrf_token()` between `<form>` and `</form>`. Inertia forms are not checked:
  Inertia sends the token itself.

## Amendment: a route read under a condition and its negation (2026-12-23)

`route_conditions_conflict` (`low`) reports a route that the scan read under a condition and under its negation
(`shop_enabled()` and `! (shop_enabled())`). Taken as written, it is registered only if the call answers differently
the second time, so it may never be. It is a possibility: Mapit reads source text and runs none of it, so the severity
is `low` (only `high` fails `mapit:doctor`; the exit code does not change), the message says "if ... gives the same
answer both times", and the fix says when to leave the code as it is. The route stays on the map and in the graph.

- It reads `meta.condition_conflict` (ADR 0034, amendment), which is set only for conditions that give the same answer
  each time they are read, compared by resolved name, and never for a path Mapit may have read wrongly (a chain made or
  changed in a `switch`, `try` or loop; the negation of a chain held before an `if` unless the assignment is directly in
  that `if`'s arm and not behind an `elseif`). A route read once without the conflict has none, and a conflict whose two
  conditions are on one line is skipped.
- One problem per cause: routes of one file under one pair of `if` lines are one problem, with the count; a definition
  read under several prefixes or domains counts once. It names the route file and the first route, both `if` lines,
  and points the fix at the second one.
- In runtime mode only a route the router did not register is reported (one it registered can register).
- A `config()` condition whose key either file sets (`config(['k' => ...])`, `Config::set('k', ...)`) is skipped: it
  can differ between the two reads.
- What it misses is in known issue R21: different literals of one key, `env()` against `config()`, a repeated
  condition in an `elseif`, `a() && ! a()` in one condition, conditions on variables or calls on calls.

## Consequences

- `graph.json` gains `metadata.problems`; `ui_element` may gain `meta.csrf`. Schema stays v1:
  both are additions consumers may ignore.
- Every check is static, so the messages say "possibly" where that is true, and fixes say when
  to leave the code as it is.
- New checks are a class and a line in `Doctor`'s list.
- On a real app the first draft reported 61 problems; after the panel and sign-in rules, 51, all low
  (48 routes nothing in the code leads to, mostly called from Vue code Mapit does not read yet,
  one table, two run-time route names). Orphaned routes are therefore the noisiest check, and why it
  is low severity.
