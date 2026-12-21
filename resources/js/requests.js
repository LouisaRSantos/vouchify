import Alpine from 'alpinejs';
import { call } from './http.js';
import { startPulse } from './pulse.js';

/*
 * The Requests list. The Blade page carries no data; this reads GET /api/requests (10 a page; ?q=, ?stage=, ?sort=,
 * ?dir= and ?page= are all answered by the server). Loaded before shell.js (see the @push in requests.blade.php):
 * components must exist before Alpine starts. Follows the prototype's reqList() / reqRow().
 */
const chips = { filed: 'review', returned: 'returned', endorsed: 'logistics', approved: 'logistics', issued: 'issued', used: 'used', rejected: 'closed', covered: 'closed' };
const DAY = 864e5;
// the Logistics tab's column: [label, chip colour]
const DECISIONS = { pending: ['Pending', 's-logistics'], approved: ['Approved', 's-issued'], sent_back: ['Sent back', 's-returned'] };

// [filter, label on the chip, key in the counts]
const CHIPS = [['', 'All', 'all'], ['review', 'To verify', 'review'], ['logistics', 'Logistics', 'logistics'], ['returned', 'Returned', 'returned'], ['issued', 'Ready', 'issued'], ['used', 'Used', 'used']];
// the select the top-bar layout gets: the stages in full, then auto-validated (the prototype's STAGE and SRC)
const OPTIONS = [['review', 'With account specialist'], ['returned', 'Returned to customer'], ['logistics', 'With Logistics'], ['issued', 'Voucher ready'], ['used', 'Voucher used'], ['closed', 'Closed'], ['auto', 'Auto validated']];
// [sort key, label, right-aligned]
const COLS = [['name', 'Request'], ['issue', 'Issue'], ['t', 'Filed'], ['amt', 'Amount', 1], ['stage', 'Status']];

Alpine.data('reqs', () => ({
    chips: CHIPS,
    options: OPTIONS,
    cols: COLS,
    items: null, // null while loading (the page shows skeleton rows)
    counts: null,
    q: '',
    stage: '',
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
        // the Dashboard links here with ?stage= (a chip it knows); anything else is ignored
        const s = new URLSearchParams(location.search).get('stage');
        if (OPTIONS.some((o) => o[0] === s) || CHIPS.some((c) => c[0] === s)) this.stage = s;
        this.load();
        startPulse();
    },

    async load() {
        const seq = ++this.seq;
        this.busy = true;
        this.err = '';
        const p = new URLSearchParams({ page: this.page, q: this.q.trim(), stage: this.stage, sort: this.sort, dir: this.dir });
        const r = await call('GET', `/api/requests?${p}`);
        if (seq !== this.seq || !r) return;
        this.busy = false;
        if (!r.ok) {
            this.err = 'Could not load the requests. Reload the page.';
            this.items ??= [];
            return;
        }
        ({ items: this.items, counts: this.counts, page: this.page, pages: this.pageCount, total: this.total } = r.data);
    },

    // a new search, stage or sort starts again at page 1
    search() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.restart(), 250);
    },

    restart() {
        this.page = 1;
        this.load();
    },

    pick(stage) {
        this.stage = stage;
        this.restart();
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
        const from = (this.page - 1) * 10 + 1;
        return this.pageCount > 1 ? `Showing ${from}–${from + n - 1} of ${this.total}` : `Showing ${n} of ${this.counts?.all ?? n}`;
    },

    // The whole row opens the request; the name inside it is a real link for the keyboard and for open-in-new-tab.
    // With the sidebar layout (the prototype's admin) it opens as a popup (request.js); Ctrl, Cmd, Shift or a middle click
    // still goes to the page.
    open(e, id) {
        if (e.target.closest('a') && (e.ctrlKey || e.metaKey || e.shiftKey || e.button)) return;
        if (!this.side) {
            if (!e.target.closest('a')) dispatchEvent(new CustomEvent('go', { detail: `/requests/${id}` }));
            return;
        }
        e.preventDefault();
        dispatchEvent(new CustomEvent('rq-open', { detail: id }));
    },

    decision: (d) => DECISIONS[d]?.[0] ?? '',
    decisionChip: (d) => DECISIONS[d]?.[1] ?? '',

    chip: (stage) => 's-' + (chips[stage] ?? 'review'),

    initials: (name) => name.split(/\s+/).filter(Boolean).filter((_, i, a) => i === 0 || i === a.length - 1).map((w) => w[0]).join('').toUpperCase(),

    // "Today", "1 day ago", "3 days ago" (24 hour days, as the prototype counts them)
    age(iso) {
        if (!iso) return '';
        const d = Math.floor((Date.now() - new Date(iso)) / DAY);
        return d < 1 ? 'Today' : d === 1 ? '1 day ago' : `${d} days ago`;
    },

    // DECIMAL arrives as a string like "99.00": the comma goes in by hand, so no number type touches the money
    peso: (s) => '₱' + String(s).replace(/\B(?=(\d{3})+(?!\d))(?<!\.\d*)/g, ','),
}));
