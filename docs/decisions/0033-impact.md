# 0033. Impact: what depends on this?

Status: accepted

## Context

The map reads forwards: button → route → controller → service → table. Before changing a model,
service, table or view, a developer asks the opposite: which screens and endpoints could this
break? The graph already holds the answer.

## Decision

- `php artisan mapit:impact {target}` walks the graph backwards from the target. The viewer's
  "What depends on this?" button does the same walk in JavaScript, from the same lists
  (`Impact\ImpactRules`, embedded in the page), so the two do not drift.
- Followed backwards: `contains`, `includes`, `navigates_to`, `submits_to`, `triggers`,
  `handled_by`, `validated_by`, `authorized_by`, `protected_by`, `calls`, `reads`, `writes`,
  `maps_to_table`, `dispatches`, `schedules`, `requests_external`, `manages`, `registers`.
  `listens` is followed from the listener to its event, since dispatching the event runs it.
- Not followed, because nearly everything would then depend on everything: `relates_to`,
  `references`, `governs`, and a redirect from a controller action.
- A page that an affected action, route or service method renders, or an affected resource
  registers, is listed, but the walk stops there. `renders` is not otherwise followed. A service
  shows the pages of the affected method only (ADR 0037).
- The walk is method-aware (graph schema section 9, mirrored): a caller of `cancel()` is not
  affected by what only `create()` does.
- Breadth first, so each chain shown is a shortest one. Other paths may exist.
- A short class name that two classes share is rejected with both names. Never guess.
- The command exits 0 with a report and 2 for a target it cannot find or tell apart.

## Consequences

- The answer is only as complete as the graph: dynamic calls Mapit cannot read are missing, so
  "nothing depends on it" is not proof that deleting it is safe.
- A view's own report lists the pages that include it, not the routes that render it.
- A link in a shared layout makes every page using the layout affected. That is accurate, and
  the chain shows why.
