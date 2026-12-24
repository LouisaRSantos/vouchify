import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { call, read, say } from './http.js';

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
    codes: '', // the filter: '' (all), 'unconfirmed' or 'none' (BOS codes, slice 15c)
    counts: { unconfirmed: null, nocode: null },
    cur: null, // the customer whose codes are open in the drawer
    list: null, // their codes (null while loading)
    form: { code: '', branch: '' },
    flash: null,
    changed: false,
    msg: '',
    synced: null,
    busy: false,
    err: '',
    seq: 0, // the newest request wins: a slow answer to an old search is dropped
    timer: 0,

    init() {
        comeBack(this, ['q', 'sort', 'dir', 'page', 'codes']);
        this.load();
    },

    async load() {
        const seq = ++this.seq;
        this.busy = true;
        this.err = '';
        const p = new URLSearchParams({ page: this.page, q: this.q.trim(), sort: this.sort, dir: this.dir, codes: this.codes });
        for await (const r of read(`/api/customers?${p}`)) {
            if (seq !== this.seq || !r) return;
            this.busy = false;
            if (!r.ok) {
                this.err = 'Could not load the customers. Reload the page.';
                this.items ??= [];
                return;
            }
            ({ items: this.items, page: this.page, pages: this.pageCount, total: this.total, all: this.all, synced: this.synced } = r.data);
            this.counts = { unconfirmed: r.data.unconfirmed, nocode: r.data.nocode };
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

    get chips() {
        return [['', 'All', this.all || null], ['unconfirmed', 'Not confirmed', this.counts.unconfirmed], ['none', 'No code', this.counts.nocode]];
    },

    pick(key) {
        this.codes = key;
        this.restart();
    },

    // the BOS codes chip on a row
    label: (c) => (!c.codes ? 'No code' : c.unconfirmed ? `${c.unconfirmed} not confirmed` : c.codes === 1 ? '1 code' : `${c.codes} codes`),
    chip: (c) => (!c.codes ? 's-closed' : c.unconfirmed ? 's-review' : 's-issued'),

    async open(c) {
        this.cur = c;
        this.list = null;
        this.form = { code: '', branch: '' };
        this.err = '';
        this.changed = false;
        this.$refs.drawer.showModal();
        const r = await call('GET', `/api/customers/${c.id}/codes`);
        if (!r) return;
        if (r.ok) this.list = r.data.items;
        else this.fail(r);
    },

    // keep the row's chip right at once; the filter counts reload when the drawer closes
    sync() {
        this.cur.codes = this.list.length;
        this.cur.unconfirmed = this.list.filter((k) => !k.confirmed_at).length;
        this.changed = true;
    },

    closed() {
        if (this.changed) this.load();
        this.cur = this.list = null;
    },

    async add() {
        const code = this.form.code.trim();
        if (!code) return;
        this.busy = true;
        this.err = '';
        const r = await call('POST', `/api/customers/${this.cur.id}/codes`, { bos_cust_no: code, branch_name: this.form.branch.trim() || null });
        this.busy = false;
        if (!r) return;
        if (!r.ok) return this.fail(r);
        this.list = [...this.list, r.data.item].sort((a, b) => a.code.localeCompare(b.code));
        this.form = { code: '', branch: '' };
        this.sync();
        this.mark(r.data.item.id);
        this.$refs.code.focus();
    },

    async confirm(k) {
        const on = !k.confirmed_at;
        this.busy = true;
        const r = await call('PATCH', `/api/customers/${this.cur.id}/codes/${k.id}`, { confirmed: on });
        this.busy = false;
        if (!r) return;
        if (!r.ok) return this.fail(r);
        k.confirmed_at = on ? new Date().toISOString() : null;
        this.sync();
        this.mark(k.id);
        this.say(on ? 'Code confirmed' : 'Code unconfirmed');
    },

    // the first click asks, the second removes
    async remove(k) {
        if (!k.ask) return (k.ask = true);
        this.busy = true;
        const r = await call('DELETE', `/api/customers/${this.cur.id}/codes/${k.id}`);
        this.busy = false;
        if (!r) return;
        if (!r.ok) return this.fail(r);
        this.list = this.list.filter((x) => x.id !== k.id);
        this.sync();
        this.say('Code removed');
    },

    fail(r) {
        this.err = say(r);
    },

    mark(id) {
        this.flash = id;
        setTimeout(() => (this.flash = null), 1600);
    },

    say(text) {
        this.msg = text;
        clearTimeout(this.msgTimer);
        this.msgTimer = setTimeout(() => (this.msg = ''), 3000);
    },

    day: (iso) => new Intl.DateTimeFormat('en-PH', { day: 'numeric', month: 'short', timeZone: 'Asia/Manila' }).format(new Date(iso)),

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
