import Alpine from 'alpinejs';
import { call, say } from './http.js';

/*
 * File a request, for a customer (staff with requests.file). With { fix: true } (/requests/{id}/fix) it is the same form
 * for a returned request: filled from GET /api/requests/{id}, and Resend posts to /api/requests/{id}/fix.
 * The Blade page carries no data; this reads
 * GET /api/requests/options, then on Send makes the customer (POST /api/customers, found by email if they exist)
 * and files the request (POST /api/requests). A modal shows it happening: an animated egg while sending, then
 * success (the ticket) or the error. Loaded before shell.js (see the @push in file.blade.php).
 */
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const blank = () => ({ order: '', dr: '', date: '', pcs: '', name: '', email: '', issue: null, as: '', notes: '' });

Alpine.data('filing', (opt = {}) => ({
    fix: !!opt.fix,
    id: Number(location.pathname.match(/\/requests\/(\d+)\/fix/)?.[1]),
    ticket: '', // the request being fixed
    locked: false, // it cannot be fixed (not returned, or not found)
    opts: null, // null while loading
    f: blank(),
    err: '',
    busy: false,
    done: null, // { ticket, customer } once filed
    pop: null, // the modal: 'busy', 'ok' or 'no'
    who: null, // the customer found or made for the name and email in the form: { key, id, name }

    async init() {
        const [r, q] = await Promise.all([call('GET', '/api/requests/options'), this.fix ? call('GET', `/api/requests/${this.id}`) : null]);
        if (!r || (this.fix && !q)) return;
        if (!r.ok) return (this.err = 'Could not load the form. Reload the page.');
        this.opts = r.data;
        this.reset();
        if (this.fix) this.fill(q);
    },

    // the form as the request stands now
    fill(q) {
        this.locked = true;
        if (!q.ok) return (this.err = q.status === 404 ? 'That request was not found.' : 'Could not load the request. Reload the page.');
        const r = q.data.request;
        if (!r.actions.includes('fix')) return (this.err = 'This request is not waiting for a fix.');
        this.locked = false;
        this.ticket = r.ticket;
        this.f = { order: r.order ?? '', dr: r.dr, date: r.delivered, pcs: r.pcs, name: r.customer, email: r.email, issue: r.issue_id, as: r.specialist_id ?? '', notes: r.notes ?? '' };
    },

    reset() {
        const as = this.f.as;
        this.f = { ...blank(), issue: this.opts.issue_types[0]?.id ?? null, as: as || (this.opts.specialists.some((s) => s.id === this.opts.me) ? this.opts.me : '') };
        this.who = null;
        this.done = null;
        this.err = '';
    },

    get needsNotes() {
        return !!this.opts?.issue_types.find((t) => t.id === this.f.issue)?.needs_notes;
    },

    step(by) {
        this.f.pcs = Math.max(1, (parseInt(this.f.pcs, 10) || 0) + by);
    },

    async send() {
        if (this.busy) return;
        this.busy = true;
        this.err = '';
        this.done = null;
        this.pop = 'busy';
        this.$refs.pop.showModal();
        const started = Date.now();
        await this.file();
        if (!this.pop) return; // signed out: on the way to the login page
        await wait(Math.max(0, 700 - (Date.now() - started))); // long enough to see it working
        this.pop = this.done ? 'ok' : 'no';
        this.busy = false;
    },

    // Close the modal. After a success the form starts again, ready for the next one.
    closePop() {
        this.$refs.pop.close();
    },

    popClosed() {
        if (this.pop === 'ok' && this.fix) return dispatchEvent(new CustomEvent('go', { detail: `/requests/${this.id}` }));
        if (this.pop === 'ok') this.reset();
        this.pop = null;
    },

    async file() {
        try {
            const f = this.f;
            // the customer first. Not again when only the claim was wrong and they send it a second time
            const key = f.name.trim() + '|' + f.email.trim().toLowerCase();
            if (this.who?.key !== key) {
                const c = await call('POST', '/api/customers', { name: f.name, email: f.email });
                if (!c) return (this.pop = null);
                if (!c.ok) return (this.err = say(c));
                this.who = { key, id: c.data.customer.id, name: c.data.customer.name };
            }

            const r = await call('POST', this.fix ? `/api/requests/${this.id}/fix` : '/api/requests', {
                customer_id: this.who.id,
                order_reference: f.order,
                dr_no: f.dr,
                dr_date: f.date,
                issue_type_id: f.issue,
                pcs_claimed: f.pcs === '' ? null : Number(f.pcs),
                account_specialist_id: f.as || null,
                notes: f.notes,
            });
            if (!r) return (this.pop = null);
            if (!r.ok) return (this.err = say(r));
            this.done = { ticket: this.fix ? this.ticket : r.data.request.ticket_no, customer: this.who.name };
        } catch {
            this.err = 'No connection. Try again.';
        }
    },
}));
