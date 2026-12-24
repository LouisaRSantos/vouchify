import Alpine from 'alpinejs';
import { read } from './http.js';
import './reveal.js';

/*
 * The customer Home, the egg wallet (slice 32b). The Blade page carries no data; this reads GET /api/my/home (the voucher totals, the open
 * requests, the latest used vouchers) once. Loaded before shell.js (see the @push in customer-home.blade.php): components must exist
 * before Alpine starts. No live polling; the customer bell (slice 35) sends #crack here. The hero's four states follow the prototype's wallet();
 * the layout is slice 32d's (the egg in the spotlight, the activity in a glass pop-up on a desktop and in sections on a phone).
 */
const DAY = 864e5;

Alpine.data('customerHome', () => ({
    data: null, // null while loading
    err: '',

    async init() {
        for await (const r of read('/api/my/home')) {
            if (!r) return;
            if (!r.ok) {
                this.err = 'Could not load your Home. Reload the page.';
                return;
            }
            this.data = r.data;
        }
        // the bell's "Your voucher is ready" (slice 35): from another page it lands here as /home#crack, on Home it sends a `crack` event
        // (never a hash change: that fires popstate, and the shell would reload Home under the open dialog). Opens if there is still something to crack.
        this.crack = () => this.ready && this.$store.reveal.open(this.ready);
        if (location.hash === '#crack') {
            history.replaceState(history.state, '', location.pathname);
            this.crack();
        }
        addEventListener('crack', this.crack);
        // the 3D egg for the reveal, when the browser is idle: nothing to crack, nothing to load
        if (this.ready) (window.requestIdleCallback ?? ((f) => setTimeout(f, 800)))(() => this.$store.reveal.warm(), { timeout: 2500 });
    },

    destroy() {
        removeEventListener('crack', this.crack); // an in-place page swap leaves Home
        this.$store.reveal.closed();
    },

    // the counts, 0 while loading or when the Customer role may not see vouchers
    get ready() {
        return this.data?.wallet?.ready.n ?? 0;
    },

    get readyAmt() {
        return this.data?.wallet?.ready.amt ?? '0.00';
    },

    get usedN() {
        return this.data?.wallet?.used.n ?? 0;
    },

    get hasVouchers() {
        return this.ready + this.usedN > 0;
    },

    // the activity (slice 32d): the open requests (the newest 10, returned first), how many wait on the customer, and nothing at all yet
    get openN() {
        return this.data?.progress.length ?? 0;
    },

    get needsYou() {
        return this.data?.progress.filter((r) => r.stage === 'returned').length ?? 0;
    },

    get nothing() {
        return !!this.data && !this.ready && !this.openN && !this.usedN;
    },

    // the desktop's glass pop-up, opened by a chip on its tab ('p' in progress, 'u' used)
    tab: 'p',

    act(t) {
        this.tab = t;
        this.$refs.act.showModal();
    },

    // the newest open request that is not waiting on the customer (open ones come returned first)
    get wait() {
        return this.data?.progress.find((r) => r.stage !== 'returned') ?? null;
    },

    // the request sent back to the customer: the newest returned one (they come first). With no voucher to crack, it is the heading
    // (the user's choice, 2026-12-23): "RTV-… needs a fix", the staff's remarks under it, and Fix RTV-… opening that request
    get fixing() {
        return this.data?.progress.find((r) => r.stage === 'returned') ?? null;
    },

    // the request the hero's main button opens: the one to fix, else the one being checked (none while a voucher is ready)
    get mainReq() {
        return this.ready ? null : (this.fixing ?? this.wait);
    },

    get heading() {
        if (!this.data) return '';
        if (this.ready) return `${this.ready} voucher${this.ready > 1 ? 's' : ''} waiting in your egg`;
        if (this.fixing) return this.needsYou > 1 ? `${this.needsYou} requests need a fix` : `${this.fixing.ticket} needs a fix`;
        return this.wait ? 'Your egg isn’t ready yet' : this.usedN ? 'Your egg is empty' : 'No vouchers yet';
    },

    get lead() {
        if (!this.data) return '';
        const w = this.wait;
        const f = this.fixing;
        if (this.ready) return 'Crack it open to see every code you can still use.';
        if (f) {
            const say = f.remarks || 'Open it to see what to change, then send it again.';
            return this.needsYou > 1 ? `${f.ticket}: ${say}` : say;
        }
        if (w?.stage === 'approved') return `${w.ticket} is approved. Your voucher is being made and lands here.`;
        if (w) return `${w.ticket} is being checked by ${w.stage === 'endorsed' ? 'Logistics' : 'your account specialist'}. If it’s approved, your voucher lands here.`;
        return this.usedN
            ? 'You’ve used every voucher. The next approved request fills it again.'
            : 'If eggs arrive broken or missing, file a request. An approved request puts a voucher in this egg.';
    },

    // "Today", "1 day ago", "3 days ago" (24 hour days, as the prototype counts them)
    age(iso) {
        if (!iso) return '';
        const d = Math.floor((Date.now() - new Date(iso)) / DAY);
        return d < 1 ? 'Today' : d === 1 ? '1 day ago' : `${d} days ago`;
    },

    // money is a 2-decimal string from the server, shown as pesos
    peso: (v) => '₱' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }),

    day: (iso) => new Intl.DateTimeFormat('en-PH', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Manila' }).format(new Date(iso)),
}));
