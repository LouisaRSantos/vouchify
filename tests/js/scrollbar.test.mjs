import assert from 'node:assert/strict';
import { test } from 'node:test';
import { thumbBox } from '../../resources/js/scrollbar.js';

test('the floating thumb sizes and moves like a scrollbar thumb', () => {
    assert.equal(thumbBox(600, 600, 0), null); // nothing to scroll: no thumb
    assert.deepEqual(thumbBox(600, 1200, 0), { h: 300, top: 0 }); // half the page on screen: half the height, at the top
    assert.deepEqual(thumbBox(600, 1200, 600), { h: 300, top: 300 }); // at the bottom: it ends at the bottom
    assert.equal(thumbBox(600, 100000, 0).h, 40); // a very long page keeps the 2.5rem minimum
    assert.deepEqual(thumbBox(600, 1200, 9999), { h: 300, top: 300 }); // overscroll stays inside the track
});
