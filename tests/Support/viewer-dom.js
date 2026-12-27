/* Just enough of a page to run the viewer in Node and read back what a panel says. Nothing is drawn. */
class FakeElement {
  constructor(tag) {
    Object.assign(this, { tag, childNodes: [], attributes: {}, dataset: {}, hidden: false, disabled: false, listeners: {} });
    this.classList = { toggle() {} };
  }
  get children() { return this.childNodes.filter(c => c instanceof FakeElement); }
  get childElementCount() { return this.children.length; }
  set textContent(value) { this.childNodes = [String(value)]; }
  get textContent() {
    const own = this.childNodes.map(c => c instanceof FakeElement ? c.textContent : c).join('');
    return ['div', 'li', 'h2', 'h3', 'summary', 'tr', 'p'].includes(this.tag) ? own + '\n' : own;
  }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  getAttribute(name) { return name in this.attributes ? this.attributes[name] : null; }
  addEventListener(type, listener) { this.listeners[type] = listener; }
  append(...items) { this.childNodes.push(...items.map(i => i instanceof FakeElement ? i : String(i))); }
  replaceChildren(...items) { this.childNodes = []; this.append(...items); }
  querySelector(tag) { this.found = this.found || {}; return this.found[tag] || (this.found[tag] = new FakeElement(tag)); }
  querySelectorAll() { return []; }
  scrollIntoView() {}
  /* Every element below this one, with the tags it may hold as text left as text. */
  tags() { return this.children.flatMap(c => [c.tag, ...c.tags()]); }
}

function viewerPage(graph, hash, impact = { follow: [], method_aware: [], shows: {} }) {
  const elements = new Map();
  const byId = id => { if (!elements.has(id)) elements.set(id, new FakeElement('div')); return elements.get(id); };
  byId('mapit-graph').textContent = JSON.stringify(graph);
  byId('mapit-context').textContent = JSON.stringify({ root: '/app', impact });
  globalThis.document = { getElementById: byId, createElement: tag => new FakeElement(tag), documentElement: new FakeElement('html') };
  globalThis.location = { hash: hash, search: '' };
  globalThis.window = { addEventListener() {} };
  globalThis.matchMedia = () => ({ matches: false, addEventListener() {} });
  globalThis.getComputedStyle = () => ({ getPropertyValue: () => '' });
  const collection = { remove() {} };
  // Many nodes, so that the force layout is asked for and nothing has to be measured.
  globalThis.cytoscape = () => ({ on() {}, elements: () => collection, add() {}, style() {}, resize() {}, layout: () => ({ run() {} }), zoom: () => 1, center() {}, nodes: () => ({ length: 100 }) });
  return byId;
}
