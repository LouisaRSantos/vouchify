import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.document = { hidden: false };
globalThis.addEventListener = () => {};
globalThis.requestAnimationFrame = (f) => setTimeout(f);
const { clock, day, dayName, inSteps, manila, peso, when, ymd } = await import('../../resources/js/rows.js');

// what each screen wrote for itself before
const before = (options) => new Intl.DateTimeFormat('en-PH', { ...options, timeZone: 'Asia/Manila' }).format(new Date(at));
const at = '2026-12-20T16:30:00Z'; // half past midnight on the 21st in Manila

test('dates are in Manila, whatever the browser says, and money keeps its two decimals', () => {
    assert.equal(ymd(at), '2026-12-21');
    assert.equal(day(at), before({ day: 'numeric', month: 'short', year: 'numeric' }));
    assert.equal(when(at), before({ day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }));
    assert.equal(clock(at), before({ hour: 'numeric', minute: '2-digit' }));
    assert.equal(manila({ day: 'numeric', month: 'short' })(at), before({ day: 'numeric', month: 'short' }));
    assert.match(day(at), /21/);
    assert.equal(dayName(new Date().toISOString()), 'Today');
    assert.equal(dayName(new Date(Date.now() - 864e5).toISOString()), 'Yesterday');
    assert.equal(dayName('2025-12-20T16:30:00Z'), day('2025-12-20T16:30:00Z'));
    assert.equal(peso('1234567.50'), '₱1,234,567.50');
});

test('a long list comes in steps, whole in the end; another list starts at the top again, a refreshed one does not', async () => {
    const list = { ...inSteps };
    const rows = Array.from({ length: 50 }, (_, i) => i);
    const all = list.draw(50);
    assert.equal(list.drawn(rows).length, 12);
    await all;
    assert.deepEqual(list.drawn(rows), rows);
    await list.draw(50);
    assert.equal(list.drawn(rows).length, 50, 'refreshed: nothing disappears');
    const old = list.draw(50, true);
    assert.equal(list.drawn(rows).length, 12, 'another list');
    const newer = list.draw(20, true); // typed on: the first one stops
    await Promise.all([old, newer]);
    assert.ok(list.upto >= 20 && list.upto < 50);
    assert.deepEqual(list.drawn(null), [], 'nothing loaded yet');
});
