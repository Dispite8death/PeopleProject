import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { pathToFileURL } from 'node:url';
import path from 'node:path';

/** Импорт реального ESM-графа без сети и браузерных расширений. */
test('native ESM entry resolves its full graph and renders institutional login', async () => {
  const handlers = new Map();
  const root = { innerHTML: '' };
  const modal = { open: false, addEventListener() {} };
  const config = { mode: 'http', apiBase: '/api/v1', portal: { mode: 'sdo', institutionalLogin: true } };
  const previous = Object.fromEntries(['window', 'document', 'location', 'history', 'fetch'].map(key => [key, globalThis[key]]));
  let complete;
  const ready = new Promise(resolve => { complete = resolve; });
  let watchdog;
  try {
    globalThis.document = {
      addEventListener(name, listener) { handlers.set(name, listener); },
      querySelectorAll() { return []; },
      querySelector(selector) {
        if (selector === 'meta[name="app-config"]') return { content: JSON.stringify(config) };
        if (selector === '#app') return root;
        if (selector === '#modal') return modal;
        return null;
      },
    };
    globalThis.window = {
      addEventListener() {},
      dispatchEvent(event) { if (event.type === 'pokemon:ready') complete(); },
    };
    globalThis.location = { hash: '', pathname: '/', search: '' };
    globalThis.history = { replaceState() {} };
    globalThis.fetch = async () => ({ ok: false, status: 401, json: async () => ({ error: { code: 'UNAUTHORIZED', message: 'Войдите' } }) });
    const manifest = JSON.parse(await readFile('public/assets/js/build-manifest.json', 'utf8'));
    const entry = path.resolve('public', '.' + manifest.entry);
    watchdog = setTimeout(() => { throw new Error('ESM entry did not declare readiness'); }, 3000);
    await import(pathToFileURL(entry));
    await ready;
    assert.match(root.innerHTML, /Вход в платформу/);
    assert.match(root.innerHTML, /Преподаватели подают заявки через 1С/);
    assert.match(root.innerHTML, /href="\/api\/v1\/auth\/institutional\/start"/);
    assert(handlers.has('click') && handlers.has('submit') && handlers.has('change'));
    const context = await import(new URL('./application/context.js', pathToFileURL(entry)));
    const state = context.applicationState;
    const app = context.application;
    state.workspace = { viewer: { id: 'admin', name: 'Администратор', roles: ['admin'] }, users: [], groups: [], requests: [], approvals: [], invitations: [], notifications: [], max: {}, schedule: {} };
    state.page = 'requests'; app.paint();
    assert.match(root.innerHTML, /Создать заявку/);
    state.workspace.viewer.roles = ['teacher', 'curator'];
    app.paint();
    assert(!app.allowedNavigation().some(item => item[0] === 'requests'));
    assert.match(root.innerHTML, /Согласования групп/);
    state.workspace.viewer.roles = ['admin']; state.page = 'users';
    state.workspace.users = [{ id: 'external', name: 'Внешний преподаватель', email: 'external@example.test', roles: ['teacher'], active: false, directoryEnabled: false }];
    const directory = app.adminPage();
    assert.match(directory, /Отключён вузом/);
    assert.match(directory, /Заявки через 1С/);
    assert(!directory.includes('data-action="issue-access"'));
    state.config.portal.institutionalLogin = false;
    app.renderLogin();
    assert(!root.innerHTML.includes('/auth/institutional/start'));

  } finally {
    clearTimeout(watchdog);
    for (const [key, value] of Object.entries(previous)) {
      if (value === undefined) delete globalThis[key]; else globalThis[key] = value;
    }
  }
});
