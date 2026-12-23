import Alpine from 'alpinejs';

import { call } from './http.js';

/*
 * The customer's Orders (slice 34b, the prototype's ordPage, ordRow, orderCard). The Blade page carries no data; this reads
 * GET /api/my/orders once (the server words nothing here: the rows are the copy SyncShopifyOrders keeps). The filters and the card work
 * on that answer, with no second request. Loaded before shell.js (see the @push in my-orders.blade.php).
 * Delivered comes from BOS in slice 34c: until then a shipped order stays "On the way" and the Delivered filter is empty.
 */
const money = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); // display only; the server does the sums
const DAY = { month: 'short', day: 'numeric', year: 'numeric' };
const TIME = { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' };

Alpine.data('myOrders', () => ({
    orders: null, // null while loading (skeleton rows)
    of: '', // the filter: '', 'open' or 'delivered'
    segs: [['', 'All'], ['open', 'On the way'], ['delivered', 'Delivered']],
    o: null, // the order on the card
    err: '',

    async init() {
        const r = await call('GET', '/api/my/orders');
        if (!r) return;
        if (!r.ok) {
            this.err = 'Could not load your orders. Reload the page.';
            this.orders = [];
            return;
        }
        this.orders = r.data.orders;
        // a link to one order (#CRS45524) opens its card
        const pick = this.orders.find((o) => '#' + o.name === location.hash);
        if (pick) this.$nextTick(() => this.open(pick));
    },

    fit(k) {
        return (this.orders ?? []).filter((o) => !k || (k === 'open' ? o.state !== 'delivered' : o.state === k));
    },

    get list() {
        return this.fit(this.of);
    },

    open(o) {
        this.o = o;
        this.$nextTick(() => this.$refs.card.showModal());
    },

    // "Ordinary White Eggs - Medium 30s (Iloilo) × 25", or "3 items": Shopify's units, never pieces (docs/rules.md, Orders)
    what(o) {
        return o.items.length === 1 ? `${o.items[0].title} × ${o.items[0].qty}` : `${o.items.length} items`;
    },

    line(o) {
        const base = o.state === 'way' ? 'Shipped ' + this.day(o.fulfilled_at).replace(/, \d+$/, '') : o.paid ? 'Paid, being packed' : 'Placed';
        return o.request ? `${base}, problem reported on ${o.request.ticket}` : base;
    },

    // the card's four steps: name and the time under it (Packed has none: Shopify gives no paid time)
    steps(o) {
        return [
            ['Placed', this.time(o.placed_at)],
            ['Packed', o.at === 1 ? 'Now' : ''],
            ['On the way', o.fulfilled_at ? this.time(o.fulfilled_at) : ''],
            ['Delivered', ''],
        ];
    },

    report(o) {
        return '/file?' + new URLSearchParams({ order: o.name });
    },

    peso: (v) => '₱' + money.format(Number(v)),
    day: (iso) => new Date(iso).toLocaleDateString('en-PH', DAY),
    time: (iso) => new Date(iso).toLocaleString('en-PH', TIME),
}));
