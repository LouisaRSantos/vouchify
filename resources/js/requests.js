import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { read } from './http.js';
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
// the pieces and price match BOS, whatever the stage (it overlaps the others); the Home has it in its select
const AUTO = ['auto', 'Auto validated', 'auto'];
// approved, but its voucher could not be made (or not yet): a choice only while there are some (QA-18)
const STUCK = ['stuck', 'No voucher', 'stuck'];
// [sort key, label, right-aligned]
const COLS = [['name', 'Request'], ['issue', 'Issue'], ['t', 'Filed'], ['amt', 'Amount', 1], ['stage', 'Status']];

Alpine.data('reqs', () => ({
    cols: COLS,
    home: false, // the Staff Home (data-home="1"): the list opens on Needs you and a chip row sits above it
    own: '', // the stage this person acts on alone (the Home leaves its chip out)
    next: undefined, // the Home's Up next card: undefined while loading, null when nothing waits (GET /api/staff/home)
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
        this.home = this.$el.dataset.home === '1';
        if (this.home) {
            this.stage = 'me'; // someone who can act lands on what needs them (corrected after the first answer when they cannot)
        } else {
            // the Dashboard links here with ?stage= (a chip it knows); anything else is ignored
            const s = new URLSearchParams(location.search).get('stage');
            if (s === 'me' || s === 'stuck' || OPTIONS.some((o) => o[0] === s) || CHIPS.some((c) => c[0] === s)) this.stage = s;
        }
        comeBack(this, ['q', 'stage', 'sort', 'dir', 'page']);
        this.load();
        if (this.home) this.loadNext();
        startPulse();
    },

    // The Up next card. Not part of load(): a search, a chip or a page of the list does not change it. A failed call leaves
    // the card as it was (the list shows its own error).
    async loadNext() {
        for await (const r of read('/api/staff/home')) {
            if (r?.ok) this.next = r.data.next;
            else this.next ??= null;
        }
    },

    // opens the request: a popup with the sidebar layout, else its page (as a row of the list does)
    openNext() {
        const id = this.next.id;
        dispatchEvent(this.side ? new CustomEvent('rq-open', { detail: id }) : new CustomEvent('go', { detail: `/requests/${id}` }));
    },

    get stuck() {
        return this.counts?.stuck || this.stage === 'stuck' ? [STUCK] : [];
    },

    get chips() {
        return [CHIPS[0], ...this.stuck, ...CHIPS.slice(1), ...(this.home ? [] : [AUTO])]; // No voucher beside All: on a phone the chips after it are off the screen
    },

    // the select's choices; "Needs you" first, but only for someone who can act
    get options() {
        return [...(this.counts?.me == null ? [] : [['me', 'Needs you']]), ...OPTIONS, ...this.stuck];
    },

    // the Home's chip row (prototype staff()): Needs you, All, then the stages except the one this role acts on alone
    get tabs() {
        const c = this.counts;
        return [...(c?.me == null ? [] : [['me', 'Needs you', 'me']]), ...this.chips.filter((x) => x[0] !== this.own)];
    },

    // the Home's heading: what waits for you, or (a person who cannot act) how many are in progress
    get heading() {
        const c = this.counts;
        if (!c) return ' ';
        const n = c.me ?? c.review + c.logistics + c.returned;
        const word = n === 1 ? 'request' : 'requests';
        return c.me == null ? `${n} ${word} in progress` : n ? `${n} ${word} waiting for you` : 'You’re all caught up';
    },

    async load() {
        const seq = ++this.seq;
        this.busy = true;
        this.err = '';
        const p = new URLSearchParams({ page: this.page, q: this.q.trim(), stage: this.stage, sort: this.sort, dir: this.dir });
        for await (const r of read(`/api/requests?${p}`)) {
            if (seq !== this.seq || !r) return;
            this.busy = false;
            if (!r.ok) {
                this.err = 'Could not load the requests. Reload the page.';
                this.items ??= [];
                return;
            }
            ({ items: this.items, counts: this.counts, page: this.page, pages: this.pageCount, total: this.total, own: this.own } = r.data);
            // someone who cannot act has no Needs you: the server listed everything, so the chip just goes to All
            if (this.stage === 'me' && this.counts.me == null) this.stage = '';
            // the phone's Home tab shows the same number (the shell's /api/me gave it at page load)
            if (this.home && this.me?.counts && this.counts.me != null) this.me.counts.home = this.counts.me;
        }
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
