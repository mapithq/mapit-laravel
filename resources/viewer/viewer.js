(function () {
'use strict';

const data = JSON.parse(document.getElementById('mapit-graph').textContent);
const context = JSON.parse(document.getElementById('mapit-context').textContent);
const params = new URLSearchParams(location.search);
if (params.get('dir') === 'rtl') document.documentElement.dir = 'rtl';

const COLORS = {
  page: '#0ea5e9', ui_element: '#06b6d4', route: '#8b5cf6', controller_action: '#2563eb', form_request: '#d946ef',
  service: '#14b8a6', model: '#16a34a', table: '#a16207', event: '#f59e0b', listener: '#ea580c', job: '#dc2626',
  notification: '#db2777', mailable: '#be185d', command: '#475569', scheduler: '#0f766e',
  policy: '#e11d48', middleware: '#64748b', external_api: '#7c3aed',
  panel: '#334155', resource: '#65a30d',
};
/* Edges a chain follows. LEAF edges are shown but not expanded: they lead to another chain. */
const FOLLOW = ['contains', 'includes', 'navigates_to', 'submits_to', 'handled_by', 'validated_by', 'authorized_by',
  'calls', 'reads', 'writes', 'dispatches', 'schedules', 'requests_external', 'maps_to_table', 'renders', 'relates_to', 'triggers', 'registers', 'manages'];

/* What a person reads for each edge type. The type itself stays in the tooltip. */
const EDGE_TEXT = {
  contains: 'contains', includes: 'includes', renders: 'renders', navigates_to: 'links to', submits_to: 'submits to',
  handled_by: 'handled by', protected_by: 'protected by', validated_by: 'validated by', authorized_by: 'checked by',
  calls: 'calls', reads: 'reads', writes: 'writes', relates_to: 'related to', maps_to_table: 'stored in',
  references: 'refers to', dispatches: 'dispatches', listens: 'listens to', schedules: 'schedules', governs: 'policy for',
  requests_external: 'calls external service', registers: 'registers', manages: 'manages', triggers: 'triggers',
};
const edgeName = type => EDGE_TEXT[type] || type;
/* A page that brings in a Livewire component's view embeds it: the edge is `includes`, with the directive. */
const isEmbed = e => e.type === 'includes' && e.meta.directive === 'livewire';
/* A query that bypasses the models (ADR 0038): what it does to the table, and its part in the query when that is not the main one. */
const queryWords = e => [e.meta.operation, ['join', 'subquery'].includes(e.meta.role) ? e.meta.role : null].filter(Boolean).join(' · ');
const queryText = e => e.meta.operation ? ' · ' + queryWords(e) : '';
const edgeText = e => (isEmbed(e) ? 'embeds' : edgeName(e.type)) + queryText(e);
/* Meta keys a person can use, by name. Any other key is shown under "Advanced". */
const META_TEXT = {
  client: 'Front end', component: 'Component', kind: 'Kind', props: 'Props', visible_if: 'Shown when', method: 'Method',
  target: 'Goes to', page: 'On page', label_key: 'Translation key', label_expr: 'Text built in code', class: 'Class',
  table: 'Table', methods: 'HTTP methods', uri: 'URI', name: 'Name', queue: 'Queue', queued: 'Queued', channels: 'Channels',
  casts: 'Casts', interface: 'Interface', slug: 'Slug', model: 'Model', path: 'Path', features: 'Features', tasks: 'Tasks',
  authorize: 'Authorize', guarded: 'Guarded', morph_to: 'Morph relations', broadcasts: 'Broadcasts', method_guessed: 'HTTP verb guessed',
  livewire: 'Livewire component', filament: 'Filament', layout: 'Layout', sections: 'Sections', roles: 'Roles', group: 'Group',
  operation: 'Operation', table_via: 'Table name from', role: 'Role in query',
  condition_conflict: 'Conditions that may contradict each other', plain_php: 'Plain PHP view (not scanned)', not_registered_at_runtime: 'Not registered in this run', not_registered_reason: 'Why it is not registered', domain: 'Domain', domain_source: 'Domain written as', uri_unreadable: 'URI not readable (prefix is not a literal)',
};
/* The values of a query edge's meta, in words. A value not listed is shown as it is. */
const QUERY_VALUES = {
  operation: { unknown: 'not known, the caller may write' },
  table_via: { literal: 'text in the code', constant: 'class constant' },
  role: { target: 'main table', join: 'joined table', subquery: 'in a subquery' },
  via: { 'query-builder': 'query builder', 'raw-sql': 'raw SQL' },
};
const queryValue = (key, value) => Object.hasOwn(QUERY_VALUES[key], value) ? QUERY_VALUES[key][value] : text(value);
/* Why the table of a query could not be read: in a sentence, and in a few words. */
const QUERY_REASONS = {
  variable: ['takes its table or connection name from a variable', 'name from a variable'],
  property: ['takes its table or connection name from a property', 'name from a property'],
  config: ['takes its table or connection name from config() or env()', 'name from config() or env()'],
  expression: ['builds its table or connection name in code', 'name built in code'],
  'raw-sql': ['is raw SQL that Mapit cannot read', 'raw SQL not read'],
};
const queryReason = (reason, form) => Object.hasOwn(QUERY_REASONS, reason) ? QUERY_REASONS[reason][form]
  : ['names a table Mapit cannot read (' + reason + ')', reason][form];
const plainValue = value => value === true ? 'yes' : value === false ? 'no' : text(value);
/* A route read under a condition and under its negation: both, with the line of each `if`, in one sentence. */
const conflictText = c => `${c.condition} (${c.site.file}:${c.site.line}) and ${c.negation} (${c.negation_site.file}:${c.negation_site.line})`;
const metaValue = (key, value) => key === 'condition_conflict' && value && value.site && value.negation_site ? conflictText(value) : plainValue(value);

const nodes = new Map(data.nodes.map(n => [n.id, n]));
const out = new Map(), inc = new Map();
const push = (map, key, value) => { if (!map.has(key)) map.set(key, []); map.get(key).push(value); };
for (const e of data.edges) { push(out, e.from, e); push(inc, e.to, e); }

const livewireViews = new Set(data.edges.filter(isEmbed).map(e => e.to));
/* Buttons that only JavaScript handles lead nowhere: they stay off the map until asked for (ADR 0039). */
/* A script element with a navigates_to / submits_to edge still goes somewhere (a link with a tracking handler), so it stays. */
const isScriptButton = id => nodes.get(id).meta.handler === 'script'
  && !(out.get(id) || []).some(e => e.type === 'navigates_to' || e.type === 'submits_to');
const scriptButtons = data.nodes.filter(n => isScriptButton(n.id)).length;

/* A page that is really a part of other pages: a layout or component, or a view that others include and no route or controller renders. */
const renderedIds = new Set(data.edges.filter(e => e.type === 'renders').map(e => e.to));
const includedBy = new Map();
for (const e of data.edges) if (e.type === 'includes') { if (!includedBy.has(e.to)) includedBy.set(e.to, new Set()); includedBy.get(e.to).add(e.from); }
const isPart = n => n.type === 'page' && (['layout', 'component'].includes(n.meta.kind) || (includedBy.has(n.id) && !renderedIds.has(n.id)));
const SHARED = 3;
const sharedCount = id => includedBy.has(id) ? includedBy.get(id).size : 0;
const isSharedPart = id => isPart(nodes.get(id)) && sharedCount(id) >= SHARED;

const state = { hidden: new Set(), certainOnly: false, selected: null, depth: 2, trace: null, impact: null, drawAnyway: null, role: '', scripts: false, layers: null };
let dimmed = new Set();
const dim = id => dimmed.has(id) ? 'dimmed ' : '';
const usable = e => !state.certainOnly || e.confidence === 'certain';
const wanted = id => state.scripts || !isScriptButton(id);
const shown = id => !state.hidden.has(nodes.get(id).type) && wanted(id);

/* ---------- DOM helpers (graph text only ever goes through textContent) ---------- */
function el(tag, attrs, ...children) {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs || {})) {
    if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
    else if (v !== null && v !== false && v !== undefined) node.setAttribute(k, v);
  }
  node.append(...children.flat().filter(c => c !== null && c !== undefined && c !== false));
  return node;
}
const $ = id => document.getElementById(id);
const dot = type => el('span', { class: 'dot', style: 'background:' + (COLORS[type] || '#888'), title: type });
/* A route that answers on one domain only says so: two `/login` routes on different domains must not look alike. */
const domainChip = node => node.type === 'route' && !node.meta.unresolved && typeof node.meta.domain === 'string' && node.meta.domain ? el('span', { class: 'domain', title: 'This route answers only on ' + node.meta.domain }, node.meta.domain) : null;
/* A route read from the code only: the router of this run did not register it (the static fallback, ADR 0042). */
const unregisteredChip = node => node.type === 'route' && node.meta.not_registered_at_runtime === true
  ? el('span', { class: 'unregistered', title: 'Read from the code: the router did not register this route in this run' + (node.meta.condition ? ' (loaded under ' + node.meta.condition + ')' : '') }, 'not registered in this run') : null;
const label = node => el('bdi', { dir: 'auto', title: node.meta.label_key ? 'Text for the key ' + node.meta.label_key : node.meta.label_expr ? 'Text built in code: ' + node.meta.label_expr : null }, node.label, domainChip(node) ? ' ' : null, domainChip(node), unregisteredChip(node) ? ' ' : null, unregisteredChip(node));
const nodeLink = (id, extra) => {
  const n = nodes.get(id);
  return el('button', { type: 'button', class: 'link ' + dim(id) + (n.confidence === 'inferred' ? 'inferred ' : '') + (extra || ''), 'data-id': id, title: n.type + (n.file ? ' · ' + n.file + (n.line ? ':' + n.line : '') : ''), onclick: () => select(id) }, label(n));
};

/* ---------- trace engine (docs/graph-schema.md section 9) ---------- */
const arrivalFor = (id, edge) => nodes.get(id).type === 'controller_action'
  ? (nodes.get(id).meta.method || id.split('@')[1] || null)
  : ((edge && edge.meta.method) || null);
const keyOf = step => step.id + '\u0000' + (step.method || '');
const start = id => ({ id, method: arrivalFor(id, null), edge: null, leaf: false });

function rawChildren(step) {
  if (step.leaf) return [];
  const result = [];
  const from = nodes.get(step.id);
  for (const e of out.get(step.id) || []) {
    if (!usable(e) || !FOLLOW.includes(e.type)) continue;
    // Class-level nodes mix methods: only follow what starts in the method we arrived at.
    if (e.meta.from_method && e.meta.from_method !== step.method) continue;
    const leaf = ['renders', 'relates_to', 'registers', 'manages'].includes(e.type) || (e.type === 'navigates_to' && from.type === 'controller_action');
    result.push({ id: e.to, method: arrivalFor(e.to, e), edge: e, leaf });
  }
  if (from.type === 'event') {
    // Stored listener -> event, followed backwards.
    for (const e of inc.get(step.id) || []) {
      if (e.type === 'listens' && usable(e)) result.push({ id: e.from, method: e.meta.method || 'handle', edge: e, leaf: false });
    }
  }
  return result.sort((a, b) => FOLLOW.indexOf(a.edge.type) - FOLLOW.indexOf(b.edge.type) || nodes.get(a.id).label.localeCompare(nodes.get(b.id).label));
}

/* Hidden types are skipped over, so the chain below them stays reachable. */
function children(step, skipped = new Set()) {
  const result = [], keys = new Map();
  for (const child of rawChildren(step)) {
    // Unlike a hidden type, a hidden script button is not skipped over: its guards are its own, not the page's.
    if (!wanted(child.id)) continue;
    let found = [child];
    if (!shown(child.id)) {
      if (skipped.has(keyOf(child))) continue;
      skipped.add(keyOf(child));
      found = children(child, skipped);
    }
    for (const c of found) {
      const first = keys.get(keyOf(c));
      if (!first) { keys.set(keyOf(c), c); result.push(c); }
      // One row per table and method: the other operations of the queries join it (ADR 0038).
      else if (first.edge.meta.operation && c.edge.meta.operation) first.also = [...(first.also || []), c.edge, ...(c.also || [])];
    }
  }
  return result;
}

const counts = new Map();
function reachCount(step) {
  const key = keyOf(step) + (step.leaf ? '!' : '');
  if (!counts.has(key)) {
    const seen = new Set([keyOf(step)]), ids = new Set(), queue = [step];
    while (queue.length) for (const c of children(queue.pop())) {
      if (seen.has(keyOf(c))) continue;
      seen.add(keyOf(c)); ids.add(c.id); queue.push(c);
    }
    ids.delete(step.id);
    counts.set(key, ids.size);
  }
  return counts.get(key);
}

/* ---------- view as role (static and approximate) ---------- */
const GUEST = 'guest';
const rulesOf = item => (item.meta.access || []).filter(r => r.confidence === 'certain');
function passes(rule, role) {
  if (rule.mode === 'guest') return role === GUEST;
  // A guest has no role, so a negated condition holds for them.
  if (role === GUEST) return rule.negated || !['auth', 'role', 'permission', 'role_or_permission'].includes(rule.mode);
  // Which permissions a role holds lives in the database, so only role lists can exclude it.
  if (rule.mode !== 'role') return true;
  const has = rule.match === 'all' ? rule.roles.every(r => r === role) : rule.roles.includes(role);
  return rule.negated ? !has : has;
}
/* A route, a view element or an include edge. */
const allowed = (item, role) => rulesOf(item).every(rule => passes(rule, role));

/* Everything the given routes lead to over certain edges. Another route is never entered: it is judged on its own. */
function reach(routes, role) {
  const certainOnly = state.certainOnly;
  state.certainOnly = true;
  const ids = new Set(routes.map(r => r.id)), seen = new Set(), queue = routes.map(r => start(r.id));
  while (queue.length) {
    for (const c of rawChildren(queue.pop())) {
      if (c.edge.type === 'relates_to' || nodes.get(c.id).type === 'route' || seen.has(keyOf(c))) continue;
      if (role && !(allowed(c.edge, role) && allowed(nodes.get(c.id), role))) continue;
      seen.add(keyOf(c));
      ids.add(c.id);
      // A rendered view belongs to the chain here, so its contents count.
      queue.push(c.edge.type === 'renders' ? { ...c, leaf: false } : c);
    }
  }
  state.certainOnly = certainOnly;
  return ids;
}

/* Dimmed: reached from some route but from none the role can open. What no route reaches is left alone. */
function dimmedFor(role) {
  if (!role) return new Set();
  const routes = data.nodes.filter(n => n.type === 'route');
  const open = reach(routes.filter(r => allowed(r, role)), role);
  const result = new Set([...reach(routes)].filter(id => !open.has(id)));
  for (const n of data.nodes) {
    if (n.type !== 'ui_element') continue;
    if (!allowed(n, role)) result.add(n.id);
    const targets = (out.get(n.id) || []).filter(e => (e.type === 'navigates_to' || e.type === 'submits_to') && e.confidence === 'certain');
    if (targets.length && targets.every(e => !allowed(nodes.get(e.to), role))) result.add(n.id);
  }
  return result;
}

/* The edges that lead to one step, and what its queries do, each once. */
const stepEdges = step => [step.edge, ...(step.also || [])];
const stepText = step => [...new Set(stepEdges(step).map(e => edgeText(e) + (e.confidence === 'inferred' ? ' (inferred)' : '')))].join(', ');

/* ---------- route origins (ADR 0042) ---------- */
/* "file:line", as `feeds_routes` writes a site. */
const atLine = key => { const cut = key.lastIndexOf(':'); return { file: key.slice(0, cut), line: Number(key.slice(cut + 1)) || 1 }; };
const lineKey = at => `${at.file}:${at.line}`;
const routeSites = new Map([].concat(data.metadata.route_sites || []).map(site => [lineKey(site), site]));
/* The line a `dynamic` route counts at, as `metadata.route_sites` counts it: a classified site among the lines that
   registered it, else the registering line. */
function siteOf(n) {
  const at = n.meta.registered_at;
  if (n.meta.dynamic !== true || !at) return null;
  return [at, ...[].concat(n.meta.registered_via || [])].find(frame => (routeSites.get(lineKey(frame)) || {}).kind) || at;
}
const word = value => el('code', {}, text(value));
/* What a site registers its routes from, to follow "routes"; nothing for a line the code reader did not classify. */
function siteSource(site) {
  const named = (value, before, after, bare) => value ? [before, word(value), after] : [bare];
  switch (site && site.kind) {
    case undefined: case null: return [];
    case 'database': return named(site.table, 'from the ', ' table', 'from the database');
    case 'config': return named(site.key, 'from the config key ', '', 'from configuration');
    case 'array': return ['from an array in the code' + (site.count ? ` (${site.count} ${site.count === 1 ? 'item' : 'items'})` : '')];
    case 'files': return named(site.pattern, 'from files matched by ', '', 'from files it finds at run time');
    case 'data_file': return named(site.path, 'from the data file ', '', 'from a data file');
    case 'package': return named(site.provider, 'from route files that ', ' loads', 'from route files that a provider loads');
    case 'macro': return named(site.macro, 'with the route macro ', '', 'with a route macro');
    case 'attributes': return ['from route attributes' + (site.classes ? ` (${site.classes} ${site.classes === 1 ? 'class' : 'classes'})` : '')];
    case 'folio': return named([].concat(site.paths || []).join(', '), 'from Folio pages at ', '', 'from Folio pages');
    case 'unknown': return ['from a source Mapit could not identify'];
    default: return ['(kind: ', word(site.kind), ')'];
  }
}
const siteGuard = site => site && site.guard ? el('div', {}, 'Around it in the code: ', [].concat(site.guard).flatMap((g, i) => [i ? ', ' : null, word(g)])) : null;
const frameList = frames => frames.flatMap((frame, i) => [i ? ', ' : null, location_(frame)]);

/* Where a route was registered. A static scan and an older graph have none of these keys, and then nothing is said. */
function originSection(n, take) {
  const at = take('registered_at'), via = [].concat(take('registered_via') || []), by = take('registered_by');
  const inPackage = take('registered_in_vendor') === true, name = take('registered_package'), from = take('generated_from');
  const counted = siteOf(n), site = counted && routeSites.get(lineKey(counted));
  take('dynamic');
  const here = !!counted && !!at && lineKey(counted) === lineKey(at);
  const total = site && site.routes > 0 ? site.routes : 0;
  const share = total === 1 ? 'the only route' : `one of ${total} routes`;
  const source = siteSource(site);
  const lines = [
    at ? ['Registered at ', location_(at), total && here ? ` (${share} from this line)` : null] : null,
    total && !here ? [share[0].toUpperCase() + share.slice(1) + ' counted at ', location_(counted)] : null,
    via.length ? ['Registered through ', ...frameList(via)] : null,
    inPackage ? ['Registered in a package', ...(name ? [': ', word(name)] : [])] : null,
    by === 'framework' ? ['Registered by the framework: no line of the app or of a package did it.'] : null,
    from && from.kind === 'database' && from.table ? ['Generated from the ', word(from.table), ' table.']
      : source.length ? ['The code ', ...(here ? ['at this line'] : ['at ', location_(counted)]), ' registers routes ', ...source, '.'] : null,
    site && site.defined_at ? ['The macro is defined at ', location_(site.defined_at)] : null,
    siteGuard(site),
    n.meta.dynamic === true ? ['Reading the code did not find this route. That does not prove that it is generated.'] : null,
  ].filter(Boolean);
  return lines.length ? section('Registration', lines.map(line => el('div', {}, line))) : [];
}

/* The sites that registered routes from a table. */
function feedsSection(keys) {
  return section('Routes registered from this table', el('ul', {}, [].concat(keys).map(key => {
    const site = routeSites.get(key);
    const count = !site || site.routes === undefined ? null
      : site.routes === 0 ? 'no route counted in this run' : `${site.routes} ${site.routes === 1 ? 'route' : 'routes'} in this run`;
    return el('li', {}, location_(atLine(key)), count ? el('span', { class: 'edge-type' }, ` ${count}`) : null, siteGuard(site));
  })));
}

/* The `dynamic` routes under the line that registered them, the line with the most first. */
function siteGroups() {
  const groups = new Map();
  for (const n of data.nodes) {
    const at = n.type === 'route' && shown(n.id) && siteOf(n);
    if (at) push(groups, lineKey(at), n);
  }
  if (!groups.size) return [];
  const sorted = [...groups].sort((a, b) => b[1].length - a[1].length || a[0].localeCompare(b[0]));
  return [el('details', { class: 'group' }, el('summary', {}, `Dynamic routes by registration site (${sorted.length})`),
    sorted.map(([key, routes]) => {
      const source = siteSource(routeSites.get(key));
      return el('details', { class: 'site' }, el('summary', {}, word(key), source.length ? [' ', ...source] : null, ` (${routes.length})`),
        el('ul', { class: 'tree' }, routes.sort((a, b) => a.label.localeCompare(b.label)).map(n => treeItem(start(n.id), new Set()))));
    }))];
}

/* ---------- tree ---------- */
function treeItem(step, ancestors) {
  const cycle = ancestors.has(keyOf(step));
  const count = cycle ? 0 : reachCount(step);
  const item = el('li');
  let list = null;
  const twisty = el('button', { type: 'button', class: 'twisty', 'aria-expanded': 'false', 'aria-label': 'Expand', disabled: count === 0 }, count ? '▸' : '');
  twisty.addEventListener('click', () => {
    const open = twisty.getAttribute('aria-expanded') !== 'true';
    twisty.setAttribute('aria-expanded', String(open));
    twisty.textContent = open ? '▾' : '▸';
    if (!list) {
      const path = new Set(ancestors).add(keyOf(step));
      list = el('ul', {}, children(step).map(c => treeItem(c, path)));
      item.append(list);
    }
    list.hidden = !open;
  });
  item.append(el('div', { class: 'row' }, twisty, dot(nodes.get(step.id).type),
    nodeLink(step.id, step.id === state.selected ? 'selected' : ''),
    // Before the method name: the column is narrow, and this is what tells the queries apart.
    step.edge && step.edge.meta.operation ? el('span', { class: 'edge-type' }, stepText(step)) : null,
    step.method && nodes.get(step.id).type !== 'controller_action' ? el('span', { class: 'edge-type code' }, step.method + '()') : null,
    count ? el('span', { class: 'count', title: 'Nodes reachable from here' }, String(count)) : null,
    cycle ? el('span', { class: 'count' }, '↻ already shown') : null));
  return item;
}

function renderTree() {
  counts.clear();
  const byLabel = (a, b) => a.label.localeCompare(b.label);
  const allPages = data.nodes.filter(n => n.type === 'page').sort(byLabel);
  const pages = allPages.filter(n => !isPart(n)), parts = allPages.filter(isPart);
  const reached = new Set(), seen = new Set(), queue = allPages.map(p => start(p.id));
  while (queue.length) {
    const step = queue.pop();
    for (const c of rawChildren(step)) if (!seen.has(keyOf(c))) { seen.add(keyOf(c)); reached.add(c.id); queue.push(c); }
  }
  const schedulers = data.nodes.filter(n => n.type === 'scheduler');
  const orphans = data.nodes.filter(n => n.type === 'route' && !reached.has(n.id)).sort(byLabel);
  const group = (title, list, closed) => {
    // A hidden root type hands its place to its visible children.
    const steps = new Map();
    for (const n of list) {
      for (const s of shown(n.id) ? [start(n.id)] : children(start(n.id))) steps.set(keyOf(s), s);
    }
    if (!steps.size) return [];
    const items = el('ul', { class: 'tree' }, [...steps.values()].map(s => treeItem(s, new Set())));
    return closed ? [el('details', { class: 'group' }, el('summary', {}, `${title} (${steps.size})`), items)] : [el('div', { class: 'group' }, `${title} (${steps.size})`), items];
  };
  $('tree').replaceChildren(...group('Pages', pages), ...group('Layouts & components', parts, true), ...group('Scheduled tasks', schedulers), ...group('Routes not reached from a page', orphans), ...siteGroups());
  if (!$('tree').children.length) $('tree').append(el('p', { class: 'muted' }, 'Nothing to show with these filters.'));
}

/* ---------- graph ---------- */
const MAX_NODES = 250;
/* A node with more direct neighbors than this is listed, not drawn. */
const HUB = 40;
const cy = cytoscape({ container: $('graph'), wheelSensitivity: 1, minZoom: 0.1, maxZoom: 3 });
cy.on('tap', 'node', event => select(event.target.id()));

function graphStyle() {
  const css = getComputedStyle(document.documentElement);
  const v = name => css.getPropertyValue(name).trim();
  return [
    { selector: 'node', style: { 'background-color': 'data(color)', label: 'data(label)', color: v('--text'), 'font-size': 10, 'text-valign': 'bottom', 'text-margin-y': 4, 'text-wrap': 'wrap', 'text-max-width': 180, width: 22, height: 22 } },
    { selector: 'node.unregistered', style: { 'border-width': 2, 'border-style': 'dashed', 'border-color': v('--warn') } },
    { selector: 'node.focus', style: { 'border-width': 4, 'border-color': v('--text') } },
    { selector: 'edge', style: { width: 1.5, 'line-color': v('--border'), 'target-arrow-color': v('--muted'), 'target-arrow-shape': 'triangle', 'curve-style': 'bezier', label: 'data(label)', 'font-size': 8, color: v('--muted'), 'text-rotation': 'autorotate', 'text-background-color': v('--bg'), 'text-background-opacity': 1 } },
    { selector: 'edge.query-builder, edge.raw-sql', style: { 'line-color': COLORS.table, 'target-arrow-color': COLORS.table, 'text-wrap': 'wrap', 'text-rotation': 'none' } },
    { selector: 'edge.raw-sql', style: { 'line-style': 'dotted' } },
    // Last, so that an inferred edge looks inferred whatever made it.
    { selector: 'edge.inferred', style: { 'line-style': 'dashed', 'line-color': v('--warn'), 'target-arrow-color': v('--muted') } },
    { selector: '.dimmed', style: { opacity: 0.2 } },
  ];
}

/* Middleware is a badge on what it protects, and an edge only around a selected middleware. */
const drawable = (e, focus) => usable(e) && (e.type !== 'protected_by' || e.to === focus);

function neighborsOf(id, focus) {
  const result = new Map();
  for (const e of [...(out.get(id) || []), ...(inc.get(id) || [])]) {
    const other = e.from === id ? e.to : e.from;
    if (other !== id && drawable(e, focus) && shown(other)) push(result, other, e);
  }
  return result;
}

/* Inertia: the client framework of a page, and whether a page node is really a layout or component. */
const CLIENTS = { vue3: 'Vue 3', vue2: 'Vue 2', vue: 'Vue', react: 'React', svelte: 'Svelte' };
function clientBadge(n) {
  if (n.type !== 'page' || !n.id.startsWith('page:inertia::') || !n.meta.client) return '';
  return `‹${CLIENTS[n.meta.client] || n.meta.client}${n.meta.kind ? ' ' + n.meta.kind : ''}›`;
}

const livewireBadge = id => livewireViews.has(id) ? '‹Livewire›' : '';

function badges(id) {
  const names = (out.get(id) || []).filter(e => e.type === 'protected_by' && usable(e) && shown(e.to))
    .sort((a, b) => (a.meta.position || 0) - (b.meta.position || 0)).map(e => `[${nodes.get(e.to).label}]`);
  const shared = isSharedPart(id) ? `shared by ${sharedCount(id)} pages` : '';
  return [clientBadge(nodes.get(id)), livewireBadge(id), shared, ...new Set(names)].filter(Boolean).join(' ');
}

function neighborhood(id) {
  const ids = new Set([id]);
  let frontier = [id], truncated = false, collapsed = 0;
  for (let d = 0; d < state.depth; d++) {
    const next = [];
    for (const current of frontier) {
      const around = neighborsOf(current, id);
      // Another hub on the way is shown, but not fanned out.
      if (current !== id && (around.size > HUB || isSharedPart(current))) { collapsed++; continue; }
      for (const other of around.keys()) {
        if (ids.has(other)) continue;
        if (ids.size >= MAX_NODES) { truncated = true; continue; }
        ids.add(other); next.push(other);
      }
    }
    frontier = next;
  }
  const edges = data.edges.filter(e => drawable(e, id) && ids.has(e.from) && ids.has(e.to));
  return { ids, edges, truncated, collapsed };
}

/* ---------- hub list ---------- */
function groupOf(n) {
  if (n.type !== 'route') return n.type;
  const uri = n.meta.uri || n.label.slice(n.label.indexOf(' ') + 1);
  return 'route /' + (uri.split('/').filter(Boolean)[0] || '');
}

function renderHub(around) {
  const box = $('hub');
  const list = el('div');
  const fill = query => {
    const groups = new Map();
    for (const [id, edges] of around) {
      const n = nodes.get(id);
      if (query && !score(query, `${n.label} ${n.type}`)) continue;
      push(groups, groupOf(n), { n, types: [...new Set(edges.map(edgeText))].join(', ') });
    }
    list.replaceChildren(...[...groups].sort((a, b) => a[0].localeCompare(b[0])).map(([name, items]) => el('details', { open: '' },
      el('summary', {}, `${name} (${items.length})`),
      el('ul', {}, items.sort((a, b) => a.n.label.localeCompare(b.n.label)).map(({ n, types }) =>
        el('li', {}, dot(n.type), ' ', nodeLink(n.id), ' ', el('span', { class: 'edge-type' }, types)))))));
    if (!groups.size) list.append(el('p', { class: 'muted' }, 'No matches'));
  };
  box.replaceChildren(
    el('p', {}, `${around.size} direct neighbors: listed instead of drawn. `,
      el('button', { type: 'button', onclick: () => { state.drawAnyway = state.selected; renderGraph(); } }, `Draw all ${around.size} anyway (crowded, may be slow)`)),
    el('input', { type: 'search', placeholder: 'Filter neighbors…', 'aria-label': 'Filter neighbors', oninput: e => fill(e.target.value.trim().toLowerCase()) }),
    list);
  fill('');
}

/* What the graph draws: a line per edge, except queries. Those between the same two nodes that look alike
   (reads or writes, query builder or raw SQL, certain or inferred) are one line that lists what they do. */
function graphLines(edges) {
  const lines = new Map();
  edges.forEach((e, i) => {
    const query = !!e.meta.operation;
    const key = query ? JSON.stringify([e.from, e.to, e.type, e.meta.via, e.confidence]) : i;
    if (!lines.has(key)) lines.set(key, { edge: e, words: new Set(), query });
    if (query) lines.get(key).words.add(queryWords(e));
  });
  return [...lines.values()].map(({ edge: e, words, query }) => {
    // Several go one under another, so that the label stays narrow.
    const label = query ? e.type + ' · ' + [...words].join(', ').replaceAll(', ', ',\n') : isEmbed(e) ? 'embeds' : e.type;
    return { source: e.from, target: e.to, label, classes: dim(e.from) + dim(e.to) + (query ? e.meta.via + ' ' : '') + e.confidence };
  });
}

/* The neighborhood in columns that follow the chain (layout.js). */
function layered(view) {
  // The drawn box, not the text: Cytoscape wraps a long label over lines the text does not have.
  const at = layeredPositions(
    cy.nodes().map(n => { const box = n.boundingBox({ includeLabels: true }); return { id: n.id(), type: nodes.get(n.id()).type, width: box.w, height: box.h }; }),
    view.edges, state.selected, cy.width() / cy.height());
  return { name: 'preset', positions: node => at[node.id()], padding: 30, animate: false };
}

/* The button shows the layout in use. It is off where there is nothing to switch. */
function showLayersButton(on) {
  $('layers').disabled = on === null;
  $('layers').setAttribute('aria-pressed', String(!!on));
}

function renderGraph() {
  showLayersButton(null);
  cy.elements().remove();
  $('graph-note').textContent = '';
  const around = state.selected && !state.trace && !state.impact && state.drawAnyway !== state.selected ? neighborsOf(state.selected, state.selected) : null;
  const listed = !!around && around.size > HUB;
  $('hub').hidden = !listed;
  $('graph').hidden = listed;
  if (listed) { renderHub(around); return; }
  if (!state.selected) { $('graph-note').textContent = 'Select a node to see its neighborhood.'; return; }
  let view;
  if (state.impact) {
    const ids = new Set([...state.impact.ids].filter(id => id === state.impact.target || shown(id)).slice(0, MAX_NODES));
    view = { ids, edges: state.impact.edges.filter(e => ids.has(e.from) && ids.has(e.to)) };
    $('graph-note').textContent = state.impact.ids.size > MAX_NODES ? `Showing ${MAX_NODES} of ${state.impact.ids.size} affected nodes; the list below has them all.` : 'Showing what depends on the selected node.';
  } else if (state.trace) {
    const ids = new Set([state.trace[0].id]), edges = new Set();
    for (const s of state.trace.slice(1)) { ids.add(s.id); for (const e of stepEdges(s)) edges.add(e); }
    view = { ids, edges: [...edges].filter(e => ids.has(e.from) && ids.has(e.to)) };
    $('graph-note').textContent = 'Showing the traced chain.';
  } else {
    view = neighborhood(state.selected);
    if (view.truncated) $('graph-note').textContent = `Limited to ${MAX_NODES} nodes; lower the depth.`;
    else if (view.collapsed) $('graph-note').textContent = `${view.collapsed} shared node(s) (a layout, a component or a node with more than ${HUB} links) are shown but not opened. Select one to list its links.`;
    else if (TRACEABLE.includes(nodes.get(state.selected).type)) $('graph-note').textContent = 'To follow one path from here, press Trace.';
  }
  cy.add([...view.ids].map(id => ({ group: 'nodes', data: { id, label: [nodes.get(id).label, nodes.get(id).type === 'route' && !nodes.get(id).meta.unresolved ? nodes.get(id).meta.domain : null, badges(id)].filter(Boolean).join('\n'), color: COLORS[nodes.get(id).type] || '#888' }, classes: dim(id) + (nodes.get(id).meta.not_registered_at_runtime === true ? 'unregistered ' : '') + (id === state.selected ? 'focus' : '') })));
  cy.add(graphLines(view.edges).map(({ source, target, label, classes }, i) => ({ group: 'edges', data: { id: 'edge ' + i, source, target, label }, classes })));
  cy.style(graphStyle());
  cy.resize();
  const root = state.impact ? state.impact.target : state.trace && state.trace[0].id;
  const layers = !root && useLayers(cy.nodes().length, state.layers);
  if (!root) showLayersButton(layers);
  cy.layout(root
    ? { name: 'breadthfirst', directed: !state.impact, direction: state.impact ? 'leftward' : 'rightward', roots: [root], spacingFactor: 0.9, nodeDimensionsIncludeLabels: true, padding: 30, animate: false }
    : layers ? layered(view)
    : { name: 'cose', animate: false, padding: 30, nodeDimensionsIncludeLabels: true, nodeRepulsion: 12000, idealEdgeLength: 90 }).run();
  if (cy.zoom() > 1.4) { cy.zoom(1.4); cy.center(); }
}

/* ---------- trace ---------- */
const TRACEABLE = ['page', 'ui_element', 'route', 'controller_action'];

function runTrace(id) {
  const steps = [], seen = new Set();
  const walk = (step, level) => {
    // A table is listed again when another caller does something else to it.
    const key = keyOf(step) + (step.edge && step.edge.meta.operation ? stepText(step) : '');
    if (seen.has(key)) return;
    seen.add(key);
    steps.push({ ...step, level });
    for (const child of children(step)) {
      // "To the database": model relations are not part of what this chain touches.
      if (child.edge.type !== 'relates_to') walk(child, level + 1);
    }
  };
  walk(start(id), 0);
  return steps;
}

function renderSteps() {
  const box = $('steps');
  box.hidden = !state.trace && !state.impact;
  if (state.impact) { renderImpact(box); return; }
  if (!state.trace) return;
  box.replaceChildren(
    el('button', { type: 'button', onclick: () => { state.trace = null; renderSteps(); renderGraph(); } }, 'Close trace'),
    el('p', { class: 'muted' }, 'What this triggers, in order: each line is the next thing reached, indented under the one that reaches it.'),
    el('ol', {}, state.trace.map(s => {
      const n = nodes.get(s.id);
      return el('li', { style: `padding-inline-start:${s.level * 16}px` },
        s.edge ? el('span', { class: 'edge-type' }, `${s.also ? stepText(s) : edgeText(s.edge)}${s.method && n.type !== 'controller_action' ? ' ' + s.method + '()' : ''}${!s.also && s.edge.confidence === 'inferred' ? ' (inferred)' : ''} → `) : null,
        dot(n.type), ' ', el('button', { type: 'button', class: 'link ' + dim(s.id), onclick: () => showDetail(s.id) }, label(n)), ' ',
        s.edge ? location_(s.edge.evidence[0]) : location_(n));
    })));
}

/* ---------- impact: what depends on this? (same rules as mapit:impact, ADR 0033) ---------- */
const RULES = context.impact;

/* The edges that lead from a node to whatever depends on it. */
function callers(state) {
  const type = nodes.get(state.id).type;
  const aware = state.method && RULES.method_aware.includes(type);
  const calls = e => !aware || !e.meta.method || e.meta.method.toLowerCase() === state.method.toLowerCase();
  const found = (inc.get(state.id) || [])
    .filter(e => usable(e) && calls(e) && RULES.follow.includes(e.type) && !(e.type === 'navigates_to' && nodes.get(e.from).type === RULES.redirect_from))
    .map(e => ({ id: e.from, method: e.meta.from_method || null, edge: e }));
  if (type === 'listener') {
    for (const e of out.get(state.id) || []) if (e.type === 'listens' && usable(e) && calls(e)) found.push({ id: e.to, method: null, edge: e });
  }
  // One step is kept per caller: a method that reads and writes a table is shown writing it.
  if (type === 'table') found.sort((a, b) => (b.edge.type === 'writes') - (a.edge.type === 'writes'));
  return found;
}

/* Breadth first, so the chain kept for each node is a shortest one. */
function impactOf(target) {
  const first = { id: target, method: null, edge: null, parent: null, callers: 0 };
  const queue = [first], seen = new Set([keyOf(first)]), reached = new Map();
  for (let i = 0; i < queue.length; i++) {
    const state = queue[i];
    if (!reached.has(state.id)) reached.set(state.id, state);
    for (const next of callers(state)) {
      state.callers++;
      if (seen.has(keyOf(next))) continue;
      seen.add(keyOf(next));
      queue.push({ ...next, parent: state, callers: 0 });
    }
  }

  const pages = new Map(), routes = [], background = new Map(), edges = new Set();
  const pageEntry = id => { if (!pages.has(id)) pages.set(id, { id, reason: null, elements: [] }); return pages.get(id); };
  let elements = 0, routeCount = 0;
  for (const state of reached.values()) {
    const type = nodes.get(state.id).type;
    if (state.edge) edges.add(state.edge);
    if (type === 'page') {
      pageEntry(state.id).reason = !state.edge ? 'is the target' : state.edge.type === 'includes' ? (isEmbed(state.edge) ? 'embeds ' : 'includes ') + nodes.get(state.edge.to).label : null;
    } else if (type === 'ui_element') {
      elements++;
      for (const e of inc.get(state.id) || []) {
        if (e.type !== 'contains' || !usable(e)) continue;
        pageEntry(e.from).elements.push(state);
        edges.add(e);
      }
    } else if (type === 'route') {
      routeCount++;
      const linked = (inc.get(state.id) || []).some(e => usable(e) && ['navigates_to', 'submits_to'].includes(e.type) && nodes.get(e.from).type === 'ui_element');
      if (!linked) routes.push(state);
    }
  }
  const shown_ = new Set();
  for (const state of queue) {
    const type = nodes.get(state.id).type, shows = RULES.shows[type];
    // A class that mixes methods is looked at once per affected method, any other node once.
    const aware = RULES.method_aware.includes(type);
    if (!shows || (!aware && reached.get(state.id) !== state) || (state.edge && state.edge.type === 'registers')) continue;
    const other = e => aware && state.method && e.meta.from_method && e.meta.from_method.toLowerCase() !== state.method.toLowerCase();
    for (const e of out.get(state.id) || []) {
      if (e.type !== shows || other(e) || !usable(e) || nodes.get(e.to).type !== 'page') continue;
      if (!pages.has(e.to)) pageEntry(e.to).reason = 'displays ' + nodes.get(state.id).label;
      shown_.add(e.to);
      edges.add(e);
    }
  }
  for (const state of queue) {
    if (!state.callers && ['scheduler', 'command', 'event', 'listener', 'job'].includes(nodes.get(state.id).type) && !background.has(state.id)) background.set(state.id, state);
  }

  const byLabel = (a, b) => nodes.get(a.id).label.localeCompare(nodes.get(b.id).label);
  const list = [...pages.values()].sort(byLabel);
  for (const page of list) page.elements.sort(byLabel);
  return {
    target, pages: list, routes: routes.sort(byLabel), background: [...background.values()].sort(byLabel),
    counts: { pages: list.length, elements, routes: routeCount },
    ids: new Set([...reached.keys(), ...pages.keys(), ...shown_]), edges: [...edges],
  };
}

/* The steps from an affected node down to the target. */
function chainOf(state) {
  const parts = [];
  for (let s = state; s.parent; s = s.parent) {
    const e = s.edge;
    parts.push(el('span', { class: 'edge-type', title: e.type }, ` → ${edgeText(e)}${e.type === 'calls' && e.meta.method ? ' ' + e.meta.method + '()' : ''}${e.confidence === 'inferred' ? ' (inferred)' : ''} `),
      nodeLinkHere(s.parent.id), ' ', location_(e.evidence[0]));
  }
  return el('div', { class: 'chain' }, parts);
}
/* Opens the details without leaving the list. */
const nodeLinkHere = id => el('button', { type: 'button', class: 'link ' + dim(id), onclick: () => showDetail(id) }, label(nodes.get(id)));

function renderImpact(box) {
  const found = state.impact, target = nodes.get(found.target);
  const count = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;
  const item = s => el('li', {}, dot(nodes.get(s.id).type), ' ', nodeLinkHere(s.id), ' ', location_(nodes.get(s.id)), chainOf(s));
  const group = (title, states) => states.length ? [el('h3', {}, title), el('ul', {}, states.map(item))] : [];
  box.replaceChildren(...[
    el('button', { type: 'button', onclick: () => { state.impact = null; renderSteps(); renderGraph(); } }, 'Close'),
    el('p', {}, el('strong', {}, 'What depends on ', label(target), ': '), `${count(found.counts.pages, 'page')}, ${count(found.counts.elements, 'UI element')}, ${count(found.counts.routes, 'route')}.`),
    ...found.pages.map(page => el('section', {},
      el('h3', {}, dot('page'), ' Page ', nodeLinkHere(page.id), page.reason ? el('span', { class: 'edge-type' }, ` ${page.reason}`) : null),
      el('ul', {}, page.elements.map(item)))),
    ...group('Routes no page links to', found.routes),
    ...group('Background', found.background),
    !found.pages.length && !found.routes.length && !found.background.length
      ? el('p', { class: 'muted' }, 'No page, route or scheduled task was found that depends on it. Code Mapit cannot read statically is not counted.') : null,
  ].filter(Boolean));
}

function showImpact() {
  state.trace = null;
  state.impact = impactOf(state.selected);
  renderSteps();
  renderGraph();
}

/* ---------- detail panel ---------- */
const EDITORS = {
  vscode: (path, line) => `vscode://file${encodeURI(path)}:${line}`,
  cursor: (path, line) => `cursor://file${encodeURI(path)}:${line}`,
  phpstorm: (path, line) => `phpstorm://open?file=${encodeURIComponent(path)}&line=${line}`,
};
const editor = Object.hasOwn(EDITORS, params.get('editor')) ? params.get('editor') : 'vscode';

function editorUrl(file, line) {
  let path = `${context.root.replace(/\\/g, '/').replace(/\/$/, '')}/${file}`;
  if (!path.startsWith('/')) path = '/' + path; // Windows drive letters
  if (editor === 'phpstorm' && /^\/[A-Za-z]:/.test(path)) path = path.slice(1);
  return EDITORS[editor](path, line || 1);
}

function location_(at) {
  if (!at || !at.file) return null;
  return el('a', { class: 'code', href: editorUrl(at.file, at.line), title: 'Open in editor (' + editor + ')' }, `${at.file}:${at.line}`);
}

const text = value => typeof value === 'object' && value !== null ? JSON.stringify(value) : String(value);
const section = (title, ...body) => [el('h3', {}, title), ...body.flat()];
const grid = (head, rows) => el('table', {}, el('tr', {}, head.map(h => el('th', {}, h))), rows.map(r => el('tr', {}, r.map(c => el('td', { class: 'code' }, c)))));

function metaSections(n) {
  const meta = { ...n.meta }, parts = [];
  const take = key => { const value = meta[key]; delete meta[key]; return value; };
  if (n.type === 'ui_element' && meta.target_kind === 'asset') {
    const file = take('file'), path = take('path');
    parts.push(...section('Static file', el('p', {}, 'Opens a file, not a route: ', el('code', {}, path), file ? [' (', el('code', {}, file), ')'] : null)));
  }
  if (n.type === 'route') parts.push(...originSection(n, take));
  const feeds = n.type === 'table' && take('feeds_routes');
  if (feeds) parts.push(...feedsSection(feeds));
  const unread = take('unresolved_queries');
  if (unread) {
    const queries = Object.entries(unread).map(([key, query]) => ({ ...query, ...atLine(key) })).sort((a, b) => a.file.localeCompare(b.file) || a.line - b.line);
    parts.push(...section('Unreadable queries',
      el('p', {}, `${queries.length === 1 ? '1 line has a query' : queries.length + ' lines have a query'} with a table Mapit cannot read.`),
      el('ul', {}, queries.map(q => el('li', {}, location_(q), el('div', { class: 'edge-type' },
        [q.operation === 'unknown' ? 'operation not known' : q.operation, queryReason(q.reason, 1), q.from_method ? 'in ' + q.from_method + '()' : null].filter(Boolean).join(' · ')))))));
  }
  const rules = take('rules');
  if (rules) parts.push(...section('Validation rules', grid(['Field', 'Rules'], Object.entries(rules).map(([f, r]) => [f, [].concat(r).join(' | ')]))));
  if (rules) take('fields');
  const columns = take('columns');
  if (columns) parts.push(...section('Columns', grid(['Name', 'Type', 'Flags'], columns.map(c => [c.name, c.type,
    ['nullable', 'unique', 'primary'].filter(f => c[f]).concat('default' in c ? ['default ' + text(c.default)] : []).join(', ')]))));
  const keys = take('foreign_keys');
  if (keys && keys.length) parts.push(...section('Foreign keys', grid(['Column', 'References', 'On delete'], keys.map(k => [k.column, k.references, k.on_delete || '']))));
  const access = take('access');
  if (access) parts.push(...section('Access', grid(['Mode', 'Needs one of', 'Confidence'], access.map(r => [(r.negated ? 'not ' : '') + r.mode + (r.match === 'all' ? ' (all)' : ''), [...new Set([...r.roles, ...r.abilities])].join(', '), r.confidence]))));
  if (n.type === 'policy') {
    const abilities = take('abilities');
    if (abilities) parts.push(...section('Abilities', el('ul', {}, abilities.map(a => el('li', {}, el('code', {}, a.name), ' ', location_(a))))));
  }
  const guards = (out.get(n.id) || []).filter(e => e.type === 'protected_by' && usable(e)).sort((a, b) => (a.meta.position || 0) - (b.meta.position || 0));
  if (guards.length) parts.push(...section('Middleware', el('ul', {}, guards.map(e => el('li', {}, nodeLink(e.to), [].concat(e.meta.parameters || []).length ? el('code', {}, ':' + [].concat(e.meta.parameters).join(',')) : null)))));
  if (n.type === 'external_api') {
    const users = take('used_by');
    if (users) parts.push(...section('Used by', el('ul', {}, users.map(id => el('li', {}, nodeLink(id))))));
    const configKeys = take('config_keys');
    if (configKeys) parts.push(...section('Config keys', el('ul', {}, configKeys.map(k => el('li', {}, el('code', {}, k))))));
  }
  const known = Object.entries(meta).filter(([k]) => k in META_TEXT), advanced = Object.entries(meta).filter(([k]) => !(k in META_TEXT));
  if (known.length) parts.push(...section('Details', grid(['Name', 'Value'], known.map(([k, v]) => [META_TEXT[k], metaValue(k, v)]))));
  if (advanced.length) parts.push(el('details', { class: 'advanced' }, el('summary', {}, 'Advanced (internal fields)'), grid(['Key', 'Value'], advanced.map(([k, v]) => [k, plainValue(v)]))));
  return parts;
}

function connections(title, edges, end, collapsed) {
  if (!edges.length) return [];
  const list = el('ul', {}, edges.map(e => el('li', {},
    el('span', { class: 'edge-type', title: e.type }, `${edgeText(e)}${e.meta.method ? ' ' + e.meta.method + '()' : ''}${e.meta.via ? ' · via ' + (e.meta.operation ? queryValue('via', e.meta.via) : e.meta.via) : ''}${e.meta.href ? ' · written as ' + e.meta.href : ''}${e.confidence === 'inferred' ? ' · inferred' : ''} `),
    nodeLink(e[end]), ' ', location_(e.evidence[0]),
    e.meta.operation ? el('div', { class: 'edge-type' }, ['operation', 'role', 'table_via']
      .filter(key => e.meta[key] && (key !== 'operation' || e.meta[key] === 'unknown'))
      .map(key => `${META_TEXT[key]}: ${queryValue(key, e.meta[key])}`).join(' · ')) : null,
    e.meta.base_route && nodes.has(e.meta.base_route) ? el('div', { class: 'edge-type' }, 'relative to ', nodeLink(e.meta.base_route)) : null)));
  return collapsed ? [el('details', {}, el('summary', {}, `${title} (${edges.length})`), list)] : section(`${title} (${edges.length})`, list);
}

function showDetail(id) {
  const box = $('detail');
  if (!id) { box.replaceChildren(el('p', { class: 'muted' }, 'Nothing selected.')); return; }
  const n = nodes.get(id);
  box.replaceChildren(...[
    el('div', { class: 'muted' }, dot(n.type), ` ${n.type} · ${n.confidence}`, clientBadge(n) ? ` · ${clientBadge(n)}` : '', livewireBadge(id) ? ` · ${livewireBadge(id)}` : ''),
    el('h2', {}, label(n)),
    el('button', { type: 'button', onclick: () => { if (state.selected === id) showImpact(); else { state.wantImpact = id; select(id); } } }, 'What depends on this?'),
    el('details', { class: 'advanced' }, el('summary', {}, 'Technical id'), el('code', {}, n.id), ' ', el('button', { type: 'button', onclick: () => { try { navigator.clipboard.writeText(n.id); } catch { /* clipboard may be blocked */ } } }, 'Copy')),
    dimmed.has(id) ? el('p', { class: 'edge-type' }, `Not reachable as ${state.role} (static estimate).`) : null,
    el('p', {}, n.file ? [location_(n), ' ', el('a', { href: editorUrl(n.file, n.line) }, 'Open in editor')] : el('span', { class: 'muted' }, 'No source file (vendor, framework or unresolved).')),
    ...metaSections(n),
    ...section('Evidence', n.evidence.map(ev => el('div', {}, location_(ev), el('span', { class: 'edge-type' }, ' ' + ev.extractor), el('pre', {}, el('code', {}, ev.snippet))))),
    ...connections('Links out', (out.get(id) || []).filter(e => usable(e) && e.type !== 'protected_by' && wanted(e.to)), 'to'),
    ...connections('Protects', (inc.get(id) || []).filter(e => usable(e) && e.type === 'protected_by'), 'from', true),
    ...connections('Links in', (inc.get(id) || []).filter(e => usable(e) && e.type !== 'protected_by'), 'from'),
  ].filter(Boolean));
}

/* ---------- selection ---------- */
function select(id) {
  const hash = '#node=' + encodeURIComponent(id);
  if (location.hash !== hash) location.hash = hash; // hashchange applies it
  else apply(id);
}

function apply(id) {
  state.selected = nodes.has(id) ? id : null;
  state.trace = null;
  state.impact = null;
  state.drawAnyway = null;
  for (const link of $('tree').querySelectorAll('.link')) link.classList.toggle('selected', link.dataset.id === state.selected);
  $('impact').disabled = !state.selected;
  $('trace').disabled = !state.selected || !TRACEABLE.includes(nodes.get(state.selected).type);
  $('trace').title = $('trace').disabled
    ? 'Select a page, button, route or controller action first, then Trace follows what it triggers.'
    : 'Follow what this triggers, step by step, down to the database: route, controller, form request, service, model, table.';
  showDetail(state.selected);
  renderSteps();
  renderGraph();
  if (state.wantImpact && state.wantImpact === state.selected) showImpact();
  state.wantImpact = null;
}

const fromHash = () => {
  try { return location.hash.startsWith('#node=') ? decodeURIComponent(location.hash.slice(6)) : null; } catch { return null; }
};
window.addEventListener('hashchange', route);
const refresh = () => { renderTree(); apply(state.selected); };

/* ---------- search ---------- */
function score(query, value) {
  const haystack = value.toLowerCase();
  const at = haystack.indexOf(query);
  if (at >= 0) return 1000 - at - haystack.length / 100;
  let position = -1, total = 0;
  for (const char of query) {
    const next = haystack.indexOf(char, position + 1);
    if (next < 0) return 0;
    // Reward runs and word starts, penalise gaps.
    total += next === position + 1 ? 8 : (/[^a-z0-9]/.test(haystack[next - 1] || ' ') ? 5 : 1);
    total -= Math.min(next - position - 1, 5) / 5;
    position = next;
  }
  return Math.max(total, 0.1);
}

let matches = [], active = 0;
function search() {
  const query = $('search').value.trim().toLowerCase().replace(/\s+/g, ' ');
  matches = !query ? [] : data.nodes.filter(n => shown(n.id)).map(n => {
    const fields = [n.label, n.meta.label_key, n.id.slice(n.type.length + 1), n.meta.uri, n.meta.name, n.meta.class, n.meta.table];
    return { n, rank: Math.max(...fields.map(f => typeof f === 'string' ? score(query, f) : 0)) };
  }).filter(m => m.rank > 0).sort((a, b) => b.rank - a.rank).slice(0, 30).map(m => m.n);
  active = 0;
  renderResults();
}
function renderResults() {
  $('results').hidden = !$('search').value.trim();
  $('results').replaceChildren(...(matches.length ? matches.map((n, i) => el('li', {
    class: dim(n.id), 'aria-selected': String(i === active), onmousedown: e => { e.preventDefault(); pick(n); },
  }, dot(n.type), label(n), el('span', { class: 'edge-type' }, n.type))) : [el('li', { class: 'muted' }, 'No matches')]));
  const current = $('results').children[active];
  if (current) current.scrollIntoView({ block: 'nearest' });
}
function pick(n) { $('results').hidden = true; select(n.id); }
$('search').addEventListener('input', search);
$('search').addEventListener('focus', search);
$('search').addEventListener('blur', () => { $('results').hidden = true; });
$('search').addEventListener('keydown', e => {
  if (e.key === 'Escape') { $('results').hidden = true; return; }
  if (!matches.length) return;
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault();
    active = (active + (e.key === 'ArrowDown' ? 1 : matches.length - 1)) % matches.length;
    renderResults();
  } else if (e.key === 'Enter') pick(matches[active]);
});

/* ---------- top bar ---------- */
const present = Object.keys(COLORS).filter(t => data.nodes.some(n => n.type === t));
$('filters').append(...present.map(type => el('button', {
  type: 'button', class: 'chip', 'aria-pressed': 'true',
  onclick: e => {
    const off = !state.hidden.delete(type);
    if (off) state.hidden.add(type);
    e.currentTarget.setAttribute('aria-pressed', String(!off));
    refresh();
  },
}, dot(type), `${type} ${data.nodes.filter(n => n.type === type).length}`)));

if (scriptButtons) {
  $('script-pick').hidden = false;
  $('script-count').textContent = `(${scriptButtons})`;
  // A browser may restore the box on reload.
  state.scripts = $('scripts').checked;
}
$('scripts').addEventListener('change', e => { state.scripts = e.target.checked; refresh(); });
$('certain').addEventListener('change', e => { state.certainOnly = e.target.checked; refresh(); });
$('depth').addEventListener('input', e => {
  state.depth = Number(e.target.value);
  $('depth-value').textContent = e.target.value;
  state.trace = null; state.impact = null; renderSteps(); renderGraph();
});
$('trace').addEventListener('click', () => { state.impact = null; state.trace = runTrace(state.selected); renderSteps(); renderGraph(); });
$('impact').addEventListener('click', showImpact);
$('layers').addEventListener('click', () => { state.layers = $('layers').getAttribute('aria-pressed') !== 'true'; renderGraph(); });

const roles = [...new Set([...data.nodes, ...data.edges].flatMap(item => rulesOf(item).filter(r => r.mode === 'role').flatMap(r => r.roles)))].sort();
if (roles.length) {
  $('role-pick').hidden = false;
  $('role').append(...[GUEST, ...roles.filter(r => r !== GUEST)].map(r => el('option', { value: r }, r)));
}
$('role').addEventListener('change', e => {
  state.role = e.target.value;
  $('role-note').hidden = !state.role;
  dimmed = dimmedFor(state.role);
  $('role-count').textContent = `${dimmed.size} of ${data.nodes.length} nodes dimmed for ${state.role}: this role cannot reach them, as far as middleware and role directives show. `;
  refresh();
});

const dark = matchMedia('(prefers-color-scheme: dark)');
function setTheme(theme) {
  document.documentElement.dataset.theme = theme;
  cy.style(graphStyle());
}
try { const saved = localStorage.getItem('mapit-theme'); if (saved) document.documentElement.dataset.theme = saved; } catch { /* storage may be blocked on file:// */ }
$('theme').addEventListener('click', () => {
  const next = (document.documentElement.dataset.theme || (dark.matches ? 'dark' : 'light')) === 'dark' ? 'light' : 'dark';
  setTheme(next);
  try { localStorage.setItem('mapit-theme', next); } catch { /* not persisted */ }
});
dark.addEventListener('change', () => cy.style(graphStyle()));

const meta = data.metadata;
$('app-name').textContent = meta.app_name || '';
document.title = 'Mapit · ' + (meta.app_name || '');
$('stats').textContent = `${data.nodes.length} nodes · ${data.edges.length} edges` + (meta.scan_mode ? ` · ${meta.scan_mode} routes` : '');
if (meta.fallback_reason) $('stats').title = meta.fallback_reason;
/* ---------- unresolved ---------- */
/* What follows "has no route with this name" when the app generates routes (ADR 0042), as mapit:doctor words it
   (GeneratedNames). It never says that the name exists or that a place makes it. */
function mayBeGenerated(target) {
  const info = data.metadata;
  if ((info.route_origins || {}).mode === 'cached') return ['Routes are cached (php artisan route:cache), so the cache may be older than the code.'];
  /* Read from the code only, Mapit cannot check; a booted router already holds the generated routes. */
  const booted = info.scan_mode !== 'static';
  const site = routeSites.get(lineKey(target.site)) || target.site;
  const classified = [...routeSites.values()].filter(s => s.kind);
  const others = Math.max(classified.length - 1, 0), places = others === 1 ? 'place' : 'places';
  const data_ = ['database', 'config', 'data_file'];
  if (!['array', 'files', 'package', 'macro', 'attributes', 'folio', ...data_].includes(site.kind)) {
    return ['Routes are generated at ', location_(site), others ? ` and at ${others} other ${places}` : '', booted ? '.' : ', which Mapit cannot check from the code.'];
  }
  const may = !booted ? 'the name may be one of them, and Mapit cannot check it from the code.'
    : site.kind === 'database' ? 'the name may come from a row that is missing in this environment.'
      : data_.includes(site.kind) ? 'the name may come from an entry that is missing in this environment.' : 'the name may be registered there.';
  const fed = booted && !data_.includes(site.kind) && classified.find(s => data_.includes(s.kind));
  return ['This app registers routes ', ...siteSource(site), ' (', location_(site), ')',
    others ? ` and has ${others} other ${places} that ${others === 1 ? 'generates' : 'generate'} routes` : '', '; ', may,
    ...(fed ? [' Some routes come from data (', location_(fed), '): check that it exists in this environment.'] : [])];
}

/* What follows it when the name shares a prefix with a route file the run did not register (ADR 0042), as
   mapit:doctor words it (UnregisteredNames). */
function groupNotRegistered(target) {
  const site = target.condition && target.site && target.site.file ? target.site : null;
  const when = one => site ? [': ', one ? 'it loads' : 'they load', ' only when ', target.condition, ' (', location_(site), ').'] : ['.'];
  return target.computed
    ? ['The name is built by app code, so it may point to a route in ', target.route_file, ', which is not registered here', ...when(true)]
    : ['The routes of ', target.route_file, ' are not registered here', ...when(false)];
}

/* One plain sentence for each thing Mapit found in the code and could not connect. `target` says what was looked for. */
function unresolvedText(u) {
  const t = u.target, code = value => el('code', {}, value);
  if (u.kind === 'query' && t) return [`A query here ${queryReason(t.value, 0)}; Mapit cannot tell which table it touches.`];
  if (u.kind === 'command' && t) return ['The name of the artisan command ', code(t.value), ' is not written out in the code, so what it does is not on the map.'];
  if (u.kind === 'dangling_edge') return ['A link to ', code(u.missing || u.id), ' was dropped: its target does not exist.'];
  if (!t) return [`${u.kind}: `, code(u.missing || u.id)];
  if (t.by === 'view') return ['View ', code(t.value), ' was not found.'];
  if (t.by === 'action') return ['No route uses ', code(t.value), '.'];
  if (t.by === 'uri') {
    const on = t.domain ? ' on ' + t.domain : '';
    const where = t.relative && t.reason === 'base-tag' ? ' (relative link on a page with <base href>, which Mapit does not follow)' + on
      : t.relative && t.base ? ` (relative to ${t.base}${on})` : t.several_bases ? ' (relative link; the links have several bases)' + on : on;
    return ['No route for ', code(`${t.method || 'GET'} ${t.path || t.value}`), where, '.'];
  }
  if (t.value === 'route') return ['A route name built at run time', t.method ? ` (${t.method})` : '', ' cannot be read from the code.'];
  if (t.value.includes('${')) return ['A route name built at run time (', code(t.value), ') cannot be read from the code.'];
  const generated = t.reason === 'may_be_generated' && t.site && t.site.file ? [' ', ...mayBeGenerated(t)] : [];
  /* With cached routes the cache is said once and nothing about a file. Else the file explains the name
     (`group_not_registered`), or is said after what else is known about it (`unregistered`). */
  const cached = (data.metadata.route_origins || {}).mode === 'cached';
  const file = t.reason === 'group_not_registered' ? t : t.unregistered;
  const unregistered = file && file.route_file && !cached ? [' ', ...groupNotRegistered(file)] : [];
  if (cached && t.reason === 'group_not_registered') generated.push(' Routes are cached (php artisan route:cache), so the cache may be older than the code.');
  return [code(`route('${t.value}')`), t.method ? ` (${t.method})` : '', ' has no route with this name.', ...generated, ...unregistered];
}

function unresolvedSites(u) {
  const sites = (u.evidence || []).map(site => { const cut = site.lastIndexOf(':'); return [site.slice(0, cut), Number(site.slice(cut + 1)) || 1]; });
  const shown = sites.slice(0, 3).map(([file, line]) => location_({ file, line }));
  const more = sites.length > 3 ? [` and ${sites.length - 3} more`] : [];
  return sites.length ? ['Used in ', ...shown.flatMap((a, i) => i ? [', ', a] : [a]), ...more] : [];
}

const unresolved = meta.unresolved || [];
if (unresolved.length) {
  $('unresolved').hidden = false;
  $('unresolved').querySelector('summary').textContent = `${unresolved.length} unresolved`;
  $('unresolved').querySelector('summary').title = 'References in your code that Mapit could not connect to anything';
  $('unresolved').querySelector('ul').append(...unresolved.map(u => el('li', {}, ...unresolvedText(u), ' ', ...unresolvedSites(u))));
}

/* ---------- problems (mapit:doctor, ADR 0032) ---------- */
const problems = Array.isArray(meta.problems) ? meta.problems : null;
const SEVERITIES = ['high', 'medium', 'low'];
const problemFilter = { severities: new Set(SEVERITIES), query: '' };

function problemItems() {
  const list = problems.filter(p => problemFilter.severities.has(p.severity)
    && (!problemFilter.query || `${p.code} ${p.message} ${p.file || ''}`.toLowerCase().includes(problemFilter.query)));
  if (!problems.length) return [el('p', {}, 'No problems found.')];
  if (!list.length) return [el('p', { class: 'muted' }, 'No problems match.')];
  return [el('ol', {}, list.map(p => el('li', {},
    el('div', { class: 'problem-head' }, el('span', { class: 'sev sev-' + p.severity }, p.severity), ' ', el('span', { class: 'edge-type' }, p.code), ' ', p.file ? location_(p) : null),
    el('p', {}, p.message),
    el('p', { class: 'fix' }, 'Fix: ', p.fix),
    p.node && nodes.has(p.node) ? el('p', {}, el('button', { type: 'button', onclick: () => select(p.node) }, 'Show on map')) : null)))];
}

/* Built once; filtering only redraws the list, so the filter box keeps its focus and caret. */
function renderProblems() {
  const box = $('problems');
  if (box.childElementCount) return;
  const items = el('div');
  const redraw = () => items.replaceChildren(...problemItems());
  const counts = Object.fromEntries(SEVERITIES.map(s => [s, problems.filter(p => p.severity === s).length]));
  const toggle = severity => el('button', {
    type: 'button', class: 'chip', 'aria-pressed': 'true',
    onclick: e => {
      const off = problemFilter.severities.delete(severity);
      if (!off) problemFilter.severities.add(severity);
      e.currentTarget.setAttribute('aria-pressed', String(!off));
      redraw();
    },
  }, el('span', { class: 'sev sev-' + severity }, severity), ` ${counts[severity]}`);
  box.append(
    el('div', { class: 'bar' }, ...SEVERITIES.map(toggle),
      el('input', { type: 'search', placeholder: 'Filter problems…', 'aria-label': 'Filter problems', oninput: e => { problemFilter.query = e.target.value.trim().toLowerCase(); redraw(); } })),
    el('p', { class: 'muted' }, 'Found by reading the code, not by running it: check each one before acting. php artisan mapit:doctor lists the same problems and fails on high ones.'),
    items);
  redraw();
}

function showTab(tab) {
  const onProblems = tab === 'problems' && !!problems;
  $('center').classList.toggle('problems-mode', onProblems);
  $('problems').hidden = !onProblems;
  $('tab-map').setAttribute('aria-selected', String(!onProblems));
  $('tab-problems').setAttribute('aria-selected', String(onProblems));
  if (onProblems) renderProblems();
}

function route() {
  if (location.hash === '#problems') { showTab('problems'); return; }
  showTab('map');
  apply(fromHash());
}

if (problems) {
  const high = problems.filter(p => p.severity === 'high').length;
  $('tab-problems').hidden = false;
  $('tab-problems').append(el('span', { class: 'count' }, `${problems.length}${high ? ` (${high} high)` : ''}`));
  $('tab-problems').addEventListener('click', () => { location.hash = 'problems'; });
}
$('tab-map').addEventListener('click', () => {
  if (location.hash !== '#problems') return;
  location.hash = state.selected ? 'node=' + encodeURIComponent(state.selected) : ''; // hashchange shows the map
});

renderTree();
route();
})();
