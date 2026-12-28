import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { call, read, say } from './http.js';
import { day, manila, peso } from './rows.js';

/*
 * The staff Vouchers page (slices 26a and 26b). The Blade page carries no data; this reads GET /api/vouchers (10 a page; ?q=, ?status=,
 * ?customers=, ?days=, ?view=customers, ?sort=, ?dir= and ?page= are answered by the server). Loaded before shell.js (see the @push in
 * vouchers.blade.php): components must exist before Alpine starts. Follows the prototype's vouchDesk(): the List, and By customer where
 * a group opens to its vouchers, as rows or cards (GET /api/vouchers?customers=ID&per=50). The Customer picker reads GET /api/vouchers/customers.
 * Resend email is the route of slice 18b: it queues, the server mails within a minute. "Needs a look" (docs/design.md, Vouchers): a fourth card and a
 * banner when a Ready voucher is at or above the flag amount; an admin marks one as checked (POST /api/vouchers/{id}/check).
 */
// [sort key, label, class, sortable]. The class is how the CSS finds a column (th:nth-child would count the <template>).
const COLS = [['code', 'Voucher', '', 1], ['name', 'Customer', 'cu', 1], ['order', 'Order', 'or', 1], ['issued', 'Issued', 'is', 1], ['status', 'Status', 'stc', 0], ['amount', 'Amount', 'num', 1]];
// [status key sent to the server, label, key in `counts`]
const CARDS = [['', 'All issued', 'all'], ['ready', 'Ready to use', 'ready'], ['used', 'Used', 'used']];
const FLAG = ['flag', 'Needs a look', 'flag'];
const SHOW = 'vouchify-voucher-show'; // this device's pick of rows or cards
const DAYS = [[0, 'Any time'], [7, 'Last 7 days'], [30, 'Last 30 days'], [90, 'Last 90 days']];

Alpine.data('voucherList', () => ({
    cols: COLS,
    flagFrom: '0', // the flag amount, from the server
    can: { check: false, limit: false },
    marking: false,
    dayChoices: DAYS,
    view: 'list', // 'list' or 'who' (By customer)
    show: 'rows', // an opened group's vouchers: 'rows' or 'cards'
    vouchers: null, // null while loading (the page shows skeleton rows)
    groups: null, // By customer: one row per customer
    openG: {}, // the opened groups: customer id -> null while loading, then { items, total, counts }
    customers: [], // the picked customers: { id, name, usable }
    days: 0, // 0 is any time, else 7, 30 or 90
    pickList: null, // the Customer picker's answer (null while loading)
    pq: '',
    counts: null,
    q: '',
    status: '',
    sort: '', // '' is the server's start: Ready first, newest first
    dir: 'desc',
    page: 1,
    pageCount: 1, // not `pages`: that is the nav (shell) and this component sits inside it
    total: 0,
    cur: null, // the voucher open in the drawer
    copied: false,
    sending: false,
    drawerErr: '',
    msg: '',
    busy: false,
    err: '',
    seq: 0, // the newest request wins: a slow answer to an old search is dropped
    timer: 0,

    init() {
        try {
            if (localStorage.getItem(SHOW) === 'cards') this.show = 'cards';
        } catch {
            // storage is blocked: rows
        }
        comeBack(this, ['q', 'sort', 'dir', 'page', 'view', 'status', 'days', 'customers']);
        this.load();
    },

    destroy() {
        clearTimeout(this.timer);
        clearTimeout(this.pickTimer);
        clearTimeout(this.msgTimer);
        clearTimeout(this.copyTimer);
        this.seq++; // an answer that lands after leaving the page is dropped
    },

    async load() {
        const seq = ++this.seq;
        this.busy = true;
        this.err = '';
        for await (const r of read(`/api/vouchers?${this.params()}`)) {
            if (seq !== this.seq || !r) return;
            this.busy = false;
            if (!r.ok) {
                this.err = 'Could not load the vouchers. Reload the page.';
                this.vouchers ??= [];
                this.groups ??= [];
                return;
            }
            ({ page: this.page, pages: this.pageCount, total: this.total, counts: this.counts, can: this.can } = r.data);
            this.flagFrom = r.data.flag_from;
            if (this.view === 'who') {
                this.groups = r.data.groups;
                this.openG = {}; // the tickets of an opened group belong to the old filters
            } else {
                this.vouchers = r.data.vouchers;
                this.cur = this.vouchers.find((v) => v.id === this.cur?.id) ?? this.cur; // the open drawer shows the fresh one too
            }
        }
    },

    // the filters every read carries: the list, the groups and an opened group's tickets
    filterParams() {
        const p = { q: this.q.trim(), status: this.status, days: this.days };
        if (this.customers.length) p.customers = this.customers.map((c) => c.id).join(',');
        return p;
    },

    params() {
        const p = { ...this.filterParams(), page: this.page, sort: this.sort, dir: this.dir };
        if (this.view === 'who') p.view = 'customers';
        return new URLSearchParams(p);
    },

    // the card for flagged vouchers shows while there are some (or while it is the one on, so it can be left)
    get cards() {
        return this.counts?.flag.n || this.status === 'flag' ? [...CARDS, FLAG] : CARDS;
    },

    get filtered() {
        return !!(this.q.trim() || this.status || this.days || this.customers.length);
    },

    get chipList() {
        const out = this.customers.map((c) => ({ key: 'c' + c.id, text: c.name, drop: () => this.toggle(c) }));
        if (this.days) out.push({ key: 'd', text: 'Issued: ' + this.dayLabel(this.days).toLowerCase(), drop: () => this.setDays(0) });
        if (this.q.trim()) out.push({ key: 'q', text: '“' + this.q.trim() + '”', drop: () => { this.q = ''; this.restart(); } });
        return out;
    },

    // "Clear all" on the chips keeps the status card; the empty state's link starts over
    clearFilters(all = false) {
        this.customers = [];
        this.days = 0;
        this.q = '';
        if (all) this.status = '';
        this.restart();
    },

    setView(v) {
        if (this.view === v) return;
        this.view = v;
        this.vouchers = null;
        this.groups = null;
        this.restart();
    },

    setShow(v) {
        this.show = v;
        try {
            localStorage.setItem(SHOW, v);
        } catch {
            // storage is blocked: it holds until the page is left
        }
    },

    // opening a group reads that customer's vouchers under the same filters (the newest 50)
    async toggleGroup(g) {
        if (g.id in this.openG) {
            const { [g.id]: _gone, ...rest } = this.openG;
            this.openG = rest;
            return;
        }
        this.openG = { ...this.openG, [g.id]: null };
        const seq = this.seq;
        const p = new URLSearchParams({ ...this.filterParams(), customers: g.id, per: 50 });
        const r = await call('GET', `/api/vouchers?${p}`);
        if (!r || seq !== this.seq || !(g.id in this.openG)) return; // the filters changed, or the group was closed
        this.openG = { ...this.openG, [g.id]: r.ok ? { items: r.data.vouchers, total: r.data.total, counts: r.data.counts } : { items: [], total: 0 } };
    },

    // the pickers
    openPick(k) {
        if (k === 'c') {
            this.$refs.pickC.showModal();
            this.loadPick();
        } else {
            this.$refs.pickD.showModal();
        }
    },

    async loadPick() {
        const r = await call('GET', `/api/vouchers/customers?${new URLSearchParams({ q: this.pq.trim() })}`);
        if (!r) return;
        this.pickList = r.ok ? r.data.customers : [];
    },

    searchPick() {
        clearTimeout(this.pickTimer);
        this.pickTimer = setTimeout(() => this.loadPick(), 250);
    },

    // the picked customers first (they stay while you search for more), then the matches
    get pickRows() {
        return [...this.customers, ...(this.pickList ?? []).filter((c) => !this.picked(c.id))];
    },

    picked(id) {
        return this.customers.some((c) => c.id === id);
    },

    toggle(c) {
        this.customers = this.picked(c.id) ? this.customers.filter((x) => x.id !== c.id) : [...this.customers, { id: c.id, name: c.name, usable: c.usable }];
        this.restart();
    },

    clearCustomers() {
        this.customers = [];
        this.restart();
    },

    setDays(d) {
        this.days = d;
        this.$refs.pickD.close();
        this.restart();
    },

    dayLabel: (d) => DAYS.find((x) => x[0] === d)?.[1] ?? '',

    ini: (name) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase(),

    // the bar under a group: what is still usable, out of everything issued to that customer
    share: (g) => (Number(g.total) > 0 ? Math.round((Number(g.usable) / Number(g.total)) * 100) : 0),

    // a new search, status or sort starts again at page 1
    search() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.restart(), 250);
    },

    restart() {
        this.page = 1;
        this.load();
    },

    pick(key) {
        this.status = key;
        this.restart();
    },

    sortBy(key) {
        this.dir = this.sort === key ? (this.dir === 'asc' ? 'desc' : 'asc') : key === 'amount' || key === 'issued' ? 'desc' : 'asc';
        this.sort = key;
        this.restart();
    },

    go(n) {
        this.page = n;
        this.load();
    },

    open(v) {
        this.cur = v;
        this.copied = false;
        this.drawerErr = '';
        this.$refs.drawer.showModal();
    },

    async copy() {
        try {
            await navigator.clipboard.writeText(this.cur.code);
            this.copied = true;
            clearTimeout(this.copyTimer);
            this.copyTimer = setTimeout(() => (this.copied = false), 2000);
        } catch {
            this.drawerErr = 'Could not copy. Select the code and copy it by hand.';
        }
    },

    // the route of slice 18b: it writes an event and the mail job sends within a minute
    async resend() {
        if (this.sending) return;
        this.sending = true;
        this.drawerErr = '';
        const v = this.cur;
        const r = await call('POST', `/api/requests/${v.request}/resend`);
        this.sending = false;
        if (!r) return;
        if (!r.ok) {
            this.drawerErr = say(r);
            return;
        }
        v.resend = false; // one is on its way: the button goes until the list is read again
        this.say('Queued. The email goes out within a minute.');
    },

    // an admin has looked at a flagged voucher: it stops counting (the voucher itself is not changed)
    async markChecked(v) {
        if (this.marking) return;
        this.marking = true;
        this.drawerErr = '';
        const r = await call('POST', `/api/vouchers/${v.id}/check`);
        this.marking = false;
        if (!r) return;
        if (!r.ok) {
            this.drawerErr = say(r);
            this.say(this.drawerErr);
            this.load(); // it was marked already, or the limit moved: show how it stands
            return;
        }
        this.say('Marked as checked.');
        Object.assign(v, { flag: false, looked: { by: r.data.by, at: r.data.at } }); // By customer: the opened groups are not read again, so the voucher is changed here and they stay open
        const [was, seq] = [this.openG, this.seq];
        await this.load();
        if (this.view === 'who' && this.seq === seq + 1) this.openG = was;
    },

    say(text) {
        this.msg = text;
        clearTimeout(this.msgTimer);
        this.msgTimer = setTimeout(() => (this.msg = ''), 4000);
    },

    get foot() {
        const rows = this.view === 'who' ? this.groups : this.vouchers;
        if (!rows) return 'Loading';
        const n = rows.length;
        const from = n ? (this.page - 1) * 10 + 1 : 0;
        const noun = this.view === 'who' ? ' customers' : '';
        return n ? `Showing ${from}–${from + n - 1} of ${this.num(this.total)}${noun}` : 'Showing 0';
    },

    num: (n) => (n === null || n === undefined ? '' : Number(n).toLocaleString('en-US')),

    plural: (n) => `${Number(n).toLocaleString('en-US')} voucher${n === 1 ? '' : 's'}`,

    // "#1007, Dec 21, 2026": the order, the date, or both; '' for a voucher that is not used
    usedOn: (v) => (v.used ? [v.order, v.used_at && day(v.used_at)].filter(Boolean).join(', ') : ''),

    // money is a 2-decimal string from the server, shown as pesos
    peso,

    day,

    // "Dec 21" for the ticket's stub
    short: manila({ day: 'numeric', month: 'short' }),
}));
