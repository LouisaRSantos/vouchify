import Alpine from 'alpinejs';
import { call } from './http.js';

/*
 * The customer's Vouchers (slice 32a). The Blade page carries no data; this reads GET /api/my/vouchers (the newest 50 ready and 20 used,
 * "Show 50 more" asks the server for a longer list; ?q= is answered by the server over every voucher). Loaded before shell.js (see the
 * @push in my-vouchers.blade.php): components must exist before Alpine starts. No live polling: the customer bell is slice 35.
 */
Alpine.data('myVouchers', () => ({
    data: null, // null while loading (the page shows skeleton tickets)
    q: '',
    ready: 50, // how many ready tickets to ask for
    used: 20,
    busy: false,
    err: '',
    msg: '',
    copied: '',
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
        const r = await call('GET', `/api/my/vouchers?${new URLSearchParams({ q: this.q.trim(), ready: this.ready, used: this.used })}`);
        if (seq !== this.seq || !r) return;
        this.busy = false;
        if (!r.ok) {
            this.err = 'Could not load your vouchers. Reload the page.';
            return;
        }
        this.data = r.data;
    },

    // a new search starts from the first 50 and 20 again
    search() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => {
            this.ready = 50;
            this.used = 20;
            this.load();
        }, 250);
    },

    more(part) {
        part === 'ready' ? (this.ready += 50) : (this.used += 20);
        this.load();
    },

    get empty() {
        return !!this.data && !this.data.counts.ready.n && !this.data.counts.used.n;
    },

    // how much of what was issued is still usable
    get share() {
        const c = this.data?.counts;
        return c && Number(c.issued) ? (Number(c.ready.amt) / Number(c.issued)) * 100 : 0;
    },

    async copy(code) {
        try {
            await navigator.clipboard.writeText(code);
            this.say(`${code} copied`);
            this.copied = code;
            clearTimeout(this.copyTimer);
            this.copyTimer = setTimeout(() => (this.copied = ''), 1800);
        } catch {
            this.say(`Copy this code: ${code}`);
        }
    },

    say(text) {
        this.msg = text;
        clearTimeout(this.msgTimer);
        this.msgTimer = setTimeout(() => (this.msg = ''), 3000);
    },

    // "5 pcs, returned breakages"
    detail: (v) => (v.pcs ? `${v.pcs} ${v.pcs === 1 ? 'pc' : 'pcs'}${v.issue ? ', ' + v.issue.toLowerCase() : ''}` : ''),

    // money is a 2-decimal string from the server, shown as pesos
    peso: (v) => '₱' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }),

    day: (iso) => new Intl.DateTimeFormat('en-PH', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Manila' }).format(new Date(iso)),
}));
