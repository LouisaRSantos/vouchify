import assert from 'node:assert/strict';
import { test } from 'node:test';
import { eggshell } from '../../resources/js/eggshell.js';

// the numbers of the egg the user approved: a change here changes how the egg looks and breaks
test('the egg is the same 22 shards every time, whole and egg-shaped', () => {
    const shape = eggshell();
    assert.equal(shape.length, 22);
    assert.equal(shape.reduce((n, s) => n + s.pos.length, 0) / 3, 218478);
    const min = [9, 9, 9];
    const max = [-9, -9, -9];
    for (const s of shape) {
        assert.ok(s.nor.length === s.pos.length && s.col.length === s.pos.length);
        s.pos.forEach((x, k) => {
            const v = x + s.c[k % 3];
            assert.ok(Number.isFinite(v));
            min[k % 3] = Math.min(min[k % 3], v);
            max[k % 3] = Math.max(max[k % 3], v);
        });
    }
    assert.deepEqual([...min, ...max].map((v) => v.toFixed(2)), ['-1.01', '-1.32', '-1.01', '1.01', '1.32', '1.01']);
    assert.deepEqual(eggshell(), shape);
});
