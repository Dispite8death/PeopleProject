import test from 'node:test';
import assert from 'node:assert/strict';
import { isTeacherOnly, mayCreateRequest } from '../public/assets/js/application/policy.js';

test('institutional request creation is shown only to administrators', () => {
  const config = { portal: { mode: 'sdo' } };
  assert.equal(mayCreateRequest(config, { roles: ['admin'] }), true);
  assert.equal(mayCreateRequest(config, { roles: ['teacher', 'admin'] }), true);
  for (const roles of [['teacher'], ['teacher', 'curator'], ['curator'], ['student'], ['leader', 'student']]) {
    assert.equal(mayCreateRequest(config, { roles }), false);
  }
  assert.equal(mayCreateRequest({}, { roles: ['teacher'] }), true);
});

test('teacher-only authors do not receive web-access prompts while mixed web roles retain them', () => {
  assert.equal(isTeacherOnly({ roles: ['teacher'] }), true);
  for (const roles of [[], ['student'], ['admin'], ['teacher', 'admin'], ['teacher', 'curator']]) {
    assert.equal(isTeacherOnly({ roles }), false);
  }
  assert.equal(isTeacherOnly(null), false);
});
