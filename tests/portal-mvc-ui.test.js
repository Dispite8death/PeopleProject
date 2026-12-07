import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {mount, unmount} from '../public/assets/js/portal-events/index.js';
import {localURL} from '../public/assets/js/portal-events/navigation.js';

/** Минимальный DOM-контейнер стенда: события соседних разделов и innerHTML запрещены. */
class Root {
  constructor() {
    this.dataset = {basePath: '/module/events'};
    this.listeners = new Set();
    this.status = {textContent: '', hidden: true, setAttribute() {}};
    this.ownerDocument = {baseURI: 'https://host.example.test/account/profile', defaultView: {location: {assign() {}}}};
  }
  matches(selector) { return selector === '[data-events-module]'; }
  contains(form) { return form.owner === this; }
  querySelector(selector) { return selector === '[data-events-status]' ? this.status : null; }
  addEventListener(name, handler, {signal}) {
    assert.equal(name, 'submit');
    this.listeners.add(handler);
    signal.addEventListener('abort', () => this.listeners.delete(handler), {once: true});
  }
  submit(form, submitter) {
    const event = {target: form, submitter, prevented: false, preventDefault() { this.prevented = true; }};
    for (const handler of this.listeners) handler(event);
    return event;
  }
}

/** Создаёт собственную форму с двумя независимыми действиями, без HTML-движка/сети. */
function form(root, {source = false} = {}) {
  const input = (name, value, type = 'text', extra = {}) => ({name, value, type, disabled: false, ...extra});
  const action = input('action', 'accept', 'submit');
  action.getAttribute = () => null;
  const values = [
    input('_csrf', 'test-csrf', 'hidden'),
    input('operationKey', 'test-operation', 'hidden'),
    action,
  ];
  if (source) values.push(
    input('port', '3306', 'number'),
    input('password', 'synthetic-typed-secret', 'password'),
    input('enabled', '1', 'checkbox', {checked: false}),
    input('tls', '1', 'checkbox', {checked: true}),
    input('clearPassword', '1', 'checkbox', {checked: false}),
  );
  const result = {
    owner: root, method: 'post', elements: values,
    closest(selector) { return selector === 'form[data-events-form]' ? this : null; },
    getAttribute(name) { return name === 'action' ? '/module/events/invitations/one/respond' : null; },
  };
  return {element: result, action};
}

const tick = () => new Promise(resolve => setImmediate(resolve));
const success = redirect => ({ok: true, json: async () => ({ok: true, redirect})});

test('module navigation remains same-origin and under its configured path', () => {
  const root = new Root();
  assert.equal(localURL(root, '/module/events/requests/one'), '/module/events/requests/one');
  for (const value of [undefined, '', 'javascript:alert(1)', '//outside.example.test/module/events',
    '/account/logout', '/module/events-other', '/module/events/../private',
    '/module/events/%2e%2e%2fprivate', '/module/events/%5cprivate']) {
    assert.equal(localURL(root, value), null, String(value));
  }
});

test('repeated mount and repeated submit produce one scoped request with stable command data', async () => {
  const root = new Root();
  const own = form(root);
  const calls = [];
  const navigations = [];
  let finish;
  const fetch = (...args) => { calls.push(args); return new Promise(resolve => { finish = resolve; }); };
  const release = mount(root, {fetch, navigate: value => navigations.push(value)});
  assert.equal(mount(root), release);
  assert.equal(root.listeners.size, 1);
  root.submit(own.element, own.action);
  root.submit(own.element, own.action);
  assert.equal(calls.length, 1);
  assert.equal(own.action.disabled, true);
  const [url, request] = calls[0];
  assert.equal(url, '/module/events/invitations/one/respond');
  assert.equal(request.credentials, 'same-origin');
  assert.equal(request.headers['X-CSRF-Token'], 'test-csrf');
  assert.equal(request.headers['Idempotency-Key'], 'test-operation');
  assert.equal(JSON.parse(request.body).action, 'accept');
  finish(success('/module/events/requests/one'));
  await tick();
  assert.deepEqual(navigations, ['/module/events/requests/one']);
  assert.equal(own.action.disabled, false);
  release();
});

test('forms belonging to another section are neither intercepted nor read', () => {
  const root = new Root();
  const foreign = form(new Root());
  mount(root, {fetch: () => { throw new Error('Forbidden cross-module request'); }});
  assert.equal(root.submit(foreign.element, foreign.action).prevented, false);
  unmount(root);
});

test('native POST remains available when the host provides no fetch transport', () => {
  const root = new Root();
  const own = form(root);
  mount(root, {fetch: null});
  assert.equal(root.submit(own.element, own.action).prevented, false);
  assert.equal(own.action.disabled, false);
  unmount(root);
});

test('source check uses the clicked test endpoint, booleans and current candidate without navigation', async () => {
  const root = new Root();
  const own = form(root, {source: true});
  const testButton = {type: 'submit', disabled: false, getAttribute: () => '/module/events/admin/source/test'};
  own.element.elements.push(testButton);
  const calls = [];
  const navigations = [];
  mount(root, {
    fetch: async (...args) => { calls.push(args); return {ok: true, json: async () => ({ok: true, message: 'Проверено без сохранения'})}; },
    navigate: url => navigations.push(url),
  });
  root.submit(own.element, testButton);
  await tick();
  assert.equal(calls[0][0], '/module/events/admin/source/test');
  const candidate = JSON.parse(calls[0][1].body);
  assert.equal(candidate.port, 3306);
  assert.equal(candidate.enabled, false);
  assert.equal(candidate.tls, true);
  assert.equal(candidate.clearPassword, false);
  assert.equal(candidate.password, 'synthetic-typed-secret');
  assert.deepEqual(navigations, []);
  assert.equal(root.status.textContent, 'Проверено без сохранения');
  assert.equal(own.element.elements.find(x => x.name === 'password').value, 'synthetic-typed-secret');
  unmount(root);
});

test('validation error is literal text and keeps the form available', async () => {
  const root = new Root();
  const own = form(root);
  mount(root, {fetch: async () => ({ok: false, json: async () => ({ok: false, error: {message: '<img src=x onerror=bad()>', fields: {action: 'Ответ уже изменён'}}})})});
  root.submit(own.element, own.action);
  await tick();
  assert.equal(root.status.textContent, '<img src=x onerror=bad()> Ответ уже изменён');
  assert.equal(own.action.disabled, false);
  unmount(root);
});

test('foreign action and foreign response redirect cannot send secrets or leave the module', async () => {
  const root = new Root();
  const own = form(root);
  let calls = 0;
  let moves = 0;
  mount(root, {fetch: async () => { calls++; return success('https://outside.example.test/'); }, navigate: () => { moves++; }});
  const externalButton = {getAttribute: () => 'https://outside.example.test/collect'};
  root.submit(own.element, externalButton);
  assert.equal(calls, 0);
  root.submit(own.element, own.action);
  await tick();
  assert.equal(calls, 1);
  assert.equal(moves, 0);
  unmount(root);
});

test('unmount aborts requests and removes handlers; late responses do not navigate', async () => {
  const root = new Root();
  const own = form(root);
  let finish;
  let signal;
  let moves = 0;
  mount(root, {
    fetch: (_url, options) => { signal = options.signal; return new Promise(resolve => { finish = resolve; }); },
    navigate: () => { moves++; },
  });
  root.submit(own.element, own.action);
  assert.equal(unmount(root), true);
  assert.equal(unmount(root), false);
  assert.equal(signal.aborted, true);
  assert.equal(root.listeners.size, 0);
  assert.equal(own.action.disabled, false);
  finish(success('/module/events/requests/one'));
  await tick();
  assert.equal(moves, 0);
  const release = mount(root, {fetch: null});
  assert.equal(root.listeners.size, 1);
  release();
});

test('source files have no global event registration, DOM identifiers or unscoped CSS selectors', async () => {
  const code = await readFile('public/assets/js/portal-events/index.js', 'utf8');
  assert(!/document\.addEventListener|window\.addEventListener|localStorage|sessionStorage|innerHTML/.test(code));
  const css = await readFile('public/assets/css/portal-events.css', 'utf8');
  for (const rule of css.matchAll(/([^{}]+)\{/g)) {
    const selector = rule[1].replace(/\/\*[\s\S]*?\*\//g, '').trim();
    assert(selector.split(',').every(part => part.trim().startsWith('[data-events-module]')), selector);
  }
});

test('a stale release callback cannot unmount a newer instance on the same root', () => {
  const root = new Root();
  const releaseOld = mount(root, {fetch: null});
  releaseOld();
  const releaseNew = mount(root, {fetch: null});
  assert.equal(releaseOld(), false);
  assert.equal(root.listeners.size, 1);
  assert.equal(releaseNew(), true);
  assert.equal(root.listeners.size, 0);
});

test('completion from an unmounted request cannot unlock the next instance form', async () => {
  const root = new Root();
  const own = form(root);
  let finishOld;
  let finishNew;
  mount(root, {fetch: () => new Promise(resolve => { finishOld = resolve; })});
  root.submit(own.element, own.action);
  unmount(root);
  mount(root, {fetch: () => new Promise(resolve => { finishNew = resolve; }), navigate() {}});
  root.submit(own.element, own.action);
  finishOld(success('/module/events/requests/old'));
  await tick();
  assert.equal(own.action.disabled, true);
  finishNew(success('/module/events/requests/new'));
  await tick();
  assert.equal(own.action.disabled, false);
  unmount(root);
});
