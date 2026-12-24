/*
 * The shape of the 3D egg: a shell broken into 22 shards, the same on every run (a fixed seed). Used by the sign-in egg (egg3d.js) and
 * the crack-the-egg reveal (reveal3d.js), ported from docs/design/prototype.html (eggScene).
 * Plain numbers, no three.js and no page: it takes up to a second on a phone, so it runs in a worker (eggshell.worker.js, asked by shell3d.js).
 */
const CELLS = 22;
const DETAIL = 36; // each of the 20 faces of the ball is cut into 37 x 37 triangles
const K = 1.32; // how tall the egg is

const dot = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
const mix = (a, b, t) => [a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t, a[2] + (b[2] - a[2]) * t];
const unit = (a) => {
    const l = 1 / (Math.sqrt(dot(a, a)) || 1);
    return [a[0] * l, a[1] * l, a[2] * l];
};
// a hex colour in the linear light three.js works in
const linear = (hex) => [hex >> 16, (hex >> 8) & 255, hex & 255].map((c) => (c / 255 < 0.04045 ? (c / 255) * 0.0773993808 : Math.pow((c / 255) * 0.9478672986 + 0.0521327014, 2.4)));

// from the ball to the egg: a point on it (s = 1 outside, less inside), and which way the shell faces there
const wide = (y) => 1 - 0.17 * y;
const point = ([x, y, z], s) => [x * wide(y) * s, y * K * s, z * wide(y) * s];
const facing = ([x, y, z]) => {
    const w = wide(y);
    return unit([2 * x * w, -(2 * w * -0.17 * (1 - y * y) - 2 * y * w * w) / K, 2 * z * w]);
};

// cells are cut along wobbly lines through the triangles, so broken edges look like eggshell and not like pixels
const wobble = ([x, y, z]) => [
    x + 0.075 * Math.sin(5.3 * y + 2.1 * z) + 0.034 * Math.sin(13 * z + 4 * x) + 0.015 * Math.sin(31 * y + 17 * x),
    y + 0.075 * Math.sin(4.7 * z + 1.7) + 0.034 * Math.sin(12 * x + 3 * y) + 0.015 * Math.sin(29 * z + 11 * y),
    z + 0.075 * Math.sin(5.9 * x + 0.6) + 0.034 * Math.sin(14 * y + 5 * z) + 0.015 * Math.sin(27 * x + 19 * z),
];

/** The ball: the corners of its triangles, three by three (the points of three.js' IcosahedronGeometry(1, DETAIL)). */
function ball() {
    const t = (1 + Math.sqrt(5)) / 2;
    const V = [[-1, t, 0], [1, t, 0], [-1, -t, 0], [1, -t, 0], [0, -1, t], [0, 1, t], [0, -1, -t], [0, 1, -t], [t, 0, -1], [t, 0, 1], [-t, 0, -1], [-t, 0, 1]];
    const F = [
        [0, 11, 5], [0, 5, 1], [0, 1, 7], [0, 7, 10], [0, 10, 11], [1, 5, 9], [5, 11, 4], [11, 10, 2], [10, 7, 6], [7, 1, 8],
        [3, 9, 4], [3, 4, 2], [3, 2, 6], [3, 6, 8], [3, 8, 9], [4, 9, 5], [2, 4, 11], [6, 2, 10], [8, 6, 7], [9, 8, 1],
    ];
    const cols = DETAIL + 1;
    const out = [];
    for (const [a, b, c] of F) {
        const v = [];
        for (let i = 0; i <= cols; i++) {
            const A = mix(V[a], V[c], i / cols);
            const B = mix(V[b], V[c], i / cols);
            v.push(Array.from({ length: cols - i + 1 }, (_, j) => unit(i === cols ? A : mix(A, B, j / (cols - i)))));
        }
        for (let i = 0; i < cols; i++) {
            for (let k = 0; k < cols - i; k++) {
                out.push(v[i][k + 1], v[i + 1][k], v[i][k]);
                if (k < cols - i - 1) out.push(v[i][k + 1], v[i + 1][k + 1], v[i + 1][k]);
            }
        }
    }
    return out;
}

// keep the part of a polygon where cell i beats cell j; 'cut' marks edges that became a broken edge
const clip = (poly, i, j) => {
    const out = [];
    poly.forEach((a, m) => {
        const b = poly[(m + 1) % poly.length];
        const A = a.g[i] - a.g[j];
        const B = b.g[i] - b.g[j];
        if (A >= 0) out.push(a);
        if (A >= 0 !== B >= 0) {
            const t = A / (A - B);
            out.push({ v: unit(mix(a.v, b.v, t)), g: a.g.map((x, q) => x + (b.g[q] - x) * t), cut: A >= 0 ? true : a.cut });
        }
    });
    return out;
};

/**
 * The shards: { pos, nor, col } (Float32Array, three numbers a corner, around the shard's own middle), c (its middle), and how it flies:
 * far (how far out), ax and an (the axis and amount it turns), ph (its own beat).
 */
export function eggshell() {
    let sd = 7;
    const rnd = () => (sd = (sd * 16807) % 2147483647) / 2147483647;

    const seeds = Array.from({ length: CELLS }, (_, i) => {
        const y = 1 - (2 * (i + 0.5)) / CELLS;
        const a = i * 2.39996 + rnd() * 0.7;
        const r = Math.sqrt(1 - y * y);
        return unit([Math.cos(a) * r, y, Math.sin(a) * r]);
    });

    const SHELL = linear(0xfae6cc);
    const SPOT = linear(0xc9925a);
    const INSIDE = linear(0xffdcae);
    const spots = Array.from({ length: 210 }, () => ({ d: unit([rnd() - 0.5, rnd() - 0.5, rnd() - 0.5]), r: 1 - Math.pow(rnd(), 4) * 0.0009 - 0.00012 }));
    const colour = (v) => {
        let wt = 0;
        for (const s of spots) {
            const d = (dot(s.d, v) - s.r) / (1 - s.r);
            if (d > 0) wt = Math.max(wt, Math.min(1, d * 1.8));
        }
        return wt ? mix(SHELL, SPOT, wt) : SHELL;
    };

    // each corner once: which cell it is in (id), and how strongly it belongs to every cell (g)
    const seen = new Map();
    const corner = (v) => {
        const k = ((Math.round(v[0] * 1e4) + 1e4) * 20001 + Math.round(v[1] * 1e4) + 1e4) * 20001 + Math.round(v[2] * 1e4); // one number per place
        let o = seen.get(k);
        if (!o) {
            const q = wobble(v);
            const g = seeds.map((s) => dot(q, s));
            o = { v, g, id: g.indexOf(Math.max(...g)) };
            seen.set(k, o);
        }
        return o;
    };
    // what a corner adds to a shard; kept on the corner, most are shared by six triangles
    const draw = (q) => (q.o ??= { out: point(q.v, 1), in: point(q.v, 0.945), n: facing(q.v), col: colour(q.v) });

    const parts = seeds.map(() => ({ pos: [], nor: [], col: [] }));
    const push = (b, p, n, c) => {
        b.pos.push(p[0], p[1], p[2]);
        b.nor.push(n[0], n[1], n[2]);
        b.col.push(c[0], c[1], c[2]);
    };

    const all = ball();
    for (let i = 0; i < all.length; i += 3) {
        const t = [corner(all[i]), corner(all[i + 1]), corner(all[i + 2])];
        const ids = new Set(t.map((o) => o.id));
        for (const id of ids) {
            let Q = t;
            for (const j of ids) if (j !== id) Q = clip(Q, id, j);
            if (Q.length < 3) continue;
            const b = parts[id];
            const R = Q.map(draw);
            for (let k = 1; k < Q.length - 1; k++) {
                for (const m of [0, k, k + 1]) push(b, R[m].out, R[m].n, R[m].col);
                for (const m of [k + 1, k, 0]) push(b, R[m].in, R[m].n.map((x) => -x), INSIDE);
            }
            Q.forEach((q, m) => {
                if (!q.cut) return;
                const u = (m + 1) % Q.length;
                const [a, c] = [q.v, Q[u].v];
                const n = unit([a[2] * c[1] - a[1] * c[2], a[0] * c[2] - a[2] * c[0], a[1] * c[0] - a[0] * c[1]]);
                for (const x of [R[m].out, R[m].in, R[u].out, R[u].out, R[m].in, R[u].in]) push(b, x, n, INSIDE);
            });
        }
    }

    return parts.map((b, i) => {
        const c = point(seeds[i], 1);
        const pos = new Float32Array(b.pos);
        for (let k = 0; k < pos.length; k++) pos[k] -= c[k % 3];
        return {
            pos,
            nor: new Float32Array(b.nor),
            col: new Float32Array(b.col),
            c,
            far: 0.45 + rnd() * 0.5,
            ax: unit([rnd() - 0.5, rnd() - 0.5, rnd() - 0.5]),
            an: 0.5 + rnd() * 1.3,
            ph: rnd() * 6,
        };
    });
}
