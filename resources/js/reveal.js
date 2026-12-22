import Alpine from 'alpinejs';
import { call } from './http.js';

/*
 * The crack-the-egg reveal (slice 32c), for the customer. The Blade dialog (partials/reveal.blade.php) carries no data.
 *
 * The Home hero shows plain pictures of the egg (public/img/egg-*.webp, drawn once from the 3D scene), so the page needs no 3D.
 * The 3D egg is for the reveal only, and follows "Heavy visuals" in docs/design.md:
 *  1. warm(): once the Home page has its data and there is a voucher to crack, load three.js (self-hosted, low priority) and the egg
 *     (reveal3d.js), so a tap finds them ready.
 *  2. open(): the dialog opens at once; the codes are asked for then (GET /api/my/vouchers), and the egg shakes, bursts and lets the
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

// the egg and its load stay out of Alpine's reactive store: a proxy around a three.js scene would only slow it down
let egg = null;
let loading = null; // resolves to the egg, or to null when 3D is not available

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

    warm() {
        if (loading || egg) return;
        if (!hasWebGL()) return;
        loading = (async () => {
            try {
                // three must run first (reveal3d uses its global), but both download in parallel
                const chunk = import('./reveal3d.js');
                await loadScript(document.querySelector('[data-three]').dataset.three);
                const { createEgg } = await chunk;
                egg = createEgg(document.createElement('canvas'));
                return egg;
            } catch (error) {
                console.warn('3D egg unavailable, showing the flat egg.', error);
                return null;
            }
        })();
    },

    async open(n) {
        const dlg = document.getElementById('reveal');
        const seq = ++this.seq;
        this.count = n;
        this.items = [];
        this.out = false;
        this.err = '';
        this.shown = '';
        this.flat = false;
        document.documentElement.style.setProperty('--sb', innerWidth - document.documentElement.clientWidth + 'px');
        dlg.showModal();
        this.warm();

        const [r, three] = await Promise.all([
            call('GET', '/api/my/vouchers?ready=50&used=1'),
            loading ? Promise.race([loading, new Promise((done) => setTimeout(done, SLOW, null))]) : null,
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
        if (!three) {
            this.flat = true;
            return void setTimeout(finish, still ? 0 : 450);
        }
        // the coupons are drawn on a canvas: wait for the fonts they use
        await Promise.all(['700 52px "Plus Jakarta Sans"', '800 100px "Plus Jakarta Sans"'].map((f) => document.fonts?.load(f))).catch(() => {});
        if (seq !== this.seq || !dlg.open) return;
        three.play(dlg.querySelector('.stage'), this.items.slice(0, 3).map((v) => v.amount), finish, still);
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

    // the dialog closed: the egg goes back together once the fade is over
    closed() {
        this.seq++;
        setTimeout(() => {
            if (!document.getElementById('reveal')?.open) egg?.home();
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
