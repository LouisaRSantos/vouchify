/*
 * The login egg: a shell of shards around a voucher.
 * Ported from docs/design/prototype.html (eggScene). The customer "crack the egg" reveal parts
 * (core, halo, lamp, coupons) are left out until the customer screens are built.
 *
 * This file is a lazy chunk. It uses the THREE global from the self-hosted
 * public/vendor/three-r128/three.min.js, which app.js loads at low priority once the page script runs.
 * Never import it statically: see "Heavy visuals" in docs/design.md.
 */
export function startLoginEgg(cv, host, stub, still = false) {
    const T = window.THREE;
    const ren = new T.WebGLRenderer({ canvas: cv, alpha: true, antialias: true });
    ren.setPixelRatio(Math.min(devicePixelRatio, 2));
    ren.outputEncoding = T.sRGBEncoding;

    const sc = new T.Scene();
    const cam = new T.PerspectiveCamera(32, 1, 0.1, 50);
    cam.position.z = 8;
    sc.add(new T.HemisphereLight(0xfff6ea, 0xd9822b, 0.62));
    const sun = new T.DirectionalLight(0xfff3e2, 0.62);
    sun.position.set(-4, 5, 4.5);
    sc.add(sun);

    const root = new T.Group();
    const body = new T.Group();
    root.add(body);
    sc.add(root);

    // a fixed seed, so the egg breaks the same way every time
    let sd = 7;
    const rnd = () => (sd = (sd * 16807) % 2147483647) / 2147483647;

    const K = 1.32;
    const w = (y) => 1 - 0.17 * y;
    const P = (p, s) => [p.x * w(p.y) * s, p.y * K * s, p.z * w(p.y) * s];
    const N = (p) => {
        const y = p.y;
        const W = w(y);
        const g = 2 * W * -0.17 * (1 - y * y) - 2 * y * W * W;
        return new T.Vector3(2 * p.x * W, -g / K, 2 * p.z * W).normalize();
    };

    const n = 22;
    const seeds = Array.from({ length: n }, (_, i) => {
        const y = 1 - (2 * (i + 0.5)) / n;
        const a = i * 2.39996 + rnd() * 0.7;
        const r = Math.sqrt(1 - y * y);
        return new T.Vector3(Math.cos(a) * r, y, Math.sin(a) * r).normalize();
    });

    // cells are cut along wobbly lines through the triangles, so broken edges look like eggshell and not like pixels
    const wob = (v) => {
        const { x, y, z } = v;
        return new T.Vector3(
            x + 0.075 * Math.sin(5.3 * y + 2.1 * z) + 0.034 * Math.sin(13 * z + 4 * x) + 0.015 * Math.sin(31 * y + 17 * x),
            y + 0.075 * Math.sin(4.7 * z + 1.7) + 0.034 * Math.sin(12 * x + 3 * y) + 0.015 * Math.sin(29 * z + 11 * y),
            z + 0.075 * Math.sin(5.9 * x + 0.6) + 0.034 * Math.sin(14 * y + 5 * z) + 0.015 * Math.sin(27 * x + 19 * z),
        );
    };

    const geo = new T.IcosahedronGeometry(1, 36);
    const pa = geo.attributes.position;
    const vert = new Map();
    const at = (i) => {
        const v = new T.Vector3().fromBufferAttribute(pa, i).normalize();
        const k = `${Math.round(v.x * 1e4)},${Math.round(v.y * 1e4)},${Math.round(v.z * 1e4)}`;
        let o = vert.get(k);
        if (!o) {
            const q = wob(v);
            const g = seeds.map((s) => q.dot(s));
            let id = 0;
            g.forEach((d, j) => {
                if (d > g[id]) id = j;
            });
            o = { v, g, id, c: null };
            vert.set(k, o);
        }
        return o;
    };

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
                out.push({
                    v: a.v.clone().lerp(b.v, t).normalize(),
                    g: a.g.map((x, q) => x + (b.g[q] - x) * t),
                    cut: A >= 0 ? true : a.cut,
                });
            }
        });
        return out;
    };

    const bufs = seeds.map(() => ({ p: [], n: [], c: [] }));
    const A0 = new T.Color(0xfae6cc).convertSRGBToLinear();
    const A1 = new T.Color(0xc9925a).convertSRGBToLinear();
    const IN = new T.Color(0xffdcae).convertSRGBToLinear();
    const spots = Array.from({ length: 210 }, () => ({
        d: new T.Vector3(rnd() - 0.5, rnd() - 0.5, rnd() - 0.5).normalize(),
        r: 1 - Math.pow(rnd(), 4) * 0.0009 - 0.00012,
    }));
    const col = (v) => {
        let wt = 0;
        for (const s of spots) {
            const d = (s.d.dot(v) - s.r) / (1 - s.r);
            if (d > 0) wt = Math.max(wt, Math.min(1, d * 1.8));
        }
        return wt ? A0.clone().lerp(A1, wt) : A0;
    };
    const push = (b, p, nn, c) => {
        b.p.push(...p);
        b.n.push(nn.x, nn.y, nn.z);
        b.c.push(c.r, c.g, c.b);
    };

    for (let i = 0; i < pa.count; i += 3) {
        const t = [at(i), at(i + 1), at(i + 2)];
        for (const id of new Set(t.map((o) => o.id))) {
            let Q = t.map((o) => ({ v: o.v, g: o.g, o }));
            for (const j of new Set(t.map((o) => o.id))) if (j !== id) Q = clip(Q, id, j);
            if (Q.length < 3) continue;
            const b = bufs[id];
            const R = Q.map((q) => ({
                o: P(q.v, 1),
                i: P(q.v, 0.945),
                n: N(q.v),
                c: q.o ? q.o.c || (q.o.c = col(q.v)) : col(q.v),
            }));
            const M = R.map((q) => q.n.clone().negate());
            for (let k = 1; k < Q.length - 1; k++) {
                for (const m of [0, k, k + 1]) push(b, R[m].o, R[m].n, R[m].c);
                for (const m of [k + 1, k, 0]) push(b, R[m].i, M[m], IN);
            }
            Q.forEach((q, m) => {
                if (!q.cut) return;
                const u = (m + 1) % Q.length;
                const nn = q.v.clone().cross(Q[u].v).normalize().negate();
                for (const x of [R[m].o, R[m].i, R[u].o, R[u].o, R[m].i, R[u].i]) push(b, x, nn, IN);
            });
        }
    }

    const mat = new T.MeshStandardMaterial({ vertexColors: true, roughness: 0.5, side: T.DoubleSide });
    const shards = bufs.map((b, i) => {
        const g = new T.BufferGeometry();
        for (const [k, a] of [['position', b.p], ['normal', b.n], ['color', b.c]]) {
            g.setAttribute(k, new T.Float32BufferAttribute(a, 3));
        }
        const c = new T.Vector3(...P(seeds[i], 1));
        g.translate(-c.x, -c.y, -c.z);
        const m = new T.Mesh(g, mat);
        m.position.copy(c);
        body.add(m);
        return {
            m,
            c,
            far: 0.45 + rnd() * 0.5,
            ax: new T.Vector3(rnd() - 0.5, rnd() - 0.5, rnd() - 0.5).normalize(),
            an: 0.5 + rnd() * 1.3,
            ph: rnd() * 6,
        };
    });

    // the voucher inside the egg
    const tk = new T.Group();
    const W = 0.78;
    const H = 0.44;
    const c = 0.3;
    const r = 0.07;
    const sh = new T.Shape();
    sh.moveTo(-W, -H);
    sh.lineTo(c - r, -H);
    sh.absarc(c, -H, r, Math.PI, 0, true);
    sh.lineTo(W, -H);
    sh.lineTo(W, H);
    sh.lineTo(c + r, H);
    sh.absarc(c, H, r, 0, Math.PI, true);
    sh.lineTo(-W, H);
    sh.closePath();
    const eg = new T.ExtrudeGeometry(sh, { depth: 0.035, bevelEnabled: false });
    eg.translate(0, 0, -0.0175);
    tk.add(
        new T.Mesh(
            eg,
            new T.MeshStandardMaterial({
                color: new T.Color(0xff7083).convertSRGBToLinear(),
                roughness: 0.6,
                emissive: new T.Color(0xff5068).convertSRGBToLinear(),
                emissiveIntensity: 0.2,
            }),
        ),
    );

    const c2 = document.createElement('canvas');
    c2.width = 1024;
    c2.height = 578;
    const x = c2.getContext('2d');
    const tex = new T.CanvasTexture(c2);
    tex.anisotropy = 4;
    const draw = () => {
        x.fillStyle = '#000';
        x.fillRect(0, 0, 1024, 578);
        x.fillStyle = '#fff';
        x.font = '900 112px Anybody,Plus Jakarta Sans,sans-serif';
        x.fillText('Vouchify', 62, 190, 590);
        x.font = '700 46px Plus Jakarta Sans,sans-serif';
        x.fillText('Good for your', 64, 390);
        x.fillText('next egg order', 64, 450);
        for (let i = 0; i < 19; i++) x.fillRect(704, 46 + i * 27, 7, 13);
        for (let i = 0, y = 80; y < 490; i++) {
            const h = [8, 18, 6, 26, 12][(i * 7) % 5];
            x.fillRect(790, y, 160, h);
            y += h + [10, 16, 9][i % 3];
        }
        tex.needsUpdate = true;
    };
    draw();
    // the fonts are self-hosted and may not be ready yet: draw again when they are
    if (document.fonts) {
        Promise.all(['900 112px Anybody', '700 46px Plus Jakarta Sans'].map((q) => document.fonts.load(q))).then(draw, () => {});
    }
    const pm = new T.MeshBasicMaterial({
        color: new T.Color(0xfff8ee).convertSRGBToLinear(),
        alphaMap: tex,
        transparent: true,
    });
    const pg = new T.PlaneGeometry(W * 2, H * 2);
    for (const s of [1, -1]) {
        const m = new T.Mesh(pg, pm);
        m.position.z = s * 0.0195;
        if (s < 0) m.rotation.y = Math.PI;
        tk.add(m);
    }
    root.add(tk);

    // ground shadow
    const sc2 = document.createElement('canvas');
    sc2.width = sc2.height = 128;
    const g2 = sc2.getContext('2d');
    const gr = g2.createRadialGradient(64, 64, 0, 64, 64, 64);
    gr.addColorStop(0, '#2b1a0d88');
    gr.addColorStop(1, '#2b1a0d00');
    g2.fillStyle = gr;
    g2.fillRect(0, 0, 128, 128);
    const shd = new T.Mesh(
        new T.PlaneGeometry(3.2, 0.55),
        new T.MeshBasicMaterial({ map: new T.CanvasTexture(sc2), transparent: true, depthWrite: false }),
    );
    shd.position.set(0, -1.75, -0.6);
    root.add(shd);

    // still (reduced motion): drawn open, no loop; a tap redraws it whole or open
    let e = still ? 1 : 0;
    let want = still ? 1 : null;
    let goal = e;
    let vel = 0;
    let knock = 0;
    let burst = 0;
    let ph = 0;
    let cy = 0;
    let px = 0;
    let py = 0;
    let rx = 0;
    let ry = 0;
    let spin = 0;
    let drag = null;
    let raf = 0;
    let last = 0;
    let unit = 1;

    // The egg sits left of centre on a desktop, and above the sign-in sheet on a phone.
    function size() {
        const Wd = host.clientWidth;
        const Hh = host.clientHeight;
        if (!Wd) return;
        const nar = Wd <= 820;
        ren.setSize(Wd, Hh, false);
        cam.aspect = Wd / Hh;
        cam.updateProjectionMatrix();
        const vh = 2 * 8 * Math.tan((16 * Math.PI) / 180);
        const vw = vh * cam.aspect;
        const fx = nar ? 0.5 : 0.33;
        const fy = nar ? Math.max(0.14, (Hh - stub.offsetHeight + 30) / 2 / Hh) : 0.42;
        root.position.set((fx - 0.5) * vw, (0.5 - fy) * vh, 0);
        unit = nar
            ? Math.min(vw / 3.9, (vh * Math.max(0.12, (Hh - stub.offsetHeight) / Hh)) / 4.6)
            : Math.min((vw * 0.5) / 3.3, vh / 4.5);
        const flood = document.getElementById('flood');
        if (flood) {
            flood.style.setProperty('--x', fx * 100 + '%');
            flood.style.setProperty('--y', fy * 100 + '%');
        }
    }

    function frame(t) {
        const dtm = still ? 0 : Math.min(0.05, (t - last) / 1e3 || 0);
        last = t;
        ph += dtm;
        cy += dtm;
        // Whole, a small knock at 1 s, burst open at 1.8 s, then it stays open (the prototype looped every 9 s;
        // changed with the user's OK). A tap sets `want`: whole or open. Floating runs on its own clock (ph).
        goal = burst ? 3.4 : (want ?? (cy < 1 ? 0 : cy < 1.8 ? 0.03 : 1));
        if (still) e = goal;
        vel += ((goal - e) * (goal > e ? 26 : 11) - vel * (goal > e ? 6.5 : 6)) * dtm;
        e += vel * dtm;
        if (e < 0) {
            e = 0;
            vel = 0;
        }
        knock *= Math.exp(-6 * dtm);
        const o = e + knock * 0.09;
        if (!drag) spin += dtm * 0.35;
        rx += (py * 0.28 - rx) * 0.07;
        ry += (px * 0.5 - ry) * 0.07;
        body.rotation.set(rx, spin + ry, 0.12 + Math.sin(ph * 38) * knock * 0.06);
        for (const s of shards) {
            s.m.position.copy(s.c).multiplyScalar(1 + o * s.far);
            s.m.position.y += Math.sin(ph * 1.3 + s.ph) * 0.05 * Math.min(1, o);
            s.m.setRotationFromAxisAngle(s.ax, o * s.an * (1 + Math.sin(ph * 0.7 + s.ph) * 0.12));
        }
        tk.rotation.set(rx * 0.6 - 0.08, Math.sin(ph * 0.8) * 0.55 + ry, -0.1 + Math.sin(ph * 0.6) * 0.05);
        tk.position.z = Math.min(1, e) * 2.1;
        tk.scale.setScalar(0.82 + Math.min(1, e) * 0.42 + (burst ? Math.max(0, e - 1) * 0.9 : 0));
        root.scale.setScalar(unit);
        shd.scale.setScalar(1 + Math.min(1, e) * 0.35);
        ren.render(sc, cam);
        if (!still) raf = requestAnimationFrame(frame);
    }

    const onMove = (ev) => {
        px = (ev.clientX / innerWidth) * 2 - 1;
        py = (ev.clientY / innerHeight) * 2 - 1;
        if (drag) {
            const d = ev.clientX - drag.x;
            drag.m += Math.abs(d);
            spin += d * 0.01;
            drag.x = ev.clientX;
        }
    };
    cv.addEventListener('pointerdown', (ev) => {
        drag = { x: ev.clientX, m: 0 };
        cv.setPointerCapture(ev.pointerId);
    });
    document.addEventListener('pointermove', onMove);
    // a tap (not a drag) closes the open egg, or opens the whole one
    cv.addEventListener('pointerup', () => {
        if (drag && drag.m < 6) {
            want = goal >= 1 ? 0 : 1;
            if (want) vel += 2;
            if (still) frame(last);
        }
        drag = null;
    });
    cv.addEventListener('pointercancel', () => (drag = null));

    const resize = new ResizeObserver(() => {
        size();
        if (still) frame(last);
    });
    resize.observe(host);
    resize.observe(stub); // the card changes height when it slides to Forgot password or Set up your account
    size();
    last = performance.now();
    // the first frame is drawn before the caller fades the canvas in
    frame(last);

    return {
        knock: () => (knock = Math.min(1.6, knock + 0.8)),
        burst: () => (burst = 1),
        stop() {
            cancelAnimationFrame(raf);
            resize.disconnect();
            document.removeEventListener('pointermove', onMove);
        },
    };
}
