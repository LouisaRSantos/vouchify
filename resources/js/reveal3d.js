import { prepare, rendererOn, shardsOf } from './shell3d.js';

/*
 * The "crack the egg" reveal (slice 32c): shake three times, burst the top off, let the coupons rise out of the shell.
 * Ported from docs/design/prototype-v2.html (eggScene: the reveal(), fit() and snap() parts). The shell is the login egg's (shell3d.js).
 *
 * This file is a lazy chunk. It uses the THREE global from the self-hosted public/vendor/three-r128/three.min.js, which reveal.js
 * loads at low priority once the Home page has its data (and there is a voucher to crack). Never import it statically: see "Heavy visuals" in docs/design.md.
 * The scene lives only while the dialog is open: reveal.js makes it as the dialog opens and calls free() after it closes.
 */
export async function createEgg(cv, shape) {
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

    const shell = new T.Group();
    body.add(shell);
    const shards = shardsOf(T, shape, shell);

    // reveal parts: a glowing core seen through the cracks, a light inside the shell, a halo, and curled coupons
    const glowTex = (() => {
        const c = document.createElement('canvas');
        c.width = c.height = 256;
        const g = c.getContext('2d');
        const q = g.createRadialGradient(128, 128, 0, 128, 128, 128);
        q.addColorStop(0, '#ffcf7ad0');
        q.addColorStop(0.3, '#ff9a0070');
        q.addColorStop(1, '#ff7a0000');
        g.fillStyle = q;
        g.fillRect(0, 0, 256, 256);
        return new T.CanvasTexture(c);
    })();
    const halo = new T.Sprite(new T.SpriteMaterial({ map: glowTex, transparent: true, depthWrite: false, blending: T.AdditiveBlending }));
    const lamp = new T.PointLight(0xff9440, 0, 7);
    const core = new T.Mesh(new T.SphereGeometry(0.9, 32, 24), new T.MeshBasicMaterial({ color: new T.Color(0xffc25a).convertSRGBToLinear() }));
    const loot = new T.Group();
    core.scale.y = 1.32; // as tall as the egg (K in eggshell.js)
    halo.position.z = -1.6;
    lamp.position.set(0, 0.25, 0.2);
    root.add(halo, lamp, loot);
    body.add(core);
    halo.visible = core.visible = false;

    // a coral voucher, curled at the bottom, with the amount on it
    const coupon = (amt) => {
        const c = document.createElement('canvas');
        c.width = 512;
        c.height = 900;
        const g = c.getContext('2d');
        const t = new T.CanvasTexture(c);
        t.encoding = T.sRGBEncoding;
        t.anisotropy = 4;
        g.fillStyle = '#ff8391';
        g.beginPath();
        g.roundRect ? g.roundRect(0, 0, 512, 900, 34) : g.rect(0, 0, 512, 900);
        g.fill();
        g.fillStyle = '#ffc3c9';
        g.save();
        g.clip();
        g.fillRect(0, 0, 512, 210);
        g.restore();
        g.globalCompositeOperation = 'destination-out';
        for (const [x, y, q] of [[256, 0, 62], [0, 210, 30], [512, 210, 30]]) {
            g.beginPath();
            g.arc(x, y, q, 0, 7);
            g.fill();
        }
        g.globalCompositeOperation = 'source-over';
        g.strokeStyle = '#2b1a0d80';
        g.lineWidth = 6;
        g.setLineDash([4, 16]);
        g.lineCap = 'round';
        g.beginPath();
        g.moveTo(48, 210);
        g.lineTo(464, 210);
        g.stroke();
        g.fillStyle = '#2b1a0d';
        g.textAlign = 'center';
        g.font = '700 52px Plus Jakarta Sans,sans-serif';
        g.fillText('Voucher', 256, 148);
        const s = '₱' + Number(amt).toLocaleString('en-PH', { maximumFractionDigits: 2 });
        let z = 150;
        do g.font = `800 ${(z -= 6)}px Plus Jakarta Sans,sans-serif`;
        while (g.measureText(s).width > 430);
        g.fillText(s, 256, 390);
        const q = new T.PlaneGeometry(0.78, 1.37, 1, 20);
        const a = q.attributes.position;
        for (let i = 0; i < a.count; i++) {
            const y = a.getY(i) + 0.685;
            a.setZ(i, -0.13 * y * y);
        }
        q.translate(0, 0.685, 0);
        q.computeVertexNormals();
        return new T.Mesh(q, new T.MeshStandardMaterial({ map: t, alphaTest: 0.5, side: T.DoubleSide, roughness: 0.55 }));
    };

    let show = null; // { host, out, t, a, b } while the reveal runs
    let ph = 0;
    let px = 0;
    let py = 0;
    let rx = 0;
    let ry = 0;
    let raf = 0;
    let last = 0;
    let still = false;
    let watch = null;

    const ease = (x) => 1 - (1 - Math.min(1, Math.max(0, x))) ** 3;
    const spring = (x) => (x <= 0 ? 0 : 1 - Math.exp(-5 * x) * Math.cos(7.5 * x));
    const BOOM = 1.75;

    // where the egg starts (centre) and where it ends up (beside the codes on a desktop, above them on a phone)
    function fit() {
        const b = show.host;
        const Wd = b.clientWidth;
        const Hh = b.clientHeight;
        if (!Wd) return;
        ren.setSize(Wd, Hh, false);
        cam.aspect = Wd / Hh;
        cam.updateProjectionMatrix();
        const vh = 2 * 8 * Math.tan((16 * Math.PI) / 180);
        const vw = vh * cam.aspect;
        const nar = innerWidth <= 820;
        show.a = { x: 0, y: 0.1, u: Math.min(vw / 3, vh / 4.4) };
        show.b = nar
            ? { x: 0, y: vh * 0.235, u: (vh * 0.42) / 4.1 }
            : {
                  x: -Math.min(vw * 0.5, ((13 / Wd) * parseFloat(getComputedStyle(document.documentElement).fontSize)) * vw),
                  y: -0.45,
                  u: Math.min((vw * 0.55) / 3.1, vh / 4.7),
              };
        if (still) reveal(0);
    }

    function reveal(t) {
        const d = Math.min(0.05, (t - last) / 1e3 || 0);
        last = t;
        const v = show;
        // the stage has no size yet (the dialog opened as Home was starting, slice 35's #crack): fit() runs again once it has one
        if (!v.a) return void (still || (raf = requestAnimationFrame(reveal)));
        const st = still ? (v.t = 9) : (v.t += d);
        ph += d;
        rx += (py * 0.12 - rx) * 0.07;
        ry += (px * 0.25 - ry) * 0.07;
        let gap = 0;
        let shake = 0;
        for (const [i, h] of [[0, 0.7], [1, 1.05], [2, 1.4], [3, BOOM]]) {
            const q = st - h;
            // a sound on each crack and on the burst; one a tap skipped past stays quiet
            if (q > 0 && !v.heard?.[i]) {
                (v.heard ??= [])[i] = true;
                if (q < 0.1) v.sfx?.(i);
            }
            if (q > 0 && i < 3) {
                gap += 0.016 * ease(q * 9);
                shake += Math.sin(q * 46) * Math.exp(-9 * q) * (0.05 + i * 0.035);
            }
        }
        const b = st - BOOM;
        const go = ease((b - 0.3) / 0.8);
        const inn = spring(st * 1.5);
        if (b > 0) gap *= 1 - ease(b * 5);
        body.rotation.set(0.14 + rx, 0.5 + ry + ease(st / 1.7) * 0.5 + go * 1.15, shake);
        body.position.y = b > 0 ? -0.1 * Math.sin(Math.min(1, b * 4) * Math.PI) : 0;
        for (const s of shards) {
            const m = s.m;
            const top = s.c.y > 0.12;
            m.position.copy(s.c).multiplyScalar(1 + gap * (1 + s.far));
            m.quaternion.identity();
            if (top && b > 0) {
                const l = Math.hypot(s.c.x, s.c.z) || 1;
                const k = 2 + s.far * 2;
                m.position.x += (s.c.x / l) * k * b;
                m.position.z += (s.c.z / l) * k * 0.45 * b;
                m.position.y += (3.4 + s.far * 2.4 + s.c.y) * b - 5.2 * b * b;
                m.setRotationFromAxisAngle(s.ax, b * s.an * 5);
            }
            m.visible = !(top && b > 2);
        }
        core.visible = b < 0 && !still;
        const fl = b > 0 ? Math.exp(-3.2 * b) : 0;
        halo.visible = true;
        halo.material.opacity = b < 0 ? 0.25 + gap * 6 : 0.55 + fl * 0.45;
        halo.scale.setScalar(b < 0 ? 3.4 + gap * 14 : 4.8 + fl * 2.6);
        lamp.intensity = b < 0 ? 0 : 0.5 + fl * 0.45;
        const n = loot.children.length;
        loot.children.forEach((m, i) => {
            const k = i - (n - 1) / 2;
            const u = spring((b - 0.06 - i * 0.11) * 1.15);
            m.visible = b > 0;
            m.position.set(k * 0.4 * u, -1.05 + u * 1.16 - Math.abs(k) * 0.1 + Math.sin(ph * 1.5 + i) * 0.02, (n - i) * 0.07 - 0.2);
            m.rotation.set(-0.02, ry * 0.5 - k * 0.12, -k * 0.3 * u + Math.sin(ph * 1.1 + i * 2) * 0.018);
            m.scale.setScalar(0.6 + 0.4 * Math.min(1, u));
        });
        const A = v.a;
        const B = v.b;
        root.position.set(A.x + (B.x - A.x) * go, A.y + (B.y - A.y) * go, 0);
        root.scale.setScalar((A.u + (B.u - A.u) * go) * (0.5 + 0.5 * inn));
        ren.render(sc, cam);
        if (b > 0.6 && v.out) {
            v.out();
            v.out = null;
        }
        if (!still) raf = requestAnimationFrame(reveal);
    }

    // a tap on the egg skips ahead to the burst
    const tap = () => show && (show.t = Math.max(show.t, 1.7));
    const onMove = (ev) => {
        px = (ev.clientX / innerWidth) * 2 - 1;
        py = (ev.clientY / innerHeight) * 2 - 1;
    };

    // amts: the amounts to curl out of the egg (the newest three); out(): called once the codes may slide in; sfx(i): crack i (0-2), burst 3
    async function play(host, amts, out, reduce, sfx) {
        home();
        still = reduce;
        const mine = (show = { host, out, t: 0, sfx });
        amts.forEach((a) => loot.add(coupon(a)));
        await prepare(ren, sc, cam, [...loot.children]); // now, or they stop the page at the burst
        if (show !== mine) return; // closed meanwhile
        host.append(cv);
        rx = ry = 0;
        cv.addEventListener('pointerup', tap);
        document.addEventListener('pointermove', onMove);
        watch = new ResizeObserver(() => show && fit());
        watch.observe(host);
        fit();
        if (still) return out();
        last = performance.now();
        raf = requestAnimationFrame(reveal);
    }

    // the dialog closed: put the egg back together, empty the coupons, let go of the canvas
    function home() {
        if (!show) return;
        cancelAnimationFrame(raf);
        watch?.disconnect();
        cv.removeEventListener('pointerup', tap);
        document.removeEventListener('pointermove', onMove);
        show = null;
        [...loot.children].forEach((m) => {
            m.geometry.dispose();
            m.material.map.dispose();
            m.material.dispose();
            loot.remove(m);
        });
        halo.visible = core.visible = false;
        lamp.intensity = 0;
        body.position.y = 0;
        shards.forEach((s) => (s.m.visible = true));
        cv.remove();
    }

    // the scene is done with: give the memory and the graphics card back
    function free() {
        home();
        sc.traverse((o) => {
            o.geometry?.dispose();
            o.material?.map?.dispose();
            o.material?.dispose();
        });
        ren.dispose();
        ren.forceContextLoss();
    }

    // One still of the same egg: whole and cracked, whole, and empty. NOT used by the app: public/img/egg-cracked.webp, egg-whole.webp
    // and egg-empty.webp were drawn once from this (the prototype's snap(): 520 x 620, saved as WebP 0.92), so the Home page needs no 3D.
    // Call it again, from a console on a page that loaded this chunk, only if the egg itself changes.
    function stills() {
        const snap = (gap, empty) => {
            core.visible = !!gap;
            root.scale.setScalar(1.6);
            root.position.set(0, empty ? 0.08 : 0, 0);
            body.rotation.set(empty ? 0.42 : 0.1, empty ? 2.15 : 0.9, 0.1);
            lamp.intensity = empty ? 0.35 : 0;
            for (const s of shards) {
                s.m.position.copy(s.c).multiplyScalar(1 + gap * (s.c.y > -0.2 ? 1 : 0));
                s.m.quaternion.identity();
                s.m.visible = !(empty && s.c.y > 0.12);
            }
            ren.render(sc, cam);
            return cv.toDataURL('image/png');
        };
        ren.setPixelRatio(1);
        ren.setSize(520, 620, false);
        cam.aspect = 520 / 620;
        cam.updateProjectionMatrix();
        const out = { cracked: snap(0.012), whole: snap(0), empty: snap(0, 1) };
        shards.forEach((s) => (s.m.visible = true));
        core.visible = false;
        lamp.intensity = 0;
        ren.setPixelRatio(Math.min(devicePixelRatio, 2));
        return out;
    }

    await prepare(ren, sc, cam, [shell, core, halo]);
    return { play, free, stills };
}
