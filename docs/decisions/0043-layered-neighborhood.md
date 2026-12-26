# 0043. Layout of the neighborhood view

Date: 2026-12-25. Status: accepted.

## Context

The viewer drew the neighborhood of a node with a force layout (`cose`). Callers and callees landed on
any side, differently on each run, so the direction of a chain had to be read edge by edge.

## Decision

- A neighborhood with fewer than 20 drawn nodes (`LAYERS_BELOW` in `resources/viewer/layout.js`) is laid
  out in columns that follow the chain: page, element, route, action, what it calls, model, table.
  What calls the selected node is left of it and what it calls is right, whatever their types. A redirect
  and a link between two models or two tables say nothing about that order; `listens` is read from the
  event to the listener. A column of more than 12 nodes continues in the next one.
- With 20 nodes or more, the force layout stays.
- A `Layers` button next to `Depth` switches by hand. It shows the layout in use. Once pressed, the choice
  holds for the page while the node or the depth changes; a reload returns to the automatic rule.
- The order within a column is searched, not taken from one pass: the sweeps run from several starts with a
  fixed sequence, then places are swapped and columns moved up or down while that gives fewer crossing lines,
  lines through a node or edge labels on top of each other or of a node. The number of drawings tried is
  bounded by what one costs to weigh, not by time, so a graph is always drawn the same. Above 60 drawn
  nodes, reachable only with the button, one pass decides, as before.
- Both layouts draw the same nodes and edges. Trace, "What depends on this?" and the hub list are unchanged.
- Rows and columns are spaced by the drawn size of the labels, because Cytoscape wraps a long one.

## Why not layers everywhere

These counts are from before the order was searched.

Counts over 243 drawings from two real applications, force layout first, layers second:

| Drawn nodes | Label overlaps | Edge crossings | Zoom |
|---|---|---|---|
| under 20 | 1298 to 1137 | 404 to 590 | 1.12 to 1.19 |
| 20 to 39 | 5807 to 2666 | 10610 to 20497 | 0.63 to 0.66 |
| 40 or more | 215705 to 28406 | 635000 to 1730455 | 0.41 to 0.29 |

The slowest drawing went from 4.05 s to 0.43 s. Layers have fewer overlapping labels at every size and
more crossing lines at every size; in the largest neighborhoods they are also smaller to read. So they are
the default only where the neighborhood is small, and the button covers the rest.

`breadthfirst` from the selected node, which Cytoscape already has, was also tried: it does not keep
callers and callees on opposite sides, and on the fixtures it crossed far more lines.

## Consequences

- More edges can cross than with the force layout. The layout is not random: the same graph is drawn the same.
- Choosing the order takes up to about 0.2 s for 60 nodes, where one pass took under 20 ms.
- `graph.json` is unchanged, so an old graph opens with either layout.
- The layout is plain JavaScript and its tests run it in Node; they are skipped where Node is missing.
