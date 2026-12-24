import assert from 'node:assert/strict';
import { test } from 'node:test';

// the little of a browser that http.js needs
globalThis.document = { querySelector: () => ({ content: 't' }) };
globalThis.addEventListener = () => {};
globalThis.requestAnimationFrame = (f) => setTimeout(f);
let server = {}; // path -> the answer now
let onAsk = null; // runs while a request is on its way
globalThis.fetch = async (url, { method, signal }) => {
    const text = JSON.stringify(server[url]);
    await onAsk?.(method);
    if (signal?.aborted) throw new Error('aborted');
    return { ok: !!text, status: text ? 200 : 403, json: async () => JSON.parse(text ?? '{}') };
};
const { call, dropRequests, read } = await import('../../resources/js/http.js');
const all = async (url) => {
    const out = [];
    for await (const r of read(url)) out.push(r && [r.old ? 'old' : 'fresh', r.status, r.data.n]);
    return out;
};

test('a screen seen before shows its last answer first, then the fresh one only if it differs', async () => {
    server = { '/api/a': { n: 1 } };
    assert.deepEqual(await all('/api/a'), [['fresh', 200, 1]]);
    assert.deepEqual(await all('/api/a'), [['fresh', 200, 1]], 'already on screen: no old one again');
    dropRequests(); // another screen
    assert.deepEqual(await all('/api/a'), [['old', 200, 1]], 'nothing changed');
    dropRequests();
    server['/api/a'] = { n: 2 };
    assert.deepEqual(await all('/api/a'), [['old', 200, 1], ['fresh', 200, 2]]);
});

test('what a screen does to its rows never reaches the memory', async () => {
    server = { '/api/rows': { n: [1] } };
    dropRequests();
    for await (const r of read('/api/rows')) r.data.n.push(99);
    dropRequests();
    assert.deepEqual(await all('/api/rows'), [['old', 200, [1]]]);
});

test('after a change nothing old is shown, and an answer from before it is asked for again', async () => {
    server = { '/api/a': { n: 3 }, '/api/a/1': { n: 0 } };
    dropRequests();
    await call('PATCH', '/api/a/1', {});
    assert.deepEqual(await all('/api/a'), [['fresh', 200, 3]]);
    dropRequests();
    let saved = false;
    onAsk = async (method) => {
        if (method !== 'GET' || saved) return;
        saved = true;
        server['/api/a'] = { n: 4 };
        await call('PATCH', '/api/a/1', {});
    };
    assert.deepEqual(await all('/api/a'), [['old', 200, 3], ['fresh', 200, 4]]);
    onAsk = null;
    dropRequests();
    await call('POST', '/api/a/1', {}, { keep: true }); // a notice was read
    assert.deepEqual(await all('/api/a'), [['old', 200, 4]]);
});

test('a refused or cancelled read ends it, and a refused one is forgotten', async () => {
    server = {};
    dropRequests();
    assert.deepEqual(await all('/api/a'), [['old', 200, 4], ['fresh', 403, undefined]]);
    dropRequests();
    assert.deepEqual(await all('/api/a'), [['fresh', 403, undefined]]);
    server = { '/api/b': { n: 1 } };
    onAsk = () => dropRequests();
    assert.deepEqual(await all('/api/b'), [undefined]);
    onAsk = null;
    await all('/api/b');
    dropRequests();
    const left = all('/api/b');
    dropRequests(); // left before its old answer was drawn
    assert.deepEqual(await left, [undefined]);
});

test('a change still on its way: the answer from before it never reaches the screen', async () => {
    server = { '/api/s': { n: 'off' }, '/api/s/1': { n: 0 } };
    dropRequests();
    await all('/api/s');
    dropRequests();
    let change = null;
    onAsk = async (method) => {
        if (method === 'GET') return void (change ??= call('PATCH', '/api/s/1', {})); // tapped while the fresh list was coming
        await new Promise((r) => setTimeout(r, 30));
        server['/api/s'] = { n: 'on' };
    };
    assert.deepEqual(await all('/api/s'), [['old', 200, 'off'], ['fresh', 200, 'on']]);
    onAsk = null;
    await change;
});
