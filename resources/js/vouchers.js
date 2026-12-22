import Alpine from 'alpinejs';
import { call, say } from './http.js';

/*
 * The staff Vouchers list (slice 26a). The Blade page carries no data; this reads GET /api/vouchers (10 a page; ?q=, ?status=,
 * ?sort=, ?dir= and ?page= are answered by the server). Loaded before shell.js (see the @push in vouchers.blade.php): components
 * must exist before Alpine starts. Follows the prototype's vouchDesk(); the pickers and By customer wait for 26b.
 * Resend email is the route of slice 18b: it queues, the server mails within a minute.
 */
// [sort key, label, class, sortable]. The class is how the CSS finds a column (th:nth-child would count the <template>).
const COLS = [['code', 'Voucher', '', 1], ['name', 'Customer', 'cu', 1], ['order', 'Order', 'or', 1], ['issued', 'Issued', 'is', 1], ['status', 'Status', 'stc', 0], ['amount', 'Amount', 'num', 1]];
// [status key sent to the server, label, key in `counts`]
const CARDS = [['', 'All issued', 'all'], ['ready', 'Ready to use', 'ready'], ['used', 'Used', 'used']];

Alpine.data('voucherList', () => ({
    cols: COLS,
    cards: CARDS,
    vouchers: null, // null while loading (the page shows skeleton rows)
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
        this.load();
    },

    destroy() {
        clearTimeout(this.timer);
        clearTimeout(this.msgTimer);
        clearTimeout(this.copyTimer);
        this.seq++; // an answer that lands after leaving the page is dropped
    },

    async load() {
        const seq = ++this.seq;
        this.busy = true;
        this.err = '';
        const p = new URLSearchParams({ page: this.page, q: this.q.trim(), status: this.status, sort: this.sort, dir: this.dir });
        const r = await call('GET', `/api/vouchers?${p}`);
        if (seq !== this.seq || !r) return;
        this.busy = false;
        if (!r.ok) {
            this.err = 'Could not load the vouchers. Reload the page.';
            this.vouchers ??= [];
            return;
        }
        ({ vouchers: this.vouchers, page: this.page, pages: this.pageCount, total: this.total, counts: this.counts } = r.data);
    },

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

    say(text) {
        this.msg = text;
        clearTimeout(this.msgTimer);
        this.msgTimer = setTimeout(() => (this.msg = ''), 4000);
    },

    get foot() {
        if (!this.vouchers) return 'Loading';
        const n = this.vouchers.length;
        const from = n ? (this.page - 1) * 10 + 1 : 0;
        return n ? `Showing ${from}–${from + n - 1} of ${this.num(this.total)}` : 'Showing 0';
    },

    num: (n) => (n === null || n === undefined ? '' : Number(n).toLocaleString('en-US')),

    plural: (n) => `${Number(n).toLocaleString('en-US')} voucher${n === 1 ? '' : 's'}`,

    // money is a 2-decimal string from the server, shown as pesos
    peso: (v) => '₱' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }),

    day: (iso) => new Intl.DateTimeFormat('en-PH', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Manila' }).format(new Date(iso)),

    // "21 Dec" for the ticket's stub
    short: (iso) => new Intl.DateTimeFormat('en-PH', { day: 'numeric', month: 'short', timeZone: 'Asia/Manila' }).format(new Date(iso)),
}));
