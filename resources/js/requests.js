import Alpine from 'alpinejs';
import { call } from './http.js';

/*
 * The Requests list. The Blade page carries no data; this reads GET /api/requests (25 at a time, ?q= searches).
 * Loaded before shell.js (see the @push in requests.blade.php): components must exist before Alpine starts.
 */
const chips = { filed: 'review', returned: 'returned', endorsed: 'logistics', approved: 'logistics', issued: 'issued', rejected: 'closed', covered: 'closed' };
const day = new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });

Alpine.data('reqs', () => ({
    items: null, // null while loading (the page shows skeleton rows)
    q: '',
    next: null, // the next page number, or null on the last page
    busy: false,
    err: '',
    seq: 0, // the newest request wins: a slow answer to an old search is dropped
    timer: 0,

    init() {
        this.load();
    },

    async load(more = false) {
        const seq = ++this.seq;
        this.busy = true;
        this.err = '';
        const r = await call('GET', `/api/requests?page=${more ? this.next : 1}&q=${encodeURIComponent(this.q.trim())}`);
        if (seq !== this.seq || !r) return;
        this.busy = false;
        if (!r.ok) {
            this.err = 'Could not load the requests. Reload the page.';
            this.items ??= [];
            return;
        }
        this.items = more ? [...this.items, ...r.data.items] : r.data.items;
        this.next = r.data.next;
    },

    search() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.load(), 250);
    },

    // the whole row opens the request; the name inside it is a real link for the keyboard and for open-in-new-tab
    open(e, id) {
        if (!e.target.closest('a')) location.assign(`/requests/${id}`);
    },

    chip: (stage) => 's-' + (chips[stage] ?? 'review'),

    when: (iso) => (iso ? day.format(new Date(iso)) : ''),
}));
