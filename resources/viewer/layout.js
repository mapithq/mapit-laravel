/* The layout of the neighborhood view (ADR 0043). Plain data in and out, so it can be run without a page. */

/* Fewer drawn nodes than this are laid out in layers, this many or more by force: in layers, a large
   neighborhood is small to read and crosses many more lines. */
const LAYERS_BELOW = 20;

/* `chosen` is what the reader set with the button, null until they do. */
function useLayers(count, chosen) {
  return chosen === null ? count < LAYERS_BELOW : chosen;
}

/* Where the nodes go: columns that follow the chain, left to right. `width` and `height` of a node are
   what it takes drawn, its label included, which hangs under the circle. */
function layeredPositions(nodes, edges, focus, aspect) {
  /* The column a type starts in: page, element, route, action, what it calls, model, table. */
  const RANK = { page: 0, panel: 0, ui_element: 1, resource: 1, route: 2, scheduler: 2, command: 2, controller_action: 3, middleware: 3,
    service: 4, form_request: 4, policy: 4, event: 4, listener: 4, job: 4, notification: 4, mailable: 4, external_api: 5, model: 5, table: 6 };
  const COLUMN = 180, WRAPPED = 170, MAX_ROWS = 12, ROW = 61, SLOT = 26, GAP = 20, BETWEEN = 16, CIRCLE = 11;
  const byId = new Map(nodes.map(n => [n.id, n]));
  const rank = id => Object.hasOwn(RANK, byId.get(id).type) ? RANK[byId.get(id).type] : 4;

  /* The way the chain runs along an edge, or null for an edge that does not say: a redirect goes back, and
     two models or two tables are peers. `listens` is stored from the listener to the event. */
  const direction = e => {
    if (e.type === 'relates_to' || e.type === 'references' || e.from === e.to) return null;
    if (e.type === 'navigates_to' && byId.get(e.from).type === 'controller_action') return null;
    return e.type === 'listens' ? [e.to, e.from] : [e.from, e.to];
  };
  const after = new Map(), before = new Map(), around = new Map(nodes.map(n => [n.id, []]));
  const push = (map, key, value) => { if (!map.has(key)) map.set(key, []); map.get(key).push(value); };
  for (const e of edges) {
    if (!byId.has(e.from) || !byId.has(e.to)) continue;
    around.get(e.from).push(e.to);
    around.get(e.to).push(e.from);
    const way = direction(e);
    if (way) { push(after, way[0], way[1]); push(before, way[1], way[0]); }
  }
  const distances = next => {
    const found = new Map(byId.has(focus) ? [[focus, 0]] : []), queue = [...found.keys()];
    for (let i = 0; i < queue.length; i++) {
      for (const id of next.get(queue[i]) || []) if (!found.has(id)) { found.set(id, found.get(queue[i]) + 1); queue.push(id); }
    }
    return found;
  };
  const down = distances(after), up = distances(before);

  /* What calls the selected node stays left of it and what it calls stays right, whatever their types.
     A node that is both (a cycle) goes by the shorter way. */
  const column = id => {
    if (id === focus) return rank(id);
    const d = down.get(id), u = up.get(id);
    if (d !== undefined && (u === undefined || d <= u)) return Math.max(rank(id), rank(focus) + d);
    if (u !== undefined) return Math.min(rank(id), rank(focus) - u);
    return rank(id);
  };
  const layers = new Map(), columnOf = new Map(nodes.map(n => [n.id, column(n.id)]));
  const keys = [...new Set(columnOf.values())].sort((a, b) => a - b), index = new Map(keys.map((key, i) => [key, i]));
  for (const n of [...nodes].sort((a, b) => a.id < b.id ? -1 : 1)) push(layers, index.get(columnOf.get(n.id)), n.id);
  const columns = keys.map((key, i) => layers.get(i));

  /* An edge that skips layers holds a slot in each one it passes, so that it takes part in the ordering
     and nodes are not put in its way. */
  const links = new Map(nodes.map(n => [n.id, new Set()])), slots = new Set();
  const link = (a, b) => { links.get(a).add(b); links.get(b).add(a); };
  for (const e of edges) {
    if (!byId.has(e.from) || !byId.has(e.to) || e.from === e.to) continue;
    let [a, b] = [e.from, e.to].sort((x, y) => columnOf.get(x) - columnOf.get(y));
    const from = index.get(columnOf.get(a)), to = index.get(columnOf.get(b));
    if (from === to) continue;
    for (let i = from + 1; i < to; i++) {
      const slot = '\u0000' + e.from + '\u0000' + e.to + '\u0000' + i;
      if (!slots.has(slot)) { slots.add(slot); links.set(slot, new Set()); columns[i].push(slot); }
      link(a, slot);
      a = slot;
    }
    link(a, b);
  }

  /* Fewer crossings: each layer, in turn, is ordered by where the neighbors in the layer before it stand,
     then neighbors swap places while that removes a crossing. */
  const place = new Map();
  const number = list => list.forEach((id, i) => place.set(id, i - (list.length - 1) / 2));
  columns.forEach(number);
  const crossed = (a, b, side) => {
    let count = 0;
    for (const x of links.get(a)) if (side.has(x)) for (const y of links.get(b)) if (side.has(y) && place.get(x) > place.get(y)) count++;
    return count;
  };
  const sets = columns.map(list => new Set(list));
  for (let sweep = 0; sweep < 8; sweep++) {
    const back = sweep % 2;
    for (let step = 1; step < columns.length; step++) {
      const i = back ? columns.length - 1 - step : step, list = columns[i], side = sets[back ? i + 1 : i - 1];
      const middle = new Map(list.map(id => {
        const others = [...links.get(id)].filter(other => side.has(other));
        return [id, others.length ? others.reduce((sum, other) => sum + place.get(other), 0) / others.length : place.get(id)];
      }));
      list.sort((a, b) => middle.get(a) - middle.get(b));
      number(list);
      for (let j = 0; j + 1 < list.length; j++) {
        if (crossed(list[j + 1], list[j], side) < crossed(list[j], list[j + 1], side)) { [list[j], list[j + 1]] = [list[j + 1], list[j]]; number(list); }
      }
    }
  }

  /* A layer too tall for one column continues in the next one. A row is as tall as its label, and two
     columns are far enough apart for their widest labels. */
  const positions = {};
  let x = 0, first = 0, last = 0, previous = null;
  columns.forEach(list => {
    const parts = Math.ceil(list.length / MAX_ROWS), size = Math.ceil(list.length / parts);
    for (let part = 0; part < parts; part++) {
      const ids = list.slice(part * size, (part + 1) * size);
      const width = Math.max(0, ...ids.map(id => byId.has(id) ? byId.get(id).width || 0 : 0));
      const heights = ids.map(id => byId.has(id) ? Math.max(ROW, (byId.get(id).height || 0) + GAP) : SLOT);
      if (previous !== null) x += Math.max(part ? WRAPPED : COLUMN, (previous + width) / 2 + BETWEEN);
      previous = width;
      let y = -heights.reduce((sum, h) => sum + h, 0) / 2;
      ids.forEach((id, i) => {
        if (byId.has(id)) {
          positions[id] = { x: Math.round(x), y: Math.round(y + GAP / 2 + CIRCLE) };
          first = Math.min(first, y);
          last = Math.max(last, y + heights[i]);
        }
        y += heights[i];
      });
    }
  });
  /* Columns are wide and rows are short: spread the rows towards the shape of the space they are drawn in,
     which takes nothing from the zoom. */
  if (aspect && last > first) {
    const stretch = Math.min(3, Math.max(1, (x + COLUMN) / aspect / (last - first)));
    for (const p of Object.values(positions)) p.y = Math.round(p.y * stretch);
  }
  return positions;
}
if (typeof module !== 'undefined') module.exports = { layeredPositions, useLayers };
