import Alpine from 'alpinejs';
import { call } from './http.js';

/*
 * The crack-the-egg reveal (slice 32c), for the customer. The Blade dialog (partials/reveal.blade.php) carries no data.
 *
 * The Home hero shows plain pictures of the egg (public/img/egg-*.webp, drawn once from the 3D scene), so the page needs no 3D.
 * The 3D egg is for the reveal only, and follows "Heavy visuals" in docs/design.md:
 *  1. warm(): once the Home page has its data and there is a voucher to crack, load three.js (self-hosted, low priority), the egg
 *     (reveal3d.js) and its shape (built in a worker), so a tap finds them ready. Home itself never holds a 3D scene.
 *  2. open(): the dialog opens at once; the scene is made while the codes are asked for (GET /api/my/vouchers), and the egg shakes, bursts and lets the
 *     coupons rise. The codes slide in when the burst is done (or on a tap, or after 6 s). Without 3D (no WebGL, a failed load, or not
 *     ready in 4 s) the flat egg shows and the codes just slide in.
 *  3. Reduced motion: the egg is drawn once, already burst, and the codes are shown at once.
 */
const SLOW = 4000;

const loadScript = (src) =>
    new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = src;
        s.async = true;
        s.fetchPriority = 'low';
        s.onload = resolve;
        s.onerror = () => reject(new Error('Could not load ' + src));
        document.head.append(s);
    });

const hasWebGL = () => {
    try {
        const gl = document.createElement('canvas').getContext('webgl2') || document.createElement('canvas').getContext('webgl');
        gl?.getExtension('WEBGL_lose_context')?.loseContext();
        return !!gl;
    } catch {
        return false;
    }
};

const reduce = () => matchMedia('(prefers-reduced-motion: reduce)').matches;
const pesos = (v) => '₱' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

// The reveal's sounds, made in the browser like the bell's chime (no file), on the bell's AudioContext and its Sound On / Off.
// 'hover': a rocking tick-tock (G5 B5 G5 B5), again every 0.9 s while the pointer is on the Home egg (its hover wobble is 0.9 s). 'tap': a bright rising bling as it is tapped.
// 0-2: a light shell crack on each shake, each a little louder. 3: the burst, a two-part fanfare in C major (about 2.5 s) with a bass
// and a cascade of twinkles, through a compressor so the big chords do not clip.
const sfx = (i) => {
    const bell = Alpine.store('bell');
    if (!bell?.sound) return;
    try {
        const ctx = (bell.ctx ??= new AudioContext());
        const t = ctx.currentTime;
        if (ctx.state !== 'running') ctx.resume();
        let out = ctx.destination;
        // one note: f Hz (sliding to f2), starting d s from now, len s long
        const tone = (f, d, len, vol, type = 'sine', f2 = f) => {
            const o = ctx.createOscillator();
            const g = ctx.createGain();
            o.type = type;
            o.frequency.setValueAtTime(f, t + d);
            o.frequency.exponentialRampToValueAtTime(f2, t + d + Math.min(len, 0.12));
            g.gain.setValueAtTime(0, t + d);
            g.gain.linearRampToValueAtTime(vol, t + d + 0.012);
            g.gain.exponentialRampToValueAtTime(0.0001, t + d + len);
            o.connect(g).connect(out);
            o.start(t + d);
            o.stop(t + d + len + 0.02);
        };
        if (i === 'hover') {
            return [783.99, 987.77, 783.99, 987.77].forEach((f, k) => tone(f, k * 0.13, 0.12, 0.07));
        }
        if (i === 'tap') {
            tone(880, 0, 0.18, 0.22, 'sine', 1760);
            return tone(1318.5, 0.07, 0.3, 0.16, 'sine', 2637);
        }
        if (i < 3) {
            const buf = ctx.createBuffer(1, Math.ceil(ctx.sampleRate * 0.05), ctx.sampleRate);
            const d = buf.getChannelData(0);
            for (let k = 0; k < d.length; k++) d[k] = (Math.random() * 2 - 1) * (1 - k / d.length) ** 6;
            const src = ctx.createBufferSource();
            const f = ctx.createBiquadFilter();
            const g = ctx.createGain();
            src.buffer = buf;
            f.type = 'highpass';
            f.frequency.value = 3000;
            g.gain.value = 0.9 + i * 0.3;
            src.connect(f).connect(g).connect(ctx.destination);
            return src.start(t);
        }
        out = ctx.createDynamicsCompressor();
        out.connect(ctx.destination);
        // part 1: a run up G5 C6 E6 G6, then a C chord over a bass C
        [783.99, 1046.5, 1318.5, 1568].forEach((f, k) => tone(f, k * 0.09, 0.14, 0.3, 'triangle'));
        for (const f of [523.25, 659.25, 783.99, 1046.5]) tone(f, 0.38, 0.55, 0.22, 'triangle');
        tone(130.81, 0.38, 0.55, 0.4, 'sine');
        // part 2: A5 B5, then the big C chord, held, an octave wider, over a bass C
        tone(1760, 0.95, 0.12, 0.28, 'triangle');
        tone(1975.5, 1.05, 0.12, 0.28, 'triangle');
        for (const f of [523.25, 659.25, 783.99, 1046.5, 1318.5, 2093]) tone(f, 1.16, 1.5, 0.22, 'triangle');
        tone(65.41, 1.16, 1.4, 0.5, 'sine');
        tone(130.81, 1.16, 1.4, 0.35, 'sine');
        // twinkles falling down over the held chord
        [4186, 3520, 3136, 2637, 2349.3, 2093, 3136, 4186].forEach((f, k) => tone(f, 1.25 + k * 0.12, 0.3, 0.12));
    } catch {} // no audio in this browser: the reveal is enough
};

const noEgg = (error) => {
    console.warn('3D egg unavailable, showing the flat egg.', error);
    return null;
};

// the egg and its load stay out of Alpine's reactive store: a proxy around a three.js scene would only slow it down
let egg = null; // resolves to the scene, or to null; only while the dialog is open
let loading = null; // resolves to a function that makes the scene, or to null when 3D is not available

Alpine.store('reveal', {
    flat: false, // this open has no 3D egg: show the flat one
    count: 0, // vouchers ready, as the page last knew
    sum: '0.00',
    items: [],
    shown: '', // the total, counting up
    out: false, // the codes have slid in
    err: '',
    msg: '',
    seq: 0, // each open is a new run; a late answer to an old one is dropped

    // the pointer is on the Home egg: the tick-tock plays, again every 0.9 s, until it leaves (or the egg is gone: a page swap fires no
    // mouseleave). A browser plays nothing before the first tap or click on the page, so until then this is silent.
    hum: 0,
    hover(el) {
        if (this.hum || (navigator.userActivation && !navigator.userActivation.hasBeenActive)) return;
        const go = () => (el.isConnected && el.matches(':hover') ? sfx('hover') : this.unhover());
        go();
        this.hum = setInterval(go, 900);
    },

    unhover() {
        clearInterval(this.hum);
        this.hum = 0;
    },

    warm() {
        if (loading) return;
        if (!hasWebGL()) return;
        loading = (async () => {
            try {
                // three must run first (reveal3d uses its global), but all of it loads in parallel
                const chunk = import('./reveal3d.js');
                const shape = import('./shell3d.js').then((m) => m.eggShape());
                await loadScript(document.querySelector('[data-three]').dataset.three);
                const [{ createEgg }, shell] = [await chunk, await shape];
                return () => createEgg(document.createElement('canvas'), shell);
            } catch (error) {
                return noEgg(error);
            }
        })();
    },

    async open(n) {
        const dlg = document.getElementById('reveal');
        const seq = ++this.seq;
        this.unhover();
        this.count = n;
        this.items = [];
        this.out = false;
        this.err = '';
        this.shown = '';
        this.flat = false;
        document.documentElement.style.setProperty('--sb', innerWidth - document.documentElement.clientWidth + 'px');
        dlg.showModal();
        this.warm();
        // the tap itself gets a sound. A browser lets audio start only as part of a tap (from /home#crack there is none, so no sound), and a timer
        // under a second still counts. The first start stops the page for up to 0.4 s on a phone, so then the dialog is drawn first.
        if (Alpine.store('bell')?.ctx) sfx('tap');
        else setTimeout(sfx, 50, 'tap');

        // the scene, a moment after the dialog so that one is on screen first
        const scene = loading?.then(async (make) => {
            await new Promise((done) => setTimeout(done, 50));
            return make && seq === this.seq && dlg.open ? (egg ??= make().catch(noEgg)) : null;
        });
        const [r, three] = await Promise.all([
            call('GET', '/api/my/vouchers?ready=50&used=1'),
            scene ? Promise.race([scene, new Promise((done) => setTimeout(done, SLOW, null))]) : null,
        ]);
        if (seq !== this.seq || !dlg.open || !r) return;
        const ready = r.data.counts?.ready;
        if (!r.ok || !ready?.n) {
            this.err = r.ok ? 'No vouchers are ready to use right now.' : 'Could not load your vouchers. Close this and try again.';
            return;
        }
        this.count = ready.n;
        this.sum = ready.amt;
        this.items = r.data.ready.items;

        const still = reduce();
        const finish = () => this.finish(seq, still);
        if (!three || still) sfx(3); // no 3D shake to follow: just the burst
        if (!three) {
            this.flat = true;
            return void setTimeout(finish, still ? 0 : 450);
        }
        // the coupons are drawn on a canvas: wait for the fonts they use
        await Promise.all(['700 52px "Plus Jakarta Sans"', '800 100px "Plus Jakarta Sans"'].map((f) => document.fonts?.load(f))).catch(() => {});
        if (seq !== this.seq || !dlg.open) return;
        three.play(dlg.querySelector('.stage'), this.items.slice(0, 3).map((v) => v.amount), finish, still, sfx);
        setTimeout(finish, 6000);
    },

    // the codes slide in, and the total counts up to the sum
    finish(seq, still) {
        if (seq !== this.seq || this.out) return;
        this.out = true;
        if (still) return void (this.shown = pesos(this.sum));
        const t0 = Date.now();
        const step = () => {
            if (seq !== this.seq) return;
            const k = Math.min(1, (Date.now() - t0) / 800);
            this.shown = k < 1 ? pesos(Number(this.sum) * (1 - (1 - k) ** 3)) : pesos(this.sum); // exact at the end
            if (k < 1) requestAnimationFrame(step);
        };
        step();
    },

    // the dialog closed, or Home is left under it: the scene goes once the fade is over
    closed() {
        this.seq++;
        setTimeout(() => {
            if (document.getElementById('reveal')?.open) return;
            egg?.then((e) => e?.free());
            egg = null;
        }, 350);
    },

    async copy(code) {
        try {
            await navigator.clipboard.writeText(code);
            this.say(`${code} copied`);
            this.copied = code;
            clearTimeout(this.copyTimer);
            this.copyTimer = setTimeout(() => (this.copied = ''), 1800);
        } catch {
            this.say(`Copy this code: ${code}`);
        }
    },

    say(text) {
        const el = document.getElementById('rv-toast');
        this.msg = text;
        if (el.matches(':popover-open')) el.hidePopover();
        el.showPopover();
        el.classList.add('on');
        clearTimeout(this.msgTimer);
        this.msgTimer = setTimeout(() => el.classList.remove('on'), 2800);
    },

    copied: '',

    // "5 pcs, returned breakages"
    detail: (v) => (v.pcs ? `${v.pcs} ${v.pcs === 1 ? 'pc' : 'pcs'}${v.issue ? ', ' + v.issue.toLowerCase() : ''}` : ''),
    peso: pesos,
});
