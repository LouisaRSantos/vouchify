import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { call, read } from './http.js';

/*
 * The staff RA records page (slice 28). The Blade page carries no data; this reads GET /api/ras (10 a page; ?q=, ?sort=, ?dir= and
 * ?page= are answered by the server). Loaded before shell.js (see the @push in ras.blade.php): components must exist before Alpine
 * starts. Follows the prototype's raPage() / raFill(). A row opens the request, as a row of the Requests list does. No live polling:
 * RA records are not something a person waits on.
 */
const DAY = 864e5;
// [sort key, label, right-aligned]
const COLS = [['name', 'RA'], ['pcs', 'Reason'], ['t', 'Received'], ['amount', 'BOS amount', 1]];

Alpine.data('raList', () => ({
    cols: COLS,
    items: null, // null while loading (the page shows skeleton rows)
    q: '',
    sort: '',
    dir: 'asc',
    page: 1,
    pageCount: 1, // not `pages`: that is the nav (shell) and this component sits inside it
    total: 0,
    busy: false,
    err: '',
    seq: 0, // the newest request wins: a slow answer to an old search is dropped
    timer: 0,

    init() {
        comeBack(this, ['q', 'sort', 'dir', 'page']);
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
        for await (const r of read(`/api/ras?${new URLSearchParams({ page: this.page, q: this.q.trim(), sort: this.sort, dir: this.dir })}`)) {
            if (seq !== this.seq || !r) return;
            this.busy = false;
            if (!r.ok) {
                this.err = 'Could not load the RA records. Reload the page.';
                this.items ??= [];
                return;
            }
            ({ items: this.items, page: this.page, pages: this.pageCount, total: this.total } = r.data);
        }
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
        const from = n ? (this.page - 1) * 10 + 1 : 0;
        return n ? `Showing ${from}–${from + n - 1} of ${this.total.toLocaleString('en-US')}` : 'Showing 0';
    },

    // The whole row opens the request (a popup with the sidebar layout, else its page); the name is a real link for the keyboard and
    // open-in-new-tab, and Ctrl, Cmd, Shift or a middle click on it still goes to the page.
    open(e, id) {
        if (e.target.closest('a') && (e.ctrlKey || e.metaKey || e.shiftKey || e.button)) return;
        if (!this.side) {
            if (!e.target.closest('a')) dispatchEvent(new CustomEvent('go', { detail: `/requests/${id}` }));
            return;
        }
        e.preventDefault();
        dispatchEvent(new CustomEvent('rq-open', { detail: id }));
    },

    initials: (name) => name.split(/\s+/).filter(Boolean).filter((_, i, a) => i === 0 || i === a.length - 1).map((w) => w[0]).join('').toUpperCase(),

    // "Today", "1 day ago", "3 days ago" (24 hour days, as the Requests list counts them)
    age(iso) {
        if (!iso) return '';
        const d = Math.floor((Date.now() - new Date(iso)) / DAY);
        return d < 1 ? 'Today' : d === 1 ? '1 day ago' : `${d} days ago`;
    },

    // DECIMAL arrives as a string like "99.00": the comma goes in by hand, so no number type touches the money
    peso: (s) => '₱' + String(s).replace(/\B(?=(\d{3})+(?!\d))(?<!\.\d*)/g, ','),
}));
