import Alpine from 'alpinejs';
import { call, drivePhoto, say } from './http.js';
import { MAX_BYTES, shrink } from './photo.js';

/*
 * File a request, for a customer (staff with requests.add). With { fix: true } (/requests/{id}/fix) it is the same form
 * for a returned request: filled from GET /api/requests/{id}, and Resend posts to /api/requests/{id}/fix.
 * The Blade page carries no data; this reads
 * GET /api/requests/options. The customer is picked from a search box (GET /api/requests/customers?q=, slice 4e) and the email
 * follows; "Add a new customer" turns name and email into typed fields, and on Send they are made (POST /api/customers, found by
 * email if they exist). Then it files the request (POST /api/requests). A modal shows it happening: an animated egg while sending, then
 * success (the ticket) or the error. Loaded before shell.js (see the @push in file.blade.php).
 *
 * With { confirm: true } (/my-requests/{id}/confirm) it is the Fix form for a request the RA app started: the DR and date are fixed,
 * and proof is needed only when the order number or the pieces change.
 *
 * With { mine: true } (slice 33) a customer files their own request: /file and /my-requests/{id}/fix, the /api/my/... endpoints, no
 * customer picker (they are the customer), the account specialist and proof required, and on a phone (820 px and under) the prototype's
 * 3-step wizard: one step at a time, three bars on top, a Back / Next dock, the phone bar out of the way ('wizard' event to shell.js).
 */
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const blank = () => ({ order: '', dr: '', date: '', pcs: '', name: '', email: '', issue: null, as: '', notes: '' });
// the order a typed count marks the eggs in, spread over the tray (the prototype's HITS)
const HITS = Array.from({ length: 30 }, (_, i) => i).sort((a, b) => ((a * 7) % 30) - ((b * 7) % 30));
const MAX_FILES = 6; // the same as RequestPhotoController::MAX
const PHONE = matchMedia('(max-width: 820px)'); // the wizard's width, the same as the phone bar's


Alpine.data('filing', (opt = {}) => ({
    fix: !!opt.fix,
    confirm: !!opt.confirm, // a request the RA app started
    was: null, // what it sent: { order, pcs }
    mine: !!opt.mine, // a customer's own request
    phone: PHONE.matches,
    stepNo: 1, // the wizard's step (a customer on a phone)
    remarks: '', // Fix and resend: what staff asked for
    kept: [], // Fix and resend: the files already sent { id, name, pdf, url, gone }; a gone one is removed when the fix is sent (slice 4d-3)
    id: Number(location.pathname.match(/requests\/(\d+)\/(?:fix|confirm)/)?.[1]), // /requests/{id}/fix or a customer's /my-requests/{id}/fix
    ticket: '', // the request being fixed
    locked: false, // it cannot be fixed (not returned, or not found)
    opts: null, // null while loading
    f: blank(),
    err: '',
    busy: false,
    done: null, // { ticket, customer } once filed
    pop: null, // the modal: 'busy', 'ok' or 'no'
    who: null, // the customer found or made for the name and email in the form: { key, id, name }
    cq: '', // what is typed in the customer search
    picked: null, // the customer chosen from the list: { id, name, email, store_code } (id is null for the one a returned request already has)
    addNew: false, // typing a customer that is not in the list yet
    hits: [], // the search results (up to 8)
    cOpen: false, // the list is showing
    cI: 0, // the highlighted result
    cDone: false, // a search has answered (the list may show "no match")
    cSeq: 0, // the newest search wins
    cTimer: 0,
    files: [], // the proof to send: { name, blob, url, pdf, saved }
    over: false, // a file is being dragged over the drop area
    filedId: null, // the request once it is filed, so a retry only sends the photos that did not go
    up: '', // "Sending photo 2 of 3"
    failed: 0, // photos that did not upload
    full: 0, // egg tray: full trays before the one in view
    hit: [], // egg tray: the eggs marked on the one in view (0 to 29)
    // "Which delivery?" (slice 34d, a customer only): the order's DRs from GET /api/my/orders/{name}/drs, asked 0.4 s after the order changes
    drs: [],
    other: false, // "Another DR": the typed field shows
    ownDr: '', // Fix and resend: the request's own DR is not "already filed"
    drTimer: 0,

    async init() {
        this.$watch('f.pcs', () => this.sync());
        this.$watch('f.order', () => this.lookDrs());
        this.onPhone = () => (this.phone = PHONE.matches);
        PHONE.addEventListener('change', this.onPhone);
        this.$watch('wiz', (on) => dispatchEvent(new CustomEvent('wizard', { detail: on })));
        const api = this.mine ? '/api/my' : '/api';
        const [r, q, ph] = await Promise.all([
            call('GET', this.mine ? '/api/my/file/options' : '/api/requests/options'),
            this.fix ? call('GET', `${api}/requests/${this.id}`) : null,
            this.fix ? call('GET', `${api}/requests/${this.id}/photos`) : null,
        ]);
        if (!r || (this.fix && !q)) return;
        if (!r.ok) return (this.err = 'Could not load the form. Reload the page.');
        this.opts = r.data;
        this.reset();
        if (this.fix) this.fill(q);
        // Report a problem on an order (slice 34b): /file?order=CRS45524 fills in the order number
        const order = this.mine && !this.fix ? new URLSearchParams(location.search).get('order') : null;
        if (order && /^[A-Za-z0-9#-]{1,20}$/.test(order)) this.f.order = order;
        if (ph?.ok) {
            this.kept = ph.data.photos.map((p) => ({ ...p, gone: false }));
            this.kept.filter((p) => p.drive).forEach(drivePhoto); // old form photos come from Google Drive (slice 12c)
        }
    },

    destroy() {
        PHONE.removeEventListener('change', this.onPhone);
    },

    // the phone wizard is on: a customer, on a phone, with a form to fill
    get wiz() {
        return this.mine && this.phone && !!this.opts && !this.locked;
    },

    // the oldest delivery a customer may file (QA-24); '' for staff and on a fix: no limit
    get oldest() {
        return (!this.fix && this.opts?.oldest) || '';
    },

    // the files already sent that stay (not marked to remove)
    get left() {
        return this.kept.filter((p) => !p.gone).length;
    },

    // files that can still be added (6 a request, counting those already sent that stay: removals go before the uploads)
    get room() {
        return Math.max(0, MAX_FILES - this.left);
    },

    // proof: a new request needs a file; a fix needs one left, kept or new (slice 4d-3)
    get noProof() {
        return !this.files.length && !(this.fix && this.left) && !(this.confirm && !this.changed);
    },

    // confirming: the order number or the pieces are not what the RA app sent, so it needs proof and goes through Logistics
    get changed() {
        return !!this.was && (String(this.f.order).trim().toUpperCase() !== this.was.order || Number(this.f.pcs) !== this.was.pcs);
    },

    // filing a DR the RA app already started for them: that one is confirmed instead
    get raMatch() {
        const dr = String(this.f.dr ?? '').replace(/\s+/g, '').toUpperCase();
        return (!this.fix && this.opts?.ra?.find((x) => x.dr === dr)) || null;
    },

    // the form as the request stands now
    fill(q) {
        this.locked = true;
        if (!q.ok) return (this.err = q.status === 404 ? 'That request was not found.' : 'Could not load the request. Reload the page.');
        const r = q.data.request;
        if (!r.actions.includes(this.confirm ? 'confirm' : 'fix')) return (this.err = this.confirm ? 'There is nothing to confirm on this request.' : 'This request is not waiting for a fix.');
        this.locked = false;
        this.ticket = r.ticket;
        this.remarks = r.remarks ?? '';
        this.ownDr = r.dr;
        // a specialist who is off the list since is chosen again (the server refuses them)
        const listed = (id) => this.opts.specialists.some((s) => s.id === id);
        const as = listed(r.specialist_id) ? r.specialist_id : this.confirm && listed(this.opts.last) ? this.opts.last : '';
        if (this.confirm) this.was = { order: r.order ?? '', pcs: r.pcs };
        this.f = { order: r.order ?? '', dr: r.dr, date: r.delivered, pcs: r.pcs, name: r.customer ?? '', email: r.email, issue: r.issue_id, as, notes: r.notes ?? '' };
        if (!this.mine) this.picked = { id: null, name: r.customer, email: r.email, store_code: null }; // already a customer; found again by email when sent
    },

    // the order's DRs, once the typing stops; a DR typed earlier that is not on the list stays typed ("Another DR")
    lookDrs() {
        clearTimeout(this.drTimer);
        const name = String(this.f.order ?? '').trim().replace(/^#/, '').toUpperCase();
        if (!this.mine || this.confirm || !/^[A-Z0-9-]{3,20}$/.test(name)) return (this.drs = []); // confirming: the DR is fixed
        this.drTimer = setTimeout(async () => {
            const r = await call('GET', `/api/my/orders/${encodeURIComponent(name)}/drs`);
            if (!r?.ok || String(this.f.order ?? '').trim().replace(/^#/, '').toUpperCase() !== name) return;
            this.drs = r.data.drs.map((d) => ({ ...d, filed: d.filed && d.dr !== this.ownDr, old: !!d.received && d.received < this.oldest }));
            this.other = !!this.f.dr && !this.drs.some((d) => d.dr === this.f.dr);
            const free = this.drs.filter((d) => !d.filed && !d.old);
            if (!this.f.dr && free.length === 1) this.pickDr(free[0]);
        }, 400);
    },

    // a picked DR fills the DR and BOS's date; the date stays editable (a different date never blocks, docs/rules.md)
    pickDr(d) {
        this.other = false;
        this.f.dr = d.dr;
        if (d.received) this.f.date = d.received;
    },

    typeDr() {
        this.other = true;
        this.f.dr = '';
        this.$nextTick(() => document.getElementById('f-dr')?.focus());
    },

    drLine: (d) => (d.filed ? 'Already filed' : d.old ? 'Over 180 days old' : d.received ? 'Received ' + new Date(d.received + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }) : 'Date not in BOS yet'),

    reset() {
        const as = this.f.as;
        const listed = (id) => this.opts.specialists.some((s) => s.id === id);
        // staff: themselves if they verify; a customer: their account specialist last time, if still on the list
        const first = this.mine ? (listed(this.opts.last) ? this.opts.last : '') : listed(this.opts.me) ? this.opts.me : '';
        this.f = { ...blank(), issue: this.opts.issue_types[0]?.id ?? null, as: as || first };
        this.stepNo = 1;
        this.who = null;
        this.picked = null;
        this.addNew = false;
        this.hits = [];
        this.cOpen = this.cDone = false;
        this.cq = '';
        this.done = null;
        this.err = '';
        this.files.forEach((p) => URL.revokeObjectURL(p.url));
        this.files = [];
        this.filedId = null;
        this.failed = 0;
    },

    async add(list) {
        this.err = '';
        for (const f of list) {
            if (this.files.length >= this.room) return (this.err = `You can add up to ${this.room} ${this.room === 1 ? 'file' : 'files'}.`);
            const pdf = f.type === 'application/pdf';
            if (!pdf && !f.type.startsWith('image/')) {
                this.err = `${f.name} is not a photo or PDF.`;
                continue;
            }
            let blob = f;
            let name = f.name;
            if (!pdf) {
                try {
                    blob = await shrink(f);
                } catch {
                    this.err = `${f.name} could not be opened. Try a JPG or PNG.`;
                    continue;
                }
                name = f.name.replace(/\.\w+$/, '') + '.jpg';
            }
            if (blob.size > MAX_BYTES) {
                this.err = `${f.name} is over 2 MB.`;
                continue;
            }
            this.files.push({ name, blob, url: URL.createObjectURL(blob), pdf, saved: false });
        }
    },

    drop(i) {
        URL.revokeObjectURL(this.files[i].url);
        this.files.splice(i, 1);
    },

    // ---- the customer picker ----

    // the search box changed: look again after a short pause (a pick is never "typed over": it shows as a card)
    typed() {
        clearTimeout(this.cTimer);
        const q = this.cq.trim();
        if (q.length < 2) {
            ++this.cSeq;
            this.hits = [];
            this.cOpen = this.cDone = false;
            return;
        }
        this.cTimer = setTimeout(() => this.search(q), 250);
    },

    async search(q) {
        const seq = ++this.cSeq;
        const r = await call('GET', `/api/requests/customers?q=${encodeURIComponent(q)}`);
        if (seq !== this.cSeq || !r || !r.ok) return; // an older answer, or it failed (the box just stays as typed)
        this.hits = r.data.items;
        this.cI = 0;
        this.cOpen = this.cDone = true;
    },

    // the arrows walk the results and then "Add a new customer" (index hits.length)
    move(by) {
        if (!this.cOpen) return;
        const n = this.hits.length + 1;
        this.cI = (this.cI + by + n) % n;
        this.$nextTick(() => this.$root.querySelector('#cust-list [aria-selected=true]')?.scrollIntoView({ block: 'nearest' }));
    },

    // Enter takes the highlighted row; with the list closed it is left alone (the form's own Enter)
    enter(e) {
        if (!this.cOpen) return;
        e.preventDefault();
        this.cI < this.hits.length ? this.pick(this.hits[this.cI]) : this.startNew();
    },

    pick(c) {
        this.picked = { id: c.id, name: c.name, email: c.email, store_code: c.store_code };
        this.f.name = c.name;
        this.f.email = c.email;
        this.cq = '';
        this.hits = [];
        this.cOpen = this.cDone = false;
        this.err = '';
    },

    clearSearch() {
        this.cq = '';
        this.typed();
        this.focusField('f-cust');
    },

    clearPick() {
        this.picked = null;
        this.f.name = this.f.email = '';
        this.focusField('f-cust');
    },

    // a customer not in the list: what was typed in the search becomes the name, if it is not an email
    startNew() {
        const typedText = this.cq.trim();
        this.addNew = true;
        this.picked = null;
        this.cOpen = this.cDone = false;
        this.hits = [];
        this.f.name = typedText.includes('@') ? '' : typedText;
        this.f.email = typedText.includes('@') ? typedText : '';
        this.cq = '';
        this.focusField('f-name');
    },

    backToList() {
        this.addNew = false;
        this.f.name = this.f.email = '';
        this.focusField('f-cust');
    },

    // after Alpine has drawn the field (it may sit in an x-if that is only now being added)
    focusField(id) {
        this.$nextTick(() => requestAnimationFrame(() => document.getElementById(id)?.focus()));
    },

    initials: (name) => name.split(/[\s/]+/).filter((w) => /\w/.test(w)).filter((_, i, a) => i === 0 || i === a.length - 1).map((w) => w.match(/\w/)[0]).join('').toUpperCase(),

    // the text with what was searched in <mark>; everything escaped first, so it is safe for x-html
    hl(text) {
        const esc = (s) => s.replace(/[&<>"']/g, (ch) => `&#${ch.charCodeAt(0)};`);
        const q = this.cq.trim();
        const at = q ? text.toLowerCase().indexOf(q.toLowerCase()) : -1;
        return at < 0 ? esc(text) : esc(text.slice(0, at)) + '<mark>' + esc(text.slice(at, at + q.length)) + '</mark>' + esc(text.slice(at + q.length));
    },

    get needsNotes() {
        return !!this.opts?.issue_types.find((t) => t.id === this.f.issue)?.needs_notes;
    },

    // ---- the egg tray (prototype #ptray): typing and tapping both end up as pcs = full * 30 + hit.length ----

    get trayKind() {
        return this.opts?.issue_types.find((t) => t.id === this.f.issue)?.tray ?? 'other';
    },

    get trayWord() {
        return { broken: 'broken', missing: 'missing' }[this.trayKind] ?? 'affected';
    },

    get trayNote() {
        const n = Math.max(0, Math.floor(+this.f.pcs || 0)), t = Math.floor(n / 30), x = n % 30;
        if (!n) return 'Or type the number in the form.';
        return `${n} pcs ${this.trayWord}` + (n > 30 ? `, that’s ${t} tray${t > 1 ? 's' : ''}${x ? ` and ${x} pcs` : ''}` : ' out of a tray of 30');
    },

    // the pcs changed in the form: mark that many eggs, keeping the ones already tapped
    sync() {
        const n = Math.max(0, Math.floor(+this.f.pcs || 0));
        if (this.full * 30 + this.hit.length === n) return;
        this.full = n ? Math.floor((n - 1) / 30) : 0;
        const k = n - this.full * 30;
        const h = this.hit.slice(0, k);
        for (const i of HITS) if (h.length < k && !h.includes(i)) h.push(i);
        this.hit = h;
    },

    tap(i, el) {
        const k = this.hit.indexOf(i);
        this.hit = k < 0 ? [...this.hit, i] : this.hit.filter((x) => x !== i);
        this.f.pcs = this.full * 30 + this.hit.length || '';
        this.err = '';
        if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
            el.querySelector('svg').animate([{ transform: 'scale(.8) rotate(-9deg)' }, { transform: 'scale(1.12) rotate(5deg)' }, { transform: 'none' }], { duration: 260, easing: 'ease-out' });
        }
    },

    nextTray() {
        this.full++;
        this.hit = [];
    },

    step(by) {
        this.f.pcs = Math.max(1, (parseInt(this.f.pcs, 10) || 0) + by);
    },

    /** What to say when it is more than one request may claim (a setting, QA-13), else ''. */
    get tooMany() {
        const most = this.opts?.max_pcs ?? Infinity;
        return +this.f.pcs > most ? `One request can have at most ${most.toLocaleString('en-US')} pcs.` : '';
    },

    // A customer's form is checked here first, step by step on the wizard (the prototype's checks); the server checks it all again.
    // [step, field, message, wrong]
    problem() {
        const f = this.f, t = (x) => String(x ?? '').trim();
        return [
            [1, 'f-order', 'Enter the order reference, like CRS45500.', !t(f.order)],
            [1, this.drs.length && !this.other ? 'f-drs' : 'f-dr', this.drs.length && !this.other ? 'Pick the delivery, or type its DR number.' : 'Enter the DR number from your delivery receipt.', !t(f.dr)],
            [1, 'f-date', 'Pick the delivery date.', !f.date],
            [1, 'f-date', 'The delivery date cannot be in the future.', f.date > (this.opts?.today ?? '')],
            [1, 'f-date', 'This delivery is over 180 days old. Ask your account specialist.', f.date < this.oldest],
            [2, 'f-pcs', 'Enter how many pcs, as a whole number.', !(Number.isInteger(+f.pcs) && +f.pcs > 0)],
            [2, 'f-pcs', this.tooMany, this.tooMany],
            [2, 'f-notes', 'Describe the issue in the notes.', this.needsNotes && !t(f.notes)],
            [3, 'f-as', 'Choose your account specialist.', !f.as],
            [3, null, this.confirm ? 'You changed the order number or the pieces, so add a photo or PDF as proof.' : 'Add at least one photo or PDF as proof.', this.noProof],
        ].find((x) => x[3] && (!this.wiz || x[0] <= this.stepNo));
    },

    back() {
        this.err = '';
        this.stepNo = Math.max(1, this.stepNo - 1);
        scrollTo(0, 0);
    },

    async send() {
        if (this.busy) return;
        if (this.raMatch) return dispatchEvent(new CustomEvent('go', { detail: `/my-requests/${this.raMatch.id}/confirm` }));
        if (this.mine) {
            const m = this.problem();
            if (m) {
                if (this.wiz) this.stepNo = m[0];
                this.err = m[2];
                if (m[1]) this.focusField(m[1]);
                return;
            }
            if (this.wiz && this.stepNo < 3) {
                this.stepNo++;
                return scrollTo(0, 0);
            }
        } else if (!this.addNew && !this.picked) return (this.err = 'Pick the customer from the list, or add a new one.');
        else if (!this.f.as) return (this.err = 'Choose the account specialist from the list.'); // before a new customer is saved
        else if (this.tooMany) return (this.err = this.tooMany);
        if (this.noProof) return (this.err = 'Add at least one photo or PDF as proof.');
        this.busy = true;
        this.err = '';
        this.done = null;
        this.pop = 'busy';
        this.$refs.pop.showModal();
        const started = Date.now();
        await this.file();
        if (!this.pop) return; // signed out: on the way to the login page
        await wait(Math.max(0, 700 - (Date.now() - started))); // long enough to see it working
        this.finish();
    },

    // Filed, but some photos did not go: the modal offers another try (only for those) or to carry on without them
    finish() {
        this.pop = !this.done ? 'no' : this.failed ? 'part' : 'ok';
        this.busy = false;
    },

    async retry() {
        this.busy = true;
        this.err = '';
        this.pop = 'busy';
        await this.upload();
        if (this.pop) this.finish();
    },

    // Close the modal. After a success the form starts again, ready for the next one.
    closePop() {
        this.$refs.pop.close();
    },

    popClosed() {
        if (this.pop === 'ok' && this.fix) return dispatchEvent(new CustomEvent('go', { detail: `${this.mine ? '/my-requests' : '/requests'}/${this.id}` }));
        if (this.fix && this.pop === 'part') return dispatchEvent(new CustomEvent('go', { detail: `${this.mine ? '/my-requests' : '/requests'}/${this.id}` })); // sent again; skipped photos stay out
        if (this.pop === 'ok' || this.pop === 'part') this.reset();
        this.pop = null;
    },

    // Send the photos that are not saved yet, one a call. A failed one stays in the list for retry().
    async upload() {
        const todo = this.files.filter((p) => !p.saved);
        let n = this.files.length - todo.length;
        this.failed = 0;
        for (const p of todo) {
            this.up = `Sending photo ${++n} of ${this.files.length}`;
            const form = new FormData();
            form.append('file', p.blob, p.name);
            try {
                const r = await call('POST', `${this.mine ? '/api/my' : '/api'}/requests/${this.filedId}/photos`, form);
                if (!r) return (this.pop = null); // signed out
                if (r.ok) p.saved = true;
                else {
                    this.failed++;
                    this.err = say(r);
                }
            } catch {
                this.failed++;
                this.err = 'No connection. Try again.';
            }
        }
        this.up = '';
    },

    async file() {
        try {
            const f = this.f;
            // the customer first. Not again when only the claim was wrong and they send it a second time
            const key = f.name.trim() + '|' + f.email.trim().toLowerCase();
            this.up = '';
            if (this.mine) {
                this.who = { key, id: null, name: this.opts.name }; // the customer is the one signed in
            } else if (this.picked?.id) {
                this.who = { key, id: this.picked.id, name: this.picked.name }; // from the list: nothing to make
            } else if (this.who?.key !== key) {
                const c = await call('POST', '/api/customers', { name: f.name, email: f.email });
                if (!c) return (this.pop = null);
                if (!c.ok) return (this.err = say(c));
                this.who = { key, id: c.data.customer.id, name: c.data.customer.name };
            }

            const api = this.mine ? '/api/my' : '/api';
            // the files marked to remove go first, while the request is still returned (slice 4d-3)
            for (const p of this.kept.filter((k) => k.gone)) {
                const d = await call('DELETE', `${api}/requests/${this.id}/photos/${p.id}`);
                if (!d) return (this.pop = null);
                if (!d.ok) return (this.err = say(d));
                this.kept = this.kept.filter((k) => k !== p);
            }
            const r = await call('POST', this.fix ? `${api}/requests/${this.id}/${this.confirm ? 'confirm' : 'fix'}` : `${api}/requests`, {
                ...(this.mine ? {} : { customer_id: this.who.id }),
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
            this.done = { id: r.data.request.id, ticket: this.fix ? this.ticket : r.data.request.ticket_no, customer: this.who.name };
            if (!this.fix || this.files.length) {
                this.filedId = r.data.request.id; // a fix may add photos too (slice 33c, staff since 4d-3)
                await this.upload();
            }
        } catch {
            this.err = 'No connection. Try again.';
        }
    },
}));
