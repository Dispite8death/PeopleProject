/** Минимальный inert DOM для Markdown unit tests: никакого HTML parser, браузера, сети или clipboard. */
export class FakeNode {
  constructor(type, name = '', text = '') {
    this.nodeType = type; this.tagName = name.toUpperCase(); this.localName = name.toLowerCase();
    this.data = text; this.childNodes = []; this.parentNode = null; this.attributes = new Map();
    this.listeners = new Map(); this.style = {};
    this.dataset = new Proxy({}, {set: (target, key, value) => {
      target[key] = String(value); this.setAttribute(`data-${key}`, value); return true;
    }});
    this.classList = {add: (...names) => this.classes(names, true), remove: (...names) => this.classes(names, false),
      contains: name => this.className.split(/\s+/).includes(name),
      toggle: (name, value) => this.classes([name], value ?? !this.classList.contains(name))};
  }
  classes(names, add) {
    const values = new Set(this.className.split(/\s+/).filter(Boolean));
    for (const name of names) {
      if (/\s/.test(name)) throw new Error('DOMTokenList whitespace token');
      add ? values.add(name) : values.delete(name);
    }
    this.className = [...values].join(' '); return add;
  }
  append(...values) {
    for (const value of values) this.appendChild(typeof value === 'string' ? new FakeNode(3, '', value) : value);
  }
  appendChild(value) {
    if (!(value instanceof FakeNode)) throw new Error('Non-node append');
    if (value.nodeType === 11) {
      for (const child of [...value.childNodes]) this.appendChild(child);
      return value;
    }
    value.remove(); value.parentNode = this; this.childNodes.push(value); return value;
  }
  removeChild(value) {
    const index = this.childNodes.indexOf(value);
    if (index < 0) throw new Error('Node not a child');
    this.childNodes.splice(index, 1); value.parentNode = null; return value;
  }
  replaceChildren(...values) { for (const node of [...this.childNodes]) node.remove(); this.append(...values); }
  remove() { this.parentNode?.removeChild(this); }
  get firstChild() { return this.childNodes[0] ?? null; }
  get lastChild() { return this.childNodes.at(-1) ?? null; }
  get children() { return this.childNodes.filter(node => node.nodeType === 1); }
  get textContent() {
    const texts = [], stack = [this];
    while (stack.length) {
      const value = stack.pop();
      if (value.nodeType === 3) texts.push(value.data);
      else stack.push(...[...value.childNodes].reverse());
    }
    return texts.join('');
  }
  set textContent(value) {
    if (this.nodeType === 3) { this.data = String(value); return; }
    this.replaceChildren(); if (String(value)) this.append(String(value));
  }
  get nodeValue() { return this.nodeType === 3 ? this.data : null; }
  set nodeValue(value) { if (this.nodeType === 3) this.data = String(value); }
  set innerHTML(_value) { throw new Error('UNSAFE innerHTML assignment'); }
  get innerHTML() { throw new Error('HTML parser unavailable in safety harness'); }
  insertAdjacentHTML() { throw new Error('UNSAFE insertAdjacentHTML'); }
  setAttribute(name, value) { this.attributes.set(String(name).toLowerCase(), String(value)); }
  getAttribute(name) { return this.attributes.get(String(name).toLowerCase()) ?? null; }
  hasAttribute(name) { return this.attributes.has(String(name).toLowerCase()); }
  removeAttribute(name) { this.attributes.delete(String(name).toLowerCase()); }
  get className() { return this.getAttribute('class') ?? ''; }
  set className(value) { this.setAttribute('class', value); }
  get href() { return this.getAttribute('href') ?? ''; }
  set href(value) { this.setAttribute('href', value); }
  get rel() { return this.getAttribute('rel') ?? ''; }
  set rel(value) { this.setAttribute('rel', value); }
  get target() { return this.getAttribute('target') ?? ''; }
  set target(value) { this.setAttribute('target', value); }
  set type(value) { this.setAttribute('type', value); }
  set ariaLabel(value) { this.setAttribute('aria-label', value); }
  addEventListener(type, callback) {
    const listeners = this.listeners.get(type) ?? []; listeners.push(callback); this.listeners.set(type, listeners);
  }
  querySelectorAll(selector) { return walk(this).filter(node => selector.startsWith('.') ? node.classList.contains(selector.slice(1)) : node.localName === selector.toLowerCase()); }
  querySelector(selector) { return this.querySelectorAll(selector)[0] ?? null; }
}

export function walk(root) {
  const result = [], stack = [root];
  while (stack.length) { const node = stack.pop(); result.push(node); stack.push(...[...node.childNodes].reverse()); }
  return result;
}

export function documentFixture() {
  const document = {
    baseURI: 'https://preview.invalid/',
    createElement: name => new FakeNode(1, name),
    createTextNode: text => new FakeNode(3, '', String(text)),
    createDocumentFragment: () => new FakeNode(11),
    createElementNS: (_namespace, name) => new FakeNode(1, name),
    execCommand: () => false,
  };
  document.body = document.createElement('body');
  return document;
}
