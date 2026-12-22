import Alpine from 'alpinejs';
import { call, say } from './http.js';

/*
 * File a request, for a customer (staff with requests.add). With { fix: true } (/requests/{id}/fix) it is the same form
 * for a returned request: filled from GET /api/requests/{id}, and Resend posts to /api/requests/{id}/fix.
 * The Blade page carries no data; this reads
 * GET /api/requests/options. The customer is picked from a search box (GET /api/requests/customers?q=, slice 4e) and the email
 * follows; "Add a new customer" turns name and email into typed fields, and on Send they are made (POST /api/customers, found by
 * email if they exist). Then it files the request (POST /api/requests). A modal shows it happening: an animated egg while sending, then
 * success (the ticket) or the error. Loaded before shell.js (see the @push in file.blade.php).
 */
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const blank = () => ({ order: '', dr: '', date: '', pcs: '', name: '', email: '', issue: null, as: '', notes: '' });
// the order a typed count marks the eggs in, spread over the tray (the prototype's HITS)
const HITS = Array.from({ length: 30 }, (_, i) => i).sort((a, b) => ((a * 7) % 30) - ((b * 7) % 30));
const MAX_FILES = 6; // the same as RequestPhotoController::MAX
const MAX_BYTES = 2 * 1024 * 1024;

// A photo, scaled down so the DR text stays readable and the file stays small. Always saved as a JPEG.
async function shrink(file) {
    const bmp = await createImageBitmap(file);
    const k = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
    const c = Object.assign(document.createElement('canvas'), { width: Math.round(bmp.width * k), height: Math.round(bmp.height * k) });
    const g = c.getContext('2d');
    g.fillStyle = '#fff'; // a PNG's see-through parts would turn black
    g.fillRect(0, 0, c.width, c.height);
    g.drawImage(bmp, 0, 0, c.width, c.height);
    bmp.close();
    return new Promise((ok, no) => c.toBlob((b) => (b ? ok(b) : no()), 'image/jpeg', 0.8));
}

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
    cq: '', // what is typed in the customer search
    picked: null, // the customer chosen from the list: { id, name, email, store_code } (id is null for the one a returned request already has)
    addNew: false, // typing a customer that is not in the list yet
    hits: [], // the search results (up to 8)
    cOpen: false, // the list is showing
    cI: 0, // the highlighted result
    cDone: false, // a search has answered (the list may show "no match")
    cSeq: 0, // the newest search wins
    cTimer: 0,
    files: [], // the proof: { name, blob, url, pdf, saved } (a new request only; fixing a returned one adds photos in a later slice)
    over: false, // a file is being dragged over the drop area
    filedId: null, // the request once it is filed, so a retry only sends the photos that did not go
    up: '', // "Sending photo 2 of 3"
    failed: 0, // photos that did not upload
    full: 0, // egg tray: full trays before the one in view
    hit: [], // egg tray: the eggs marked on the one in view (0 to 29)

    async init() {
        this.$watch('f.pcs', () => this.sync());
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
        this.picked = { id: null, name: r.customer, email: r.email, store_code: null }; // already a customer; found again by email when sent
    },

    reset() {
        const as = this.f.as;
        this.f = { ...blank(), issue: this.opts.issue_types[0]?.id ?? null, as: as || (this.opts.specialists.some((s) => s.id === this.opts.me) ? this.opts.me : '') };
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
            if (this.files.length >= MAX_FILES) return (this.err = `You can add up to ${MAX_FILES} files.`);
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

    async send() {
        if (this.busy) return;
        if (!this.addNew && !this.picked) return (this.err = 'Pick the customer from the list, or add a new one.');
        if (!this.fix && !this.files.length) return (this.err = 'Add at least one photo or PDF as proof.');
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
        if (this.pop === 'ok' && this.fix) return dispatchEvent(new CustomEvent('go', { detail: `/requests/${this.id}` }));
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
                const r = await call('POST', `/api/requests/${this.filedId}/photos`, form);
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
            if (this.picked?.id) {
                this.who = { key, id: this.picked.id, name: this.picked.name }; // from the list: nothing to make
            } else if (this.who?.key !== key) {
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
            if (!this.fix) {
                this.filedId = r.data.request.id;
                await this.upload();
            }
        } catch {
            this.err = 'No connection. Try again.';
        }
    },
}));
