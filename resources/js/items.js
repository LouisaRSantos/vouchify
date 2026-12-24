import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { call, read, say } from './http.js';

/*
 * The Items list (slice 19b, read only). The Blade page carries no data; this reads GET /api/items (25 a page; ?q=, ?show=,
 * ?sort=, ?dir= and ?page= are answered by the server). Loaded before shell.js (see the @push in items.blade.php): components
 * must exist before Alpine starts. Follows the prototype's itemsPage(). Slice 19c: the Sync from BOS button (queues a job, then watches
 * GET /api/items for the "last synced" time to move) and the latest claims in the drawer.
 */
// [sort key, label, numeric, class, sortable]. Unit has no sort: it is a code and a number, not a name. The class is how the CSS
// finds a column (th:nth-child would count the <template> that draws the headers).
const COLS = [['name', 'Item', 0, '', 1], ['type', 'Type', 0, 'ty', 1], ['unit', 'Unit', 0, '', 0], ['n', 'Claims', 1, '', 1], ['pcs', 'Pieces', 1, '', 1], ['amt', 'Amount', 1, '', 1], ['last', 'Last claimed', 1, 'la', 1]];
const PER_PAGE = 25;
// the request screen's chip colours per stage (the same map as requests.js)
const CHIP = { filed: 'review', returned: 'returned', endorsed: 'logistics', approved: 'logistics', issued: 'issued', used: 'used', rejected: 'closed', covered: 'closed' };
const POLL_MS = 10000; // while a sync is on its way: how often to look
const POLL_FOR = 120000; // and for how long

Alpine.data('itemList', () => ({
    cols: COLS,
    items: null, // null while loading (the page shows skeleton rows)
    q: '',
    show: '', // the chip: '' (all) or 'claimed'
    sort: 'amt',
    dir: 'desc',
    page: 1,
    pageCount: 1, // not `pages`: that is the nav (shell) and this component sits inside it
    total: 0,
    all: null,
    claimed: null,
    totals: null,
    cur: null, // the item open in the drawer
    claims: null, // its latest claims (null while loading)
    run: null, // the last BOS sync: { status, at }
    canSync: false,
    syncing: false,
    msg: '',
    pollTimer: 0,
    synced: null,
    busy: false,
    err: '',
    seq: 0, // the newest request wins: a slow answer to an old search is dropped
    timer: 0,

    init() {
        comeBack(this, ['q', 'sort', 'dir', 'page', 'show']);
        this.load();
    },

    destroy() {
        clearTimeout(this.timer);
        clearTimeout(this.pollTimer);
        clearTimeout(this.msgTimer);
        this.seq++; // an answer that lands after leaving the page is dropped
    },

    async load(quiet = false) {
        const seq = ++this.seq;
        if (!quiet) this.busy = true;
        this.err = '';
        const p = new URLSearchParams({ page: this.page, q: this.q.trim(), show: this.show, sort: this.sort, dir: this.dir });
        for await (const r of read(`/api/items?${p}`)) {
            if (seq !== this.seq || !r) return;
            this.busy = false;
            if (!r.ok) {
                if (quiet) return;
                this.err = 'Could not load the items. Reload the page.';
                this.items ??= [];
                return;
            }
            ({ items: this.items, page: this.page, pages: this.pageCount, total: this.total, all: this.all, claimed: this.claimed, totals: this.totals, synced: this.synced, run: this.run } = r.data);
            this.canSync = r.data.can.sync;
        }
    },

    // a new search, filter or sort starts again at page 1
    search() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.restart(), 250);
    },

    restart() {
        this.page = 1;
        this.load();
    },

    get chips() {
        return [['', 'All', this.all], ['claimed', 'Claimed', this.claimed]];
    },

    pick(key) {
        this.show = key;
        this.restart();
    },

    sortBy(key) {
        this.dir = this.sort === key ? (this.dir === 'asc' ? 'desc' : 'asc') : key === 'name' || key === 'type' ? 'asc' : 'desc';
        this.sort = key;
        this.restart();
    },

    go(n) {
        this.page = n;
        this.load();
    },

    async open(i) {
        this.cur = i;
        this.claims = null;
        this.$refs.drawer.showModal();
        const r = await call('GET', `/api/items/${encodeURIComponent(i.code)}/claims`);
        if (!r || this.cur !== i) return; // closed, or another item opened meanwhile
        this.claims = r.ok ? r.data.items : [];
    },

    chip: (stage) => `s-${CHIP[stage] ?? 'closed'}`,

    // Sync from BOS: the server only queues the job. Then look every 10 s, for 2 minutes, until a newer run has finished.
    async sync() {
        if (this.syncing) return;
        this.syncing = true;
        this.err = '';
        const r = await call('POST', '/api/items/sync');
        if (!r) return;
        if (!r.ok) {
            this.syncing = false;
            this.err = say(r);
            return;
        }
        this.runBefore = this.run?.at ?? null;
        this.until = Date.now() + POLL_FOR;
        this.say(r.data.queued ? 'Sync queued. It runs within a minute.' : r.data.message);
        this.watch();
    },

    watch() {
        this.pollTimer = setTimeout(async () => {
            await this.load(true);
            const fresh = this.run && this.run.at !== this.runBefore;
            if (fresh && this.run.status !== 'running') {
                this.syncing = false;
                this.say(this.run.status === 'done' ? 'Items are up to date' : 'The sync failed');
            } else if (Date.now() > this.until) {
                this.syncing = false;
                this.say('Still waiting. Check back in a minute.');
            } else {
                this.watch();
            }
        }, POLL_MS);
    },

    say(text) {
        this.msg = text;
        clearTimeout(this.msgTimer);
        this.msgTimer = setTimeout(() => (this.msg = ''), 4000);
    },

    get foot() {
        if (!this.items) return 'Loading';
        const n = this.items.length;
        const from = n ? (this.page - 1) * PER_PAGE + 1 : 0;
        const shown = this.pageCount > 1 ? `Showing ${from}–${from + n - 1} of ${this.num(this.total)}` : `Showing ${n} of ${this.num(this.all)}`;
        const info = `${shown}. Product info comes from the BOS item master${this.synced ? `, last synced ${this.when(this.synced)}` : ''}. Claim info is counted from Vouchify requests.`;
        return this.run?.status === 'failed' && !this.syncing ? `${info} The last sync failed. Try again.` : info;
    },

    num: (n) => (n === null || n === undefined ? '' : Number(n).toLocaleString('en-US')),

    // "BDL of 20" (the drawer: "BDL, 20 eggs"); money is a 2-decimal string from the server, shown as pesos
    peso: (v) => '₱' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }),

    unit: (i, long = false) => (!i.unit ? '–' : i.per ? (long ? `${i.unit}, ${i.per} eggs` : `${i.unit} of ${i.per}`) : i.unit),

    day: (iso) => new Intl.DateTimeFormat('en-PH', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Manila' }).format(new Date(iso)),

    // "21 Dec, 2:30 am" in the store's time zone, whatever the browser's is
    when: (iso) =>
        new Intl.DateTimeFormat('en-PH', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila' }).format(new Date(iso)),

    // the prototype's shell(): an egg tinted by the name, a little smaller for small sizes. Names come from BOS, so only the colour
    // and size are chosen from them; the markup itself is fixed.
    egg(i) {
        const l = `${i.name} ${i.type ?? ''}`.toLowerCase();
        const fill = /white/.test(l) ? 'light-dark(#fffaf0,#f6efe4)' : /salted/.test(l) ? '#c93a78' : '#c98a5c';
        const z = /jumbo/.test(l) ? 1.05 : /medium/.test(l) ? 0.78 : /small/.test(l) ? 0.65 : 0.92;
        return `<svg viewBox="0 0 60 72" aria-hidden="true" style="transform:scale(${z})"><path d="M30 4C44 4 54 24 54 42 54 58 44 68 30 68S6 58 6 42C6 24 16 4 30 4Z" style="fill:${fill}" stroke="#2b1a0d" stroke-width="2"/><ellipse cx="20" cy="22" rx="4" ry="8" transform="rotate(22 20 22)" fill="#ffffff90"/></svg>`;
    },
}));
