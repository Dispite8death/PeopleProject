import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import {createRequire} from 'node:module';
import test from 'node:test';

const scope = {exports: {}, require: createRequire(import.meta.url)};
vm.runInNewContext(fs.readFileSync(new URL('../scripts/smtp/peopleproject.js', import.meta.url), 'utf8'), scope);
const plugin = scope.exports;
const valid = {username: 'fixture-app', password: 'fixture-password', fromAddress: 'notifications@peopleproject.test', allowedRecipients: ['fixture@peopleproject.test']};

test('SMTP policy validates types before any hooks can fail open', () => {
  assert.equal(plugin.validate_policy(valid), true);
  assert.equal(plugin.validate_policy({...valid, allowedRecipients: []}), true);
  for (const key of ['username', 'password', 'fromAddress']) {
    for (const value of [[], {}, 1, false, null, '']) {
      assert.equal(Boolean(plugin.validate_policy({...valid, [key]: value})), false);
    }
  }
  for (const value of [null, {}, ['fixture@peopleproject.test', {}], [false], ['no-mailbox'], ['x\n@y']]) {
    assert.equal(Boolean(plugin.validate_policy({...valid, allowedRecipients: value})), false);
  }
  const badPlugin = {...plugin, inherits() {}, config: {get: () => ({...valid, fromAddress: []})}, register_hook() {throw new Error('hook should not register');}};
  assert.throws(() => plugin.register.call(badPlugin), /LOCAL_SMTP_POLICY_INVALID/);
});
