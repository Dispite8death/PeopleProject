import test from 'node:test';
import assert from 'node:assert/strict';
import { emailQueueViewsMethods } from '../public/assets/js/email-queue/views.js';
import { scheduleViews } from '../public/assets/js/schedule/views.js';

for (const [name, views] of [['queue', emailQueueViewsMethods], ['schedule', scheduleViews]]) {
  test(`${name}: unlimited shows actual history without inventing a remaining budget`, () => {
    const html = views.renderQuota.call({ quota: {
      unlimited: true, limit: null, remaining: null, used: 605,
      pending: 8, deferred: 0, windowHours: 24, nextAvailableAt: null,
    } });
    assert.match(html, /[Бб]ез.*огранич/);
    assert(html.includes('605') && html.includes('8'));
    assert(!html.includes('null') && !html.includes('undefined'));
    assert(!html.includes('из 300') && !html.includes('Осталось отправок'));
    assert(!html.includes('Ближайшее освобождение лимита'));
  });
  test(`${name}: legacy finite DTO still explains waiting instead of claiming unlimited`, () => {
    const html = views.renderQuota.call({ quota: {
      limit: 300, remaining: 0, used: 300, pending: 8, deferred: 8,
      windowHours: 24, nextAvailableAt: '2026-12-10T03:00:00.000Z',
    } });
    assert(html.includes('300') && html.includes('8'));
    assert(html.includes('Ближайшее освобождение лимита'));
    assert(!html.includes('Без ограничения') && !html.includes('без суточного ограничения'));
  });
}
