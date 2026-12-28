import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.window = globalThis;
globalThis.document = { hidden: false, querySelector: () => null, addEventListener() {}, createElement: () => ({}) };
globalThis.addEventListener = () => {};
globalThis.history = { state: null };
globalThis.localStorage = { getItem: () => null };
globalThis.MutationObserver = class {};
globalThis.Element = class {};
const Alpine = (await import('alpinejs')).default;
const made = {};
Alpine.data = (name, make) => (made[name] = make);
await import('../../resources/js/requests.js');

test('Requests has an Auto validated chip after Used, and the Home keeps it in its select only', () => {
    const list = made.reqs();
    assert.deepEqual(list.chips.map((c) => c[1]), ['All', 'To verify', 'Logistics', 'Returned', 'Ready', 'Used', 'Auto validated']);
    assert.deepEqual(list.chips.at(-1), ['auto', 'Auto validated', 'auto']); // the filter and the count the server knows

    list.home = true;
    assert.ok(!list.tabs.some((c) => c[0] === 'auto'));
    assert.ok(list.options.some((o) => o[0] === 'auto'));
});
