import Alpine from 'alpinejs';
import { call } from './http.js';

/*
 * The request screen (docs/design.md, Request screen). The Blade page carries no data: the id comes from the address and
 * this reads GET /api/requests/{id} (the request and its BOS check) and GET /api/requests/{id}/history (the events and the
 * Previous / Next position) at the same time. Read-only: the review buttons come with slice 6c.
 * Loaded before shell.js (see the @push in request.blade.php): components must exist before Alpine starts.
 */
const chips = { filed: 'review', returned: 'returned', endorsed: 'logistics', approved: 'logistics', issued: 'issued', rejected: 'closed', covered: 'closed' };
const when = new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
const dayFmt = new Intl.DateTimeFormat('en-PH', { timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric' }); // a date, not a moment
const money = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); // display only; the server does the sums

// How far along each stage is on the 4 eggs: Filed, Account specialist, Logistics, Voucher sent.
const AT = { filed: 1, returned: 1, endorsed: 2, approved: 3, issued: 3, rejected: 0, covered: 0 };

// What an event reads like in the history: "Paolo filed this request". Unknown actions show their own name.
const WHAT = {
    filed: 'filed this request',
    erp_checked: 'checked this against BOS',
    fixed: 'fixed and resent this request',
    returned: 'returned this to the customer',
    endorsed: 'endorsed this to Logistics',
    approved: 'approved this',
    rejected: 'closed this request',
    covered: 'closed this, covered by another request',
};
const KIND = { filed: 'ok', approved: 'ok', returned: 'no', rejected: 'no' };

const peso = (v) => '₱' + money.format(Number(v));
const day = (d) => (d ? dayFmt.format(new Date(d)) : '');

// The full page (x-data="request": the id is in the address) or the popup on the Requests list (request({ pop: true }):
// the list asks for a request with the "rq-open" event, and Previous / Next swap the content in place).
Alpine.data('request', (opt = {}) => ({
    pop: !!opt.pop,
    r: null, // the request, once loaded
    events: null,
    nav: null, // { newer, older, pos, total }
    gone: false,
    err: '',
    id: Number(location.pathname.match(/\/requests\/(\d+)/)?.[1]),
    seq: 0, // the newest ask wins: a slow answer for the request just stepped away from is dropped

    init() {
        if (!this.pop) this.load();
    },

    show(id) {
        this.$el.showModal();
        this.go(id);
    },

    async load() {
        const seq = ++this.seq;
        this.r = this.nav = this.events = null; // the eggs start from the first one again
        this.gone = false;
        this.err = '';
        const [a, b] = await Promise.all([call('GET', `/api/requests/${this.id}`), call('GET', `/api/requests/${this.id}/history`)]);
        if (!a || !b || seq !== this.seq) return; // signed out (sent to the login page), or a newer ask is running
        if (a.status === 404) return (this.gone = true);
        if (!a.ok) return (this.err = 'Could not load this request. Reload the page.');
        this.r = a.data.request;
        if (!this.pop) document.title = `${this.r.ticket} · Vouchify`;
        if (b.ok) {
            this.nav = b.data.nav;
            this.events = b.data.events.map((e) => ({
                who: e.who,
                what: WHAT[e.action] ?? e.action.replaceAll('_', ' '),
                k: KIND[e.action] ?? '',
                note: e.note,
                at: e.at,
            }));
        } else {
            this.events = [];
        }
    },

    go(id) {
        if (!id) return;
        if (this.pop) {
            this.id = id;
            this.load();
        } else {
            location.assign(`/requests/${id}`);
        }
    },

    chip: (stage) => 's-' + (chips[stage] ?? 'review'),
    when: (iso) => (iso ? when.format(new Date(iso)) : ''),
    day,
    peso,

    get headline() {
        const word = { breakages: 'broken', returned_breakages: 'broken', underserved: 'short' }[this.r.issue_code] ?? 'with another issue';
        return `${this.r.customer}, ${this.r.pcs} ${this.r.pcs === 1 ? 'pc' : 'pcs'} ${word}`;
    },

    get at() {
        return AT[this.r?.stage] ?? 1;
    },

    // the bar keeps moving while someone still has to act on the open stage
    get working() {
        return ['filed', 'endorsed'].includes(this.r?.stage);
    },

    get steps() {
        const s = this.r.stage;
        const at = this.at;
        const labels = ['Filed', s === 'returned' ? 'Returned to customer' : 'Account specialist', 'Logistics', 'Voucher sent'];
        const icons = ['ok', s === 'returned' ? 'returned' : 'review', 'logistics', 'issued'];

        return labels.map((label, i) => ({
            label,
            icon: icons[i],
            on: i <= at,
            cur: i === at,
            now: i === at && this.working,
            bad: s === 'returned' && i === 1,
            w: i === 0 ? 0 : Math.max(0, i / (at || 1)), // when the bar reaches this egg, for its pop-in
        }));
    },

    // The BOS card (staff only: customers never see BOS, docs/rules.md). Null until there is something to say.
    get bos() {
        const c = this.r?.check;
        if (!c) return null;

        const found = c.pcs_bos !== null;
        const base = { lines: c.lines, rows: null };

        if (c.status === 'pending') return { ...base, cls: 'bad', title: 'Waiting for the BOS check', text: 'It runs every minute. Reload in a moment.' };
        if (!found) {
            return { ...base, cls: 'bad', title: 'Not in BOS', text: 'BOS does not have this DR. The DR may be wrong, or BOS has not synced it yet. It is checked again on the schedule.' };
        }

        const rows = [
            { label: 'Affected', a: `${this.r.pcs} pcs`, b: `${c.pcs_bos} pcs`, ok: this.r.pcs === c.pcs_bos },
            { label: 'Customer', a: this.r.email, b: c.code ?? '—', ok: null },
            { label: 'Delivered', a: day(this.r.delivered), b: c.delivered ? day(c.delivered) : '—', ok: c.delivered ? this.r.delivered === c.delivered : null },
        ];
        const ok = c.status === 'ok';
        // The date never blocks the check, but a green card beside a red cross reads wrong.
        const dateOff = ok && c.delivered && this.r.delivered !== c.delivered;

        return {
            ...base,
            rows,
            cls: ok && !dateOff ? '' : 'bad',
            title: dateOff ? 'Pieces match, but the delivery date is different' : ok ? 'Matches BOS' : c.status === 'price_check' ? 'Matches BOS, but the price needs a look' : 'Doesn’t match BOS',
            text: dateOff
                ? 'The pieces are the same as the returns BOS holds for this DR, but BOS has another delivery date.'
                : ok
                ? 'The pieces are the same as the returns BOS holds for this DR.'
                : c.status === 'price_check'
                  ? 'A price per piece looks too high, so the account specialist checks the amount.'
                  : c.pcs_bos
                    ? `BOS shows ${c.pcs_bos} pcs returned on this DR; the request is ${this.r.pcs}.`
                    : `BOS shows no returns on this DR; the request is ${this.r.pcs} pcs.`,
        };
    },

    // The side panel. Text only until the review buttons arrive (slice 6c).
    get panel() {
        const who = this.r.specialist ?? 'The account specialist';
        const text = {
            filed: `${who} checks the details and proof next.`,
            returned: 'Waiting for the customer to fix the request and send it again.',
            endorsed: 'Logistics checks the DR and sets the voucher amount next.',
            approved: 'Approved. The voucher is created next.',
            issued: 'The voucher is ready for the customer.',
            rejected: 'This request was closed.',
            covered: 'This request was closed because another one covers the same delivery.',
        }[this.r.stage];

        return { title: this.r.status, text };
    },
}));
