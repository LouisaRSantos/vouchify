import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { call, read } from './http.js';

/*
 * The customer's Requests (slice 31a). The Blade page carries no data; this reads GET /api/my/requests (10 a page; ?q= and ?page= are
 * answered by the server, which words each row's status line). Loaded before shell.js (see the @push in my-requests.blade.php):
 * components must exist before Alpine starts. No live polling: /api/pulse is staff only (the customer bell is slice 35).
 */
const DAY = 864e5;

Alpine.data('myRequests', () => ({
    items: null, // null while loading (the page shows skeleton rows)
    q: '',
    page: 1,
    pageCount: 1, // not `pages`: that is the nav (shell) and this component sits inside it
    total: 0,
    busy: false,
    err: '',
    seq: 0, // the newest request wins: a slow answer to an old search is dropped
    timer: 0,

    init() {
        comeBack(this, ['q', 'page']);
        this.load();
    },

    async load() {
        const seq = ++this.seq;
        this.busy = true;
        this.err = '';
        for await (const r of read(`/api/my/requests?${new URLSearchParams({ page: this.page, q: this.q.trim() })}`)) {
            if (seq !== this.seq || !r) return;
            this.busy = false;
            if (!r.ok) {
                this.err = 'Could not load your requests. Reload the page.';
                this.items ??= [];
                return;
            }
            ({ items: this.items, page: this.page, pages: this.pageCount, total: this.total } = r.data);
        }
    },

    // a new search starts again at page 1
    search() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => {
            this.page = 1;
            this.load();
        }, 250);
    },

    go(n) {
        this.page = n;
        this.load();
    },

    get foot() {
        if (!this.items) return 'Loading';
        const from = (this.page - 1) * 10 + 1;
        return this.pageCount > 1 ? `Showing ${from}–${from + this.items.length - 1} of ${this.total}` : `Showing ${this.items.length} of ${this.total}`;
    },

    // "Today", "1 day ago", "3 days ago" (24 hour days, as the prototype counts them)
    age(iso) {
        if (!iso) return '';
        const d = Math.floor((Date.now() - new Date(iso)) / DAY);
        return d < 1 ? 'Today' : d === 1 ? '1 day ago' : `${d} days ago`;
    },
}));
