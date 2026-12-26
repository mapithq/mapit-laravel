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
  const SEARCHED = 60, WORK = 3e6, STARTS = 8, SHIFTS = [0, -30, 30, -60, 60], LABEL_WIDTH = 44, LABEL_HEIGHT = 12;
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

  /* A layer too tall for one column continues in the next one. A row is as tall as its label, and two
     columns are far enough apart for their widest labels. `shift` moves a layer up or down. */
  const draw = (lists, shift) => {
    const positions = {};
    let x = 0, first = 0, last = 0, previous = null;
    const layer = new Map();
    lists.forEach((list, at) => {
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
            positions[id] = { x: Math.round(x), y: y + GAP / 2 + CIRCLE };
            layer.set(id, at);
            first = Math.min(first, y);
            last = Math.max(last, y + heights[i]);
          }
          y += heights[i];
        });
      }
    });
    /* Columns are wide and rows are short: spread the rows towards the shape of the space they are drawn in,
       which takes nothing from the zoom. */
    const stretch = aspect && last > first ? Math.min(3, Math.max(1, (x + COLUMN) / aspect / (last - first))) : 1;
    for (const [id, p] of Object.entries(positions)) p.y = Math.round(p.y * stretch + (shift[layer.get(id)] || 0));
    return positions;
  };

  /* Each layer, in turn, is ordered by where the neighbors in the layer before it stand, then neighbors
     swap places while that removes a crossing. Every order met on the way is kept as a candidate. */
  const sets = columns.map(list => new Set(list));
  const orders = start => {
    const lists = start.map(list => [...list]), met = [lists.map(list => [...list])], place = new Map();
    const number = list => list.forEach((id, i) => place.set(id, i - (list.length - 1) / 2));
    lists.forEach(number);
    const crossed = (a, b, side) => {
      let count = 0;
      for (const x of links.get(a)) if (side.has(x)) for (const y of links.get(b)) if (side.has(y) && place.get(x) > place.get(y)) count++;
      return count;
    };
    for (let sweep = 0; sweep < 8; sweep++) {
      const back = sweep % 2;
      for (let step = 1; step < lists.length; step++) {
        const i = back ? lists.length - 1 - step : step, list = lists[i], side = sets[back ? i + 1 : i - 1];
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
      met.push(lists.map(list => [...list]));
    }
    return met;
  };

  /* Too many nodes to try orders one by one: the sweeps alone decide. */
  if (nodes.length > SEARCHED) return draw(orders(columns).at(-1), []);

  /* What a drawing costs: lines that cross, lines that run through a node, and edge labels, which sit half
     way along their line, on each other or on a node. */
  const lines = [...new Set(edges.filter(e => byId.has(e.from) && byId.has(e.to) && e.from !== e.to)
    .map(e => JSON.stringify([e.from, e.to].sort())))].sort().map(pair => JSON.parse(pair));
  const side = (a, b, c) => Math.sign((b.x - a.x) * (c.y - a.y) - (b.y - a.y) * (c.x - a.x));
  const cost = positions => {
    const drawn = lines.map(([from, to]) => {
      const a = positions[from], b = positions[to];
      return { from, to, a, b, x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
    });
    let total = 0;
    drawn.forEach((line, i) => {
      const { from, to, a, b } = line, dx = b.x - a.x, dy = b.y - a.y, length = dx * dx + dy * dy || 1;
      for (let j = i + 1; j < drawn.length; j++) {
        const other = drawn[j];
        if (Math.abs(line.x - other.x) < LABEL_WIDTH && Math.abs(line.y - other.y) < LABEL_HEIGHT) total++;
        if (other.from === from || other.from === to || other.to === from || other.to === to) continue;
        if (side(a, b, other.a) * side(a, b, other.b) < 0 && side(other.a, other.b, a) * side(other.a, other.b, b) < 0) total += 3;
      }
      for (const n of nodes) {
        const p = positions[n.id];
        if (Math.abs(line.x - p.x) < ((n.width || 0) + LABEL_WIDTH) / 2 && line.y > p.y - CIRCLE - LABEL_HEIGHT / 2 && line.y < p.y - CIRCLE + (n.height || 0) + LABEL_HEIGHT / 2) total++;
        if (n.id === from || n.id === to) continue;
        const t = Math.max(0, Math.min(1, ((p.x - a.x) * dx + (p.y - a.y) * dy) / length));
        if (Math.hypot(p.x - a.x - t * dx, p.y - a.y - t * dy) < CIRCLE + 4) total += 2;
      }
    });
    return total;
  };

  /* The cheapest of the orders the sweeps meet from two starts, then changes to it one at a time (two
     places of a layer swapped, a layer moved up or down) for as long as one makes it cheaper. The number
     of drawings tried is bounded by what one costs to weigh, not by time, so that it stays fast and gives
     the same graph the same drawing. */
  let best = null, lists = null, shift = columns.map(() => 0), tried = 0;
  const tries = Math.min(1500, Math.ceil(WORK / (lines.length * (lines.length / 2 + nodes.length) || 1)));
  const attempt = (order, moved) => {
    const positions = draw(order, moved), total = cost(positions);
    tried++;
    if (best && total >= best.total) return false;
    best = { total, positions };
    lists = order;
    shift = moved;
    return true;
  };
  // A fixed sequence, so that the same graph always gets the same starts.
  let seed = 1;
  const shuffled = list => {
    const out = [...list];
    for (let i = out.length - 1; i > 0; i--) {
      seed = seed * 48271 % 2147483647;
      const j = seed % (i + 1);
      [out[i], out[j]] = [out[j], out[i]];
    }
    return out;
  };
  const starts = [columns, columns.map(list => [...list].reverse()), ...Array.from({ length: STARTS }, () => columns.map(shuffled))];
  for (const start of starts) {
    if (tried >= tries) break;
    for (const order of orders(start)) if (tried < tries) attempt(order, shift);
  }
  for (let changed = true; changed && best.total > 0 && tried < tries;) {
    changed = false;
    for (let at = 0; at < lists.length && tried < tries; at++) {
      for (let i = 0; i < lists[at].length; i++) {
        for (let j = i + 1; j < lists[at].length && tried < tries; j++) {
          const order = lists.map(list => [...list]);
          [order[at][i], order[at][j]] = [order[at][j], order[at][i]];
          if (attempt(order, shift)) changed = true;
        }
      }
      for (const by of SHIFTS) if (tried < tries && attempt(lists, shift.map((v, k) => k === at ? by : v))) changed = true;
    }
  }
  const positions = best.positions;
  return positions;
}
if (typeof module !== 'undefined') module.exports = { layeredPositions, useLayers };
