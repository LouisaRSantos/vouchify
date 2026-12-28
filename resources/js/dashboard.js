import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { arrived } from './flood.js';
import { read } from './http.js';
import { startPulse } from './pulse.js';

/*
 * The admin Dashboard (docs/design.md, Dashboard). The Blade page carries no data: this reads GET /api/dashboard,
 * /api/dashboard/eggs and /api/dashboard/vouchers at the same time (the numbers are worked out by the server; this only
 * draws them and shows each as it arrives). Loaded before shell.js (see the @push in home.blade.php).
 */
const peso0 = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); // display only
const whole = new Intl.NumberFormat('en-PH', { maximumFractionDigits: 0 });
const dayShort = new Intl.DateTimeFormat('en-PH', { timeZone: 'UTC', day: 'numeric', month: 'short' });
const dayLong = new Intl.DateTimeFormat('en-PH', { timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric' });
const still = matchMedia('(prefers-reduced-motion: reduce)');

const peso = (v) => '₱' + peso0.format(v);
const pcs = (n) => whole.format(Math.round(n)) + ' pcs';
// how long: "5 min", "3 hours", "1.5 days"
const span = (ms) => {
    const h = ms / 36e5;
    if (h < 1) return Math.max(1, Math.round(ms / 6e4)) + ' min';
    if (h < 24) return Math.round(h) + (Math.round(h) === 1 ? ' hour' : ' hours');
    return (h / 24).toFixed(1).replace('.0', '') + (h < 36 ? ' day' : ' days');
};
const day = (d, long) => (long ? dayLong : dayShort).format(new Date(d + 'T00:00:00Z'));
const chips = { filed: 'review', returned: 'returned', endorsed: 'logistics', approved: 'logistics' };

// the prototype's egg picture for one item: size from the name, colour from the kind (the names are ours, from BOS)
const shell = (name) => {
    const l = name.toLowerCase();
    const c = /white/.test(l) ? 'light-dark(#fffaf0,#f6efe4)' : /salted/.test(l) ? '#c93a78' : '#c98a5c';
    const z = /jumbo/.test(l) ? 1.05 : /medium/.test(l) ? 0.78 : /small/.test(l) ? 0.65 : 0.92;
    return `<svg viewBox="0 0 60 72" aria-hidden="true" style="transform:scale(${z})"><path d="M30 4C44 4 54 24 54 42 54 58 44 68 30 68S6 58 6 42C6 24 16 4 30 4Z" style="fill:${c}" stroke="#2b1a0d" stroke-width="2"/><ellipse cx="20" cy="22" rx="4" ry="8" transform="rotate(22 20 22)" fill="#ffffff90"/></svg>`;
};

// Icon paths from docs/design/prototype.html (24x24, stroked)
const IC = {
    vouchers: 'M4.500 6.500h15A1.500 1.500 0 0 1 21 8v1.800a2.250 2.250 0 0 0 0 4.400V16a1.500 1.500 0 0 1-1.500 1.500h-15A1.500 1.500 0 0 1 3 16v-1.800a2.250 2.250 0 0 0 0-4.400V8a1.500 1.500 0 0 1 1.500-1.500zM14.500 7v1.500M14.500 11v2M14.500 15.500V17',
    bag: 'M6 8h12l1 12H5zM9 10V7a3 3 0 0 1 6 0v3',
    products: 'M12 3c4 0 7 6 7 10.500a7 7 0 0 1-14 0C5 9 8 3 12 3z',
    logs: 'M12 7v5l3 2M12 3a9 9 0 1 0 .01 0',
    as: 'M12 3l7 3v6c0 5-4 8-7 9-3-1-7-4-7-9V6zM9 12l2 2 4-4',
    logistics: 'M2 6h12v11H2zM14 10h4l4 4v3h-8M7 15.500a2 2 0 1 0 .01 0M18 15.500a2 2 0 1 0 .01 0',
    reasons: 'M9 5 4 10l5 5M4 10h10a5 5 0 0 1 0 10h-3',
    other: 'M5 4h14v11l-5 5H5zM8.500 9h7M8.500 13h4',
    next: 'M5 12h13M12.500 6l6 6-6 6',
    up: 'M6 15l6-6 6 6',
    down: 'M6 9.500l6 6 6-6',
};

// The holders of an open request: where it sits, what to call it, and the list it opens.
const HOLDERS = [
    ['review', 'Account specialists', 'as'],
    ['logistics', 'Logistics', 'logistics'],
    ['returned', 'Customers, to fix', 'reasons'],
];

// x-roll="{ v, f }": a number rolls from what is on screen to the new value (650 ms, easing out)
Alpine.directive('roll', (el, { expression }, { effect, evaluateLater }) => {
    const get = evaluateLater(expression);
    effect(() =>
        get(({ v, f }) => {
            const from = Number(el.dataset.v) || 0;
            el.dataset.v = v;
            cancelAnimationFrame(el.raf);
            if (still.matches || from === v) return void (el.textContent = f(v));
            let t0;
            const step = (t) => {
                const k = Math.min(1, (t - (t0 ??= t)) / 650);
                el.textContent = f(from + (v - from) * (1 - (1 - k) ** 3));
                if (k < 1 && el.isConnected) el.raf = requestAnimationFrame(step);
            };
            // after sign-in the roll waits until the orange has gone; a newer value meanwhile takes its place
            arrived.then(() => el.dataset.v === String(v) && (el.raf = requestAnimationFrame(step)));
        }),
    );
});

// a change against the period before: { same } or { up, good, text }; null when there is nothing to compare with
const diff = (d, f, more, less, goodWhenLower) => {
    if (Math.abs(d) < 0.005) return { same: true };
    return { up: d > 0, tone: goodWhenLower ? (d < 0 ? 'up' : 'dn') : '', text: `${f(Math.abs(d))} ${d > 0 ? more : less}` };
};

Alpine.data('dash', () => ({
    IC,
    days: 30,
    idx: null, // GET /api/dashboard
    eggs: null, // GET /api/dashboard/eggs
    vch: null, // GET /api/dashboard/vouchers
    err: '',
    seq: 0, // the newest ask wins: a slow answer for a period already left is dropped
    cur: 0, // the day the chart's cursor is on
    peso,
    shell,
    span,

    init() {
        comeBack(this, ['days']);
        this.load(true);
        startPulse();
        // the chart is drawn to the width it has: draw again when the room changes (sidebar, window, phone turning)
        this.$nextTick(() => {
            this.ro = new ResizeObserver(() => this.draw(false));
            this.ro.observe(this.$refs.plot);
        });
    },

    destroy() {
        this.ro?.disconnect();
    },

    pick(d) {
        if (d === this.days) return;
        this.days = d;
        this.load(false);
    },

    async load(first) {
        const seq = ++this.seq;
        this.err = '';
        const q = `?days=${this.days}`;
        const ask = async (url, key, after) => {
            for await (const r of read(url + q)) {
                if (seq !== this.seq || !r) return;
                if (!r.ok) return void (this.err = 'Could not load the dashboard. Reload the page.');
                this[key] = r.data;
                after?.();
            }
        };
        await Promise.all([
            ask('/api/dashboard', 'idx'),
            ask('/api/dashboard/eggs', 'eggs'),
            ask('/api/dashboard/vouchers', 'vch', () => this.$nextTick(() => this.draw(true))),
        ]);
    },

    // ---- what the page says ----
    get vs() {
        if (!this.idx) return '';
        return this.idx.compare ? `Compared with the ${this.days} days before` : `No earlier ${this.days} days to compare with yet`;
    },

    get need() {
        const n = this.idx?.need.n ?? 0;
        return { n, text: `${n} request${n === 1 ? '' : 's'} need${n === 1 ? 's' : ''} you` };
    },

    // approved requests with no voucher after 30 minutes, and mails that keep failing
    get stuck() {
        return this.idx?.stuck ?? {};
    },

    openOldest() {
        const id = this.idx.need.oldest;
        if (id) this.$dispatch('rq-open', id);
        else dispatchEvent(new CustomEvent('go', { detail: '/requests?stage=review' }));
    },

    // the four cards; v is a number to roll, f says how to show it
    get kpis() {
        const i = this.idx, v = this.vch, cmp = !!i?.compare;
        const a = v?.approved, u = v?.used;
        const claims = i?.claims;
        const avg = v?.avg_secs, prev = v?.prev_avg_secs;
        const n = (x, one, many) => `${x} ${x === 1 ? one : many}`;
        return [
            { label: 'Vouchers approved', icon: 'vouchers', v: Number(a?.amt ?? 0), f: peso, sub: v ? n(a.n, 'voucher', 'vouchers') : '', d: cmp && v ? diff(Number(a.diff), peso, 'more', 'less') : null },
            { label: 'Vouchers used', icon: 'bag', v: Number(u?.amt ?? 0), f: peso, sub: v ? n(u.n, 'order', 'orders') : '', d: cmp && v ? diff(Number(u.diff), peso, 'more', 'less') : null },
            { label: 'Eggs claimed', icon: 'products', v: claims?.pcs ?? 0, f: pcs, sub: i ? n(claims.n, 'request', 'requests') : '', d: cmp && i ? diff(claims.pcs - claims.prev_pcs, (x) => x + ' pcs', 'more', 'fewer', true) : null },
            { label: 'Time to approve', icon: 'logs', v: (avg ?? 0) * 1000, f: (x) => (avg == null ? 'None yet' : span(x)), sub: 'Average, filed to sent', d: cmp && avg != null && prev != null ? diff((avg - prev) * 1000, span, 'slower', 'faster', true) : null },
        ];
    },

    // who is holding the open requests
    get holders() {
        const o = this.idx?.open ?? {};
        const mx = Math.max(1, ...HOLDERS.map((h) => o[h[0]] ?? 0));
        return HOLDERS.map(([k, label, icon], i) => ({ k, label, icon, n: o[k] ?? 0, w: ((o[k] ?? 0) / mx) * 100, i }));
    },

    get openTitle() {
        if (!this.idx) return '';
        const n = Object.values(this.idx.open).reduce((a, b) => a + b, 0);
        return n ? `${n} request${n === 1 ? '' : 's'} open now` : 'Nothing is open right now';
    },

    waits() {
        return (this.idx?.waiting ?? []).map((w) => ({ ...w, wait: span(Date.now() - Date.parse(w.moved)), chip: 's-' + (chips[w.stage] ?? 'review') }));
    },

    // the bars for a list of { name, pcs }: width against the biggest, share of the total
    bars(rows) {
        const top = Math.max(1, ...rows.map((r) => r.pcs));
        const all = rows.reduce((a, r) => a + r.pcs, 0);
        return all ? rows.map((r, i) => ({ ...r, i, w: (r.pcs / top) * 100, pct: Math.round((r.pcs / all) * 100) })) : [];
    },

    get why() {
        return this.idx ? this.bars(this.idx.why) : null;
    },

    get prod() {
        return this.eggs ? this.bars(this.eggs.items) : null;
    },

    // ---- the money chart: running totals, the space between the lines is money customers can still spend ----
    get money() {
        return (this.vch?.series ?? []).map((s) => ({ d: day(s.d), full: day(s.d, true), a: Number(s.a), b: Number(s.b) }));
    },

    get left() {
        const m = this.money.at(-1);
        return m ? m.a - m.b : 0;
    },

    get moneyTitle() {
        if (!this.vch) return '';
        const m = this.money.at(-1);
        if (!m?.a) return 'No vouchers approved yet';
        return this.left ? `${peso(this.left)} in vouchers can still be used` : 'Every voucher has been used';
    },

    get table() {
        const m = this.money;
        return m.filter((p, i) => !i || i === m.length - 1 || p.a !== m[i - 1].a || p.b !== m[i - 1].b).reverse();
    },

    draw(anim) {
        const el = this.$refs.ch;
        const m = this.money;
        const W = el.clientWidth, H = el.clientHeight;
        if (!m.length || !W) return;
        const n = m.length, per = this.days, last = m.at(-1);
        const top = last.a || 100;
        const p10 = 10 ** Math.floor(Math.log10(top / 3));
        const st = [1, 2, 2.5, 5, 10].map((x) => x * p10).find((x) => top / x <= 4);
        const mx = Math.ceil(top / st) * st;
        const nar = W < 460, L = nar ? 44 : 56, R = nar ? 10 : 104, T = 14, B = 30;
        const X = (i) => L + (W - L - R) * (n < 2 ? 1 : i / (n - 1));
        const Y = (v) => T + (H - T - B) * (1 - v / mx);
        const step = (k) => m.map((p, i) => (i ? `H${X(i).toFixed(1)}V${Y(p[k]).toFixed(1)}` : `M${X(0)} ${Y(p[k]).toFixed(1)}`)).join('');
        const under = `V${Y(last.b).toFixed(1)}` + m.slice(0, -1).reverse().map((p, q) => `V${Y(p.b).toFixed(1)}H${X(n - 2 - q).toFixed(1)}`).join('');
        const area = step('a') + under + 'Z';
        const short = (v) => '₱' + (v >= 1000 ? (v / 1000).toFixed(v % 1000 ? 1 : 0) + 'k' : v);
        const ticks = per === 7 ? (nar ? 3 : 8) : nar ? 3 : per === 30 ? 6 : 5;
        let g = '';
        for (let v = 0; v <= mx + 1e-9; v += st) g += `<line x1="${L}" x2="${W - R}" y1="${Y(v)}" y2="${Y(v)}" class="gr"/><text x="${L - 8}" y="${Y(v) + 4}" text-anchor="end">${short(v)}</text>`;
        for (let q = 0; q < ticks; q++) {
            const i = Math.round((q * (n - 1)) / (ticks - 1));
            g += `<text x="${X(i)}" y="${H - 8}" text-anchor="${!nar ? 'middle' : q === ticks - 1 ? 'end' : q ? 'middle' : 'start'}">${m[i].d}</text>`;
        }
        const ya = Y(last.a), yb = Math.max(Y(last.b), ya + 34);
        const lab = (y, a, b) => `<text x="${W - R + 12}" y="${y}"><tspan class="lv">${b}</tspan><tspan x="${W - R + 12}" dy="17">${a}</tspan></text>`;
        const fin = (v) => peso(v).replace('.00', '');
        el.innerHTML = `${g}<g class="${anim && !still.matches ? 'wipe' : ''}"><path d="${area}" class="ar"/><path d="${step('b')}" class="l2"/><path d="${step('a')}" class="l1"/></g><circle cx="${X(n - 1)}" cy="${ya}" r="5" class="c1"/><circle cx="${X(n - 1)}" cy="${Y(last.b)}" r="5" class="c2"/>${nar ? '' : lab(Math.min(ya + 2, H - B - 50), 'issued', fin(last.a)) + lab(Math.min(yb + 2, H - B - 14), 'used', fin(last.b))}<g id="hv" visibility="hidden"><line y1="${T}" y2="${H - B}" class="cr"/><circle r="5" class="c1"/><circle r="5" class="c2"/></g>`;
        el.setAttribute('aria-label', `Running totals over ${per} days. Issued ${peso(last.a)}, used ${peso(last.b)}. Use the left and right arrow keys to read each day.`);

        // the reading: pointer or arrow keys
        const tip = this.$refs.tip, hv = el.querySelector('#hv');
        this.cur = n - 1;
        tip.hidden = true;
        const showAt = (i) => {
            this.cur = Math.max(0, Math.min(n - 1, i));
            const p = m[this.cur], x = X(this.cur);
            hv.setAttribute('visibility', 'visible');
            hv.children[0].setAttribute('x1', x);
            hv.children[0].setAttribute('x2', x);
            [[1, p.a], [2, p.b]].forEach(([q, v]) => {
                hv.children[q].setAttribute('cx', x);
                hv.children[q].setAttribute('cy', Y(v));
            });
            tip.innerHTML = `<p>${p.full}</p><p><i style="background:var(--v1)"></i><b>${peso(p.a)}</b> issued</p><p><i style="background:var(--v2)"></i><b>${peso(p.b)}</b> used</p><p class="sum2"><b>${peso(p.a - p.b)}</b> still usable</p>`;
            tip.hidden = false;
            const w = tip.offsetWidth;
            tip.style.left = (x + w + 20 > W ? Math.max(0, x - w - 14) : x + 14) + 'px';
        };
        const hide = () => {
            hv.setAttribute('visibility', 'hidden');
            tip.hidden = true;
        };
        el.onpointermove = el.onpointerdown = (e) => showAt(Math.round(((e.clientX - el.getBoundingClientRect().left - L) / (W - L - R)) * (n - 1)));
        el.onpointerleave = hide;
        el.onblur = hide;
        el.onfocus = () => el.matches(':focus-visible') && showAt(this.cur);
        el.onkeydown = (e) => {
            const k = { ArrowLeft: -1, ArrowRight: 1 }[e.key];
            if (k) {
                e.preventDefault();
                showAt(this.cur + k);
            } else if (e.key === 'Escape') hide();
        };
    },
}));
