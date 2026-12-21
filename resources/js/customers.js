import Alpine from 'alpinejs';
import { call } from './http.js';

/*
 * The Customers list. The Blade page carries no data; this reads GET /api/customers (25 a page; ?q=, ?sort=, ?dir= and
 * ?page= are answered by the server). Loaded before shell.js (see the @push in customers.blade.php): components must
 * exist before Alpine starts. Follows the prototype's custPage().
 */
// [sort key, label]
const COLS = [['name', 'Customer'], ['store', 'Store code'], ['id', 'Customer ID']];
const PER_PAGE = 25;

Alpine.data('custs', () => ({
    cols: COLS,
    items: null, // null while loading (the page shows skeleton rows)
    q: '',
    sort: 'name',
    dir: 'asc',
    page: 1,
    pageCount: 1, // not `pages`: that is the nav (shell) and this component sits inside it
    total: 0,
    all: 0,
    synced: null,
    busy: false,
    err: '',
    seq: 0, // the newest request wins: a slow answer to an old search is dropped
    timer: 0,

    init() {
        this.load();
    },

    async load() {
        const seq = ++this.seq;
        this.busy = true;
        this.err = '';
        const p = new URLSearchParams({ page: this.page, q: this.q.trim(), sort: this.sort, dir: this.dir });
        const r = await call('GET', `/api/customers?${p}`);
        if (seq !== this.seq || !r) return;
        this.busy = false;
        if (!r.ok) {
            this.err = 'Could not load the customers. Reload the page.';
            this.items ??= [];
            return;
        }
        ({ items: this.items, page: this.page, pages: this.pageCount, total: this.total, all: this.all, synced: this.synced } = r.data);
    },

    // a new search or sort starts again at page 1
    search() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.restart(), 250);
    },

    restart() {
        this.page = 1;
        this.load();
    },

    sortBy(key) {
        this.dir = this.sort === key && this.dir === 'asc' ? 'desc' : 'asc';
        this.sort = key;
        this.restart();
    },

    go(n) {
        this.page = n;
        this.load();
    },

    get foot() {
        if (!this.items) return 'Loading';
        const n = this.items.length;
        const from = n ? (this.page - 1) * PER_PAGE + 1 : 0;
        const shown = this.pageCount > 1 ? `Showing ${from}–${from + n - 1} of ${this.total.toLocaleString('en-US')}` : `Showing ${n} of ${this.all.toLocaleString('en-US')}`;
        return this.synced ? `${shown}. Last synced from Shopify ${this.when(this.synced)}.` : `${shown}.`;
    },

    // "21 Dec, 2:00 am" in the store's time zone, whatever the browser's is
    when: (iso) =>
        new Intl.DateTimeFormat('en-PH', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila' }).format(new Date(iso)),

    initials: (name) => name.split(/\s+/).filter(Boolean).filter((_, i, a) => i === 0 || i === a.length - 1).map((w) => w[0]).join('').toUpperCase(),
}));
