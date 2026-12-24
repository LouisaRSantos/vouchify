import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { call, read } from './http.js';

/*
 * The API logs list (slice 24b, read only). The Blade page carries no data; this reads GET /api/api-logs (?q=, ?system=, ?period= and
 * ?per= are answered by the server) and GET /api/api-logs/{id} for the drawer's Sent and Received. Loaded before shell.js (see the @push
 * in api-logs.blade.php): components must exist before Alpine starts. Follows the prototype-v2 apiPage(). No live polling.
 */
const STEP = 50; // "Show 50 more"
const FIRST = 100; // the first page
const SYSTEMS = { shopify: 'Shopify', erp: 'ERP', email: 'Email', google: 'Google Drive' };
const CHIPS = [['', 'All', 'all'], ['shopify', 'Shopify', 'shopify'], ['erp', 'ERP', 'erp'], ['email', 'Email', 'email'], ['google', 'Google Drive', 'google'], ['err', 'Errors', 'err']];
// 24x24 stroked icons from the prototype: a bag, a box, an envelope
const ICON = {
    shopify: 'M6 8h12l1 12H5zM9 10V7a3 3 0 0 1 6 0v3',
    erp: 'M3.500 8 12 4l8.500 4v8.500L12 20.500l-8.500-4zM3.500 8l8.500 4 8.500-4M12 12v8.500',
    email: 'M3 6h18v13H3zM3 7l9 7 9-7',
    google: 'M4 5h16v14H4zM4 16l5-5 4 4 3-3 4 4M15 9a1 1 0 1 0 .01 0',
};
const MANILA = { timeZone: 'Asia/Manila' };
// the calendar day in Manila, as "2026-12-22": what "Today" and "Yesterday" are measured against
const ymd = (d) => new Intl.DateTimeFormat('en-CA', MANILA).format(d);

Alpine.data('apiLogs', () => ({
    SYSTEMS,
    ICON,
    rows: null, // null while loading (the page shows skeleton rows)
    q: '',
    period: '7',
    system: '',
    per: FIRST,
    more: false,
    total: 0,
    counts: null,
    totals: null,
    cur: null, // the call open in the drawer
    detail: null, // its Sent and Received, once read
    detailErr: '',
    busy: false,
    err: '',
    seq: 0, // the newest request wins: a slow answer to an old search is dropped
    timer: 0,

    init() {
        comeBack(this, ['q', 'period', 'system', 'per']);
        this.load();
    },

    destroy() {
        clearTimeout(this.timer);
        this.seq++; // an answer that lands after leaving the page is dropped
    },

    async load() {
        const seq = ++this.seq;
        this.busy = true;
        this.err = '';
        const p = new URLSearchParams({ q: this.q.trim(), period: this.period, system: this.system, per: this.per });
        for await (const r of read(`/api/api-logs?${p}`)) {
            if (seq !== this.seq || !r) return;
            this.busy = false;
            if (!r.ok) {
                this.err = 'Could not load the API logs. Reload the page.';
                this.rows ??= [];
                return;
            }
            ({ rows: this.rows, more: this.more, total: this.total, counts: this.counts, totals: this.totals } = r.data);
        }
    },

    // a new search or filter starts again with the first 100
    search() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.restart(), 250);
    },

    restart() {
        this.per = FIRST;
        this.load();
    },

    pick(key) {
        this.system = key;
        this.restart();
    },

    showMore() {
        this.per += STEP;
        this.load();
    },

    get chips() {
        return CHIPS.map(([k, l, c]) => [k, l, this.counts?.[c] ?? null]);
    },

    get foot() {
        if (!this.rows) return 'Loading';
        return `Showing ${this.rows.length} of ${this.num(this.total)} calls.`;
    },

    async open(a) {
        this.cur = a;
        this.detail = null;
        this.detailErr = '';
        this.$refs.drawer.showModal();
        const r = await call('GET', `/api/api-logs/${a.id}`);
        if (this.cur?.id !== a.id) return; // another call (or none) is open by now
        if (r?.ok) this.detail = r.data;
        else this.detailErr = 'Could not load this call. Close it and try again.';
    },

    // A request number opens the request (a popup with the sidebar layout, else its page); Ctrl, Cmd, Shift or a middle click still
    // goes to the page. A popup opened over the drawer would hide behind it, so the drawer closes first.
    openRequest(e, id) {
        if (e.ctrlKey || e.metaKey || e.shiftKey || e.button) return;
        e.preventDefault();
        this.$refs.drawer.close();
        if (this.side) dispatchEvent(new CustomEvent('rq-open', { detail: id }));
        else dispatchEvent(new CustomEvent('go', { detail: `/requests/${id}` }));
    },

    // Shopify has a status; the ERP and email do not, so they say only OK or Error. A 200 that failed is just "Error".
    result: (a) => (a.ok ? (a.code ? `OK ${a.code}` : 'OK') : a.code && a.code !== 200 ? `Error ${a.code}` : 'Error'),

    json: (v) => (v === null || v === undefined ? '–' : JSON.stringify(v, null, 2)),

    num: (n) => (n === null || n === undefined ? '' : Number(n).toLocaleString('en-US')),

    day(iso) {
        const d = new Date(iso);
        const now = Date.now();
        if (ymd(d) === ymd(now)) return 'Today';
        if (ymd(d) === ymd(now - 864e5)) return 'Yesterday';
        return new Intl.DateTimeFormat('en-PH', { day: 'numeric', month: 'short', year: 'numeric', ...MANILA }).format(d);
    },

    clock: (iso) => new Intl.DateTimeFormat('en-PH', { hour: 'numeric', minute: '2-digit', ...MANILA }).format(new Date(iso)),

    full: (iso) =>
        new Intl.DateTimeFormat('en-PH', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', second: '2-digit', ...MANILA }).format(new Date(iso)),
}));
