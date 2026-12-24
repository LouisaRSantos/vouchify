// The in-place navigation's page memory (resources/js/pages.js). Run: node --test "tests/js/*.test.mjs"
import assert from 'node:assert/strict';
import test from 'node:test';
import { inApp, page, shellKey } from '../../resources/js/pages.js';

test('every screen is swapped in place, sign-in, the API and the privacy page are not', () => {
    for (const p of ['/home', '/requests/12', '/my-orders', '/api-logs', '/logs']) assert.equal(inApp(p), true, p);
    for (const p of ['/login', '/logout', '/auth/google', '/api/photos/3', '/privacy']) assert.equal(inApp(p), false, p);
});

test('one shell serves every request, and only the id is left out', () => {
    assert.equal(shellKey('/requests/12'), shellKey('/requests/7'));
    assert.equal(shellKey('/requests/12/fix'), shellKey('/requests/7/fix'));
    assert.notEqual(shellKey('/requests/12'), shellKey('/requests/12/fix'));
    assert.notEqual(shellKey('/requests/12'), shellKey('/my-requests/12'));
});

test('a page is asked for once, a failed one again, an old one again', async (t) => {
    t.mock.timers.enable({ apis: ['Date'] });
    let asked = 0;
    const get = async () => ++asked;
    const url = new URL('http://x/customers?a=1');
    assert.deepEqual(await Promise.all([page(url, get), page(url, get)]), [1, 1]);
    t.mock.timers.tick(11 * 60 * 1000);
    assert.equal(await page(url, get), 2);

    const bad = new URL('http://x/items');
    await assert.rejects(page(bad, async () => { throw new Error('offline'); }));
    assert.equal(await page(bad, get), 3);
});
