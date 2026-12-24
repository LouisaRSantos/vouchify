import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { call, read } from './http.js';
import { PERSON } from './roleicons.js';

/*
 * The Audit logs list (slice 23a, read only). The Blade page carries no data; this reads GET /api/logs (?q=, ?who=, ?period=, ?kind=
 * and ?per= are answered by the server) and GET /api/logs/people for the Who list. Loaded before shell.js (see the @push in
 * logs.blade.php): components must exist before Alpine starts. Follows the prototype-v2 auditPage(). No live polling.
 */
const STEP = 50; // "Show 50 more"
const KINDS = { requests: 'Request', vouchers: 'Voucher', users: 'Users', roles: 'Roles', settings: 'Settings', system: 'System' };
// 24x24 stroked icons, the nav's own for the kinds that have a page; `system` is the sync arrows
const ICON = {
    requests: 'M7 3.500h7l5 5V18.500a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-13a2 2 0 0 1 2-2zM14 3.500v5h5M9 13h6M9 16.500h4',
    vouchers: 'M4.500 6.500h15A1.500 1.500 0 0 1 21 8v1.800a2.250 2.250 0 0 0 0 4.400V16a1.500 1.500 0 0 1-1.500 1.500h-15A1.500 1.500 0 0 1 3 16v-1.800a2.250 2.250 0 0 0 0-4.400V8a1.500 1.500 0 0 1 1.500-1.500zM14.500 7v1.500M14.500 11v2M14.500 15.500V17',
    users: 'M9 11a3.500 3.500 0 1 0-.01 0M2.500 20c0-4 3-6 6.500-6s6.500 2 6.500 6M16 4.500a3.500 3.500 0 0 1 0 6.500M18 14c2.500.700 3.500 3 3.500 6',
    roles: 'M12 3l7.500 3v5.500c0 4.700-3.200 8.300-7.500 9.700-4.300-1.400-7.500-5-7.500-9.700V6zM9 12l2.200 2.200L15.500 10',
    settings: 'M4 7h9M17 7h3M4 17h3M11 17h9M15 4.500v5M9 14.500v5',
    system: 'M20 11a8 8 0 0 0-14.500-3.500L4 9M4 4.500V9h4.500M4 13a8 8 0 0 0 14.500 3.500L20 15M20 19.500V15h-4.500',
};
const MANILA = { timeZone: 'Asia/Manila' };
// the calendar day in Manila, as "2026-12-22": what "Today" and "Yesterday" are measured against
const ymd = (d) => new Intl.DateTimeFormat('en-CA', MANILA).format(d);

Alpine.data('auditLog', () => ({
    KINDS,
    ICON,
    PERSON,
    rows: null, // null while loading (the page shows skeleton rows)
    q: '',
    who: '',
    period: '30',
    kind: '',
    per: STEP,
    more: false,
    total: 0,
    counts: null,
    totals: null,
    people: [],
    cur: null, // the entry open in the drawer
    busy: false,
    err: '',
    seq: 0, // the newest request wins: a slow answer to an old search is dropped
    timer: 0,

    init() {
        comeBack(this, ['q', 'who', 'period', 'kind', 'per']);
        if (this.who) this.loadPeople(); // its name is in that list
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
        const p = new URLSearchParams({ q: this.q.trim(), who: this.who, period: this.period, kind: this.kind, per: this.per });
        for await (const r of read(`/api/logs?${p}`)) {
            if (seq !== this.seq || !r) return;
            this.busy = false;
            if (!r.ok) {
                this.err = 'Could not load the audit logs. Reload the page.';
                this.rows ??= [];
                return;
            }
            ({ rows: this.rows, more: this.more, total: this.total, counts: this.counts, totals: this.totals } = r.data);
        }
    },

    // the people for the Who list: asked once, when the list is first focused
    async loadPeople() {
        const r = await call('GET', '/api/logs/people');
        if (r?.ok) this.people = r.data.people;
    },

    // a new search or filter starts again with the first 50
    search() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.restart(), 250);
    },

    restart() {
        this.per = STEP;
        this.load();
    },

    pick(key) {
        this.kind = key;
        this.restart();
    },

    showMore() {
        this.per += STEP;
        this.load();
    },

    get chips() {
        return [['', 'All', this.counts ? Object.values(this.counts).reduce((a, n) => a + n, 0) : null], ...Object.entries(KINDS).map(([k, l]) => [k, l, this.counts?.[k] ?? null])];
    },

    get foot() {
        if (!this.rows) return 'Loading';
        return `Showing ${this.rows.length} of ${this.num(this.total)} entries.`;
    },

    open(e) {
        this.cur = e;
        this.$refs.drawer.showModal();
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

    whoName: (e) => e.who.name ?? (e.who.type === 'system' ? 'System' : 'Someone not signed in'),
    whoRole: (e) => (e.who.type === 'person' ? (e.who.role ?? '') : e.who.type === 'system' ? 'System' : 'Not signed in'),

    // the second line of a row: a request event's note, else the first detail ("key: value")
    blurb: (e) => e.note || (e.changes.length ? `${e.changes[0][0]}: ${e.changes[0][1]} → ${e.changes[0][2]}` : e.details[0] ? `${e.details[0][0]}: ${e.details[0][1]}` : ''),

    // "auto_approve_limit" reads as words; a permission code ("requests.approve") stays as it is written
    label: (k) => (k.includes('.') ? k : k.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase())),

    num: (n) => (n === null || n === undefined ? '' : Number(n).toLocaleString('en-US')),

    initials: (name) => (name ?? '?').split(/\s+/).filter(Boolean).filter((_, i, a) => i === 0 || i === a.length - 1).map((w) => w[0]).join('').toUpperCase(),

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
