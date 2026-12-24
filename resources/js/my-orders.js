import Alpine from 'alpinejs';

import { comeBack } from './back.js';
import { read } from './http.js';

/*
 * The customer's Orders (slice 34b, the prototype's ordPage, ordRow, orderCard). The Blade page carries no data; this reads
 * GET /api/my/orders (the server words nothing here: the rows are the copy SyncShopifyOrders keeps). The filters and the card work
 * on that answer, with no second request; a search (slice 34s, shown past 8 orders) asks again with ?q=. Loaded before shell.js.
 * Delivered is the first DR BOS received (slice 34c, `delivered_on`); until the job finds one a shipped order stays "On the way".
 */
const money = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); // display only; the server does the sums
const DAY = { month: 'short', day: 'numeric', year: 'numeric' };
const TIME = { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' };

Alpine.data('myOrders', () => ({
    orders: null, // null while loading (skeleton rows)
    of: '', // the filter: '', 'open' or 'delivered'
    segs: [['', 'All'], ['open', 'On the way'], ['delivered', 'Delivered']],
    o: null, // the order on the card
    who: '', // the customer's name for the receipt (the previewed one in a preview)
    err: '',
    q: '',
    many: false, // more than 8 orders: the search box shows (decided without a search, so a search never hides it)
    seq: 0, // the newest request wins: a slow answer to an old search is dropped
    timer: 0,

    async init() {
        comeBack(this, ['q', 'of', 'many']);
        await this.load();
        // a link to one order (#CRS45524) opens its card
        const pick = this.orders?.find((o) => '#' + o.name === location.hash);
        if (pick) this.$nextTick(() => this.open(pick));
    },

    async load() {
        const seq = ++this.seq;
        const q = this.q.trim();
        for await (const r of read('/api/my/orders' + (q ? '?' + new URLSearchParams({ q }) : ''))) {
            if (seq !== this.seq || !r) return;
            this.err = r.ok ? '' : 'Could not load your orders. Reload the page.';
            this.orders = r.ok ? r.data.orders : (this.orders ?? []);
            if (r.ok) this.who = r.data.customer ?? '';
            if (!q) this.many = this.orders.length > 8;
        }
    },

    search() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.load(), 300);
    },

    fit(k) {
        return (this.orders ?? []).filter((o) => !k || (k === 'open' ? o.state !== 'delivered' : o.state === k));
    },

    get list() {
        return this.fit(this.of);
    },

    // a fresh receipt each time, so it prints again (the animation runs when the paper is drawn)
    open(o) {
        this.o = null;
        this.$nextTick(() => {
            this.o = o;
            this.$nextTick(() => this.$refs.card.showModal());
        });
    },

    // "Ordinary White Eggs - Medium 30s (Iloilo) × 25", or "3 items": Shopify's units, never pieces (docs/rules.md, Orders)
    what(o) {
        return o.items.length === 1 ? `${o.items[0].title} × ${o.items[0].qty}` : `${o.items.length} items`;
    },

    line(o) {
        const base = o.state === 'delivered' ? 'Delivered ' + this.short(o.delivered_on)
            : o.state === 'way' ? 'Shipped ' + this.short(o.fulfilled_at) : o.paid ? 'Paid, being packed' : 'Placed';
        return o.request ? `${base}, problem reported on ${o.request.ticket}` : base;
    },

    // the receipt's four tracking lines: name and what goes after the dots (Packed has no time: Shopify gives no paid time)
    steps(o) {
        return [
            ['Placed', this.short(o.placed_at)],
            ['Packed', o.paid ? 'Paid' : 'Not yet'],
            ['On the way', o.fulfilled_at ? this.time(o.fulfilled_at) : 'Not yet'],
            ['Delivered', o.delivered_on ? this.short(o.delivered_on) : 'Not yet'], // the first DR BOS received (no time: BOS keeps the date only)
        ];
    },

    // "4 items · 70 units": Shopify's units, never pieces or trays (docs/rules.md, Orders)
    units(o) {
        const n = o.items.reduce((a, it) => a + it.qty, 0);
        return `${o.items.length} ${o.items.length === 1 ? 'item' : 'items'} · ${n} ${n === 1 ? 'unit' : 'units'}`;
    },

    // a barcode drawn from the order number: looks only, nobody scans it
    bars(name) {
        let seed = [...name].reduce((a, c) => (a * 31 + c.charCodeAt(0)) % 2147483648, 7);
        const rnd = () => (seed = (seed * 1103515245 + 12345) % 2147483648) / 2147483648;
        let svg = '';
        for (let x = 0, w; x < 200; x += w + 1) {
            w = 1 + Math.floor(rnd() * 3.2);
            if (rnd() > 0.38) svg += `<rect x="${x}" width="${w}" height="40"/>`;
        }
        return svg;
    },

    report(o) {
        return '/file?' + new URLSearchParams({ order: o.name });
    },

    peso: (v) => '₱' + money.format(Number(v)),
    num: (v) => money.format(Number(v)),
    short: (iso) => new Date(iso).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' }),
    day: (iso) => new Date(iso).toLocaleDateString('en-PH', DAY),
    time: (iso) => new Date(iso).toLocaleString('en-PH', TIME),
}));
