import { test } from 'node:test';
import assert from 'node:assert/strict';
import { place, STEPS, TEXT, UI } from '../../resources/js/guide-steps.js';

test('every step has its words in both languages', () => {
    assert.deepEqual(Object.keys(TEXT), Object.keys(STEPS));
    for (const [id, t] of Object.entries(TEXT)) {
        assert.equal(t.tl.length, t.en.length, id);
        for (const line of [...t.en, ...t.tl]) assert.ok(line.trim(), id);
    }
    assert.deepEqual(Object.keys(UI.tl), Object.keys(UI.en));
});

test('the card never covers what is highlighted, and stays on screen', () => {
    for (const view of [{ width: 390, height: 844 }, { width: 360, height: 640 }, { width: 1366, height: 768 }, { width: 900, height: 600 }]) {
        const card = { width: Math.min(368, view.width - 24), height: 220 };
        for (const width of [40, 200, view.width - 20]) {
            for (const height of [30, 120, 400, view.height]) {
                for (let left = 0; left + width <= view.width; left += 97) {
                    for (let top = 0; top + Math.min(height, view.height) <= view.height; top += 53) {
                        const { card: c, hole } = place({ left, top, width, height }, card, view);
                        const where = JSON.stringify({ view, left, top, width, height, c, hole });
                        const apart = !hole.height || c.left >= hole.left + hole.width || c.left + card.width <= hole.left || c.top >= hole.top + hole.height || c.top + card.height <= hole.top;
                        assert.ok(apart, where);
                        assert.ok(c.left >= 0 && c.top >= 0 && c.left + card.width <= view.width && c.top + card.height <= view.height, where);
                    }
                }
            }
        }
    }
});

test('with nothing to point at, the card sits in the middle', () => {
    const p = place(null, { width: 300, height: 200 }, { width: 1000, height: 800 });
    assert.deepEqual(p, { card: { left: 350, top: 300 }, hole: null });
});
