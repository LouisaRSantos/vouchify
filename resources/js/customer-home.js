import Alpine from 'alpinejs';
import { call } from './http.js';
import './reveal.js';

/*
 * The customer Home, the egg wallet (slice 32b). The Blade page carries no data; this reads GET /api/my/home (the voucher totals, the open
 * requests, the latest used vouchers) once. Loaded before shell.js (see the @push in customer-home.blade.php): components must exist
 * before Alpine starts. No live polling; the customer bell (slice 35) sends #crack here. The hero's four states follow the prototype's wallet().
 */
const DAY = 864e5;

Alpine.data('customerHome', () => ({
    data: null, // null while loading
    err: '',

    async init() {
        const r = await call('GET', '/api/my/home');
        if (!r) return;
        if (!r.ok) {
            this.err = 'Could not load your Home. Reload the page.';
            return;
        }
        this.data = r.data;
        // the bell's "Your voucher is ready" (slice 35): from another page it lands here as /home#crack, on Home it sends a `crack` event
        // (never a hash change: that fires popstate, and the shell would reload Home under the open dialog). Opens if there is still something to crack.
        this.crack = () => this.ready && this.$store.reveal.open(this.ready);
        if (location.hash === '#crack') {
            history.replaceState(null, '', location.pathname);
            this.crack();
        }
        addEventListener('crack', this.crack);
        // the 3D egg for the reveal, when the browser is idle (building it takes a moment): nothing to crack, nothing to load
        if (this.ready) (window.requestIdleCallback ?? ((f) => setTimeout(f, 800)))(() => this.$store.reveal.warm(), { timeout: 2500 });
    },

    destroy() {
        removeEventListener('crack', this.crack); // an in-place page swap leaves Home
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

    // the newest open request that is not waiting on the customer (open ones come returned first)
    get wait() {
        return this.data?.progress.find((r) => r.stage !== 'returned') ?? null;
    },

    get heading() {
        if (!this.data) return '';
        if (this.ready) return `${this.ready} voucher${this.ready > 1 ? 's' : ''} waiting in your egg`;
        return this.wait ? 'Your egg isn’t ready yet' : this.usedN ? 'Your egg is empty' : 'No vouchers yet';
    },

    get lead() {
        if (!this.data) return '';
        const w = this.wait;
        if (this.ready) return 'Crack it open to see every code you can still use.';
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
