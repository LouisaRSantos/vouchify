import { prepare, rendererOn, shardsOf } from './shell3d.js';

/*
 * The login egg: a shell of shards (shell3d.js) around a voucher. Ported from docs/design/prototype.html (eggScene).
 *
 * This file is a lazy chunk. It uses the THREE global from the self-hosted
 * public/vendor/three-r128/three.min.js, which app.js loads at low priority once the page script runs.
 * Never import it statically: see "Heavy visuals" in docs/design.md.
 */
export async function startLoginEgg(cv, host, stub, still, shape) {
    const T = window.THREE;
    const ren = rendererOn(T, cv);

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

    const shards = shardsOf(T, shape, body);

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

    await prepare(ren, sc, cam, [body, ...tk.children, shd]);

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
        // phone: the band between the Vouchify title and the card's top edge (the card no longer sits on the bottom)
        const say = host.querySelector('.say');
        const top = nar && say ? say.offsetTop + say.offsetHeight * 0.6 : 0;
        const band = Math.max(Hh * 0.12, stub.offsetTop - top);
        const fy = nar ? (top + band / 2 + 6) / Hh : 0.42;
        root.position.set((fx - 0.5) * vw, (0.5 - fy) * vh, 0);
        unit = nar ? Math.min(vw / 3.9, (vh * (band / Hh)) / 4.6) : Math.min((vw * 0.5) / 3.3, vh / 4.5);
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
            ren.dispose();
            ren.forceContextLoss(); // gives the graphics memory back at once
        },
    };
}
