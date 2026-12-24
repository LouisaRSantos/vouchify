import Alpine from 'alpinejs';
import { call, drivePhoto, say } from './http.js';
import { startPulse } from './pulse.js';

/*
 * The request screen (docs/design.md, Request screen). The Blade page carries no data: the id comes from the address and
 * this reads GET /api/requests/{id} (the request and its BOS check) and GET /api/requests/{id}/history (the events and the
 * Previous / Next position) at the same time. Read-only: the review buttons come with slice 6c.
 * Loaded before shell.js (see the @push in request.blade.php): components must exist before Alpine starts.
 */
const chips = { filed: 'review', returned: 'returned', endorsed: 'logistics', approved: 'logistics', issued: 'issued', used: 'used', rejected: 'closed', covered: 'closed' };
const when = new Intl.DateTimeFormat('en-PH', { timeZone: 'Asia/Manila', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
const dayFmt = new Intl.DateTimeFormat('en-PH', { timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric' }); // a date, not a moment
const money = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); // display only; the server does the sums

// How far along each stage is on the 4 eggs: Filed, Account specialist, Logistics, Voucher sent.
const AT = { filed: 1, returned: 1, endorsed: 2, approved: 3, issued: 3, used: 3, rejected: 0, covered: 0 };

// What an event reads like in the history: "Paolo filed this request". Unknown actions show their own name.
const WHAT = {
    filed: 'filed this request',
    erp_checked: 'checked this against BOS',
    fixed: 'fixed and resent this request',
    returned: 'returned this to the customer',
    endorsed: 'endorsed this to Logistics',
    approved: 'approved this',
    sent_back: 'sent this back to the account specialist',
    reopened: 'reopened this request',
    rejected: 'closed this request',
    covered: 'closed this, covered by another request',
    email_resent: 'sent the voucher email again',
};
// Beside the BOS code on the Customer row: whether it is one of this customer's codes (slice 15b)
// whose order the DR is on (QA-07)
const OWNER_NOTE = { own: 'On this customer’s order', other: 'On another customer’s order', unknown: 'Not on their orders yet' };
const CODE_NOTE = { unconfirmed: ' (not confirmed yet)', unmapped: ' (customer has no code yet)', mismatch: ' (not one of this customer’s codes)' };
const KIND = { filed: 'ok', approved: 'ok', returned: 'no', sent_back: 'no', rejected: 'no' };

// the ready-made remarks (GET /api/requests/reasons), asked once for all the screens on this page
let reasonList;

const peso = (v) => '₱' + money.format(Number(v));
const day = (d) => (d ? dayFmt.format(new Date(d)) : '');

// The full page (x-data="request": the id is in the address) or the popup on the Requests list (request({ pop: true }):
// the list asks for a request with the "rq-open" event, and Previous / Next swap the content in place).
Alpine.data('request', (opt = {}) => ({
    pop: !!opt.pop,
    mine: !!opt.mine, // a customer's own request (slice 31b): their endpoints and their words, no BOS, no review panel
    r: null, // the request, once loaded
    events: null,
    photos: null, // the proof files: null while loading, then [{ id, name, pdf, url }]
    view: null, // the photo open in the viewer
    z: 1, rot: 0, fit: 1, px: 0, py: 0, // the viewer's zoom (1 to 4), rotation in degrees, fit for a turned photo, pan in px
    pts: new Map(), // the fingers or mouse on the photo, for drag and pinch
    moved: false, // the last press dragged, so its click does not close the viewer
    nav: null, // { newer, older, pos, total }
    gone: false,
    err: '',
    id: Number(location.pathname.match(/requests\/(\d+)/)?.[1]),
    seq: 0, // the newest ask wins: a slow answer for the request just stepped away from is dropped
    from: 0, // the egg the bar starts from: 0 on opening, the old stage after an action
    amount: '', // the review panel
    remarks: '',
    reason: '',
    reasons: [],
    closeWhy: '', // the reason for rejecting
    busy: false,
    msg: '',
    sent: false, // a resend was queued from this screen

    init() {
        if (!this.pop) this.load();
        if (!this.mine) startPulse(); // /api/pulse is staff only: on a customer it would be a 401 and the login page
        this.onPulse = (e) => e.detail?.pulse && this.refresh();
        addEventListener('rq-changed', this.onPulse);
    },

    destroy() {
        removeEventListener('rq-changed', this.onPulse);
    },

    // the endpoints this screen reads: staff see everything they may, a customer only their own (the server words it for them)
    get api() {
        return this.mine ? '/api/my/requests' : '/api/requests';
    },

    show(id) {
        this.$el.showModal();
        this.go(id);
    },

    // from: the egg to move on from (after an action the bar continues from where it was; opening starts at the first egg)
    async load(from = 0) {
        const seq = ++this.seq;
        this.r = this.nav = this.events = this.photos = null;
        this.from = from;
        this.gone = false;
        this.err = '';
        this.msg = '';
        this.sent = false;
        this.remarks = this.reason = this.closeWhy = '';
        // the proof is asked for at the same time but never holds the screen up: it fills in when it arrives
        const files = call('GET', `${this.api}/${this.id}/photos`);
        const [a, b] = await Promise.all([call('GET', `${this.api}/${this.id}`), call('GET', `${this.api}/${this.id}/history`)]);
        if (!a || !b || seq !== this.seq) return; // signed out (sent to the login page), or a newer ask is running
        if (a.status === 404) return (this.gone = true);
        if (!a.ok) return (this.err = 'Could not load this request. Reload the page.');
        this.r = a.data.request;
        this.amount = Number(this.r.check?.amount) > 0 ? this.r.check.amount : '';
        if (this.can('return') || this.can('send_back')) this.loadReasons();
        if (!this.pop) document.title = `${this.r.ticket} · Vouchify`;
        this.nav = this.mine ? a.data.nav : b.ok ? b.data.nav : null; // a customer's position comes with the request (2 queries each)
        this.events = b.ok ? this.mapEvents(b.data.events) : [];
        files.then((c) => {
            if (seq !== this.seq) return;
            this.photos = c?.ok ? c.data.photos : [];
            this.photos.filter((p) => p.drive).forEach(drivePhoto); // old form photos come from Google Drive (slice 12c)
        });
    },

    // A photo opens in the viewer; a PDF is a plain link that opens in a new tab
    open(e, p) {
        if (p.drive && !p.ready) return e.preventDefault(); // an old Drive photo still on its way (slice 12c)
        if (p.pdf) return;
        e.preventDefault();
        this.view = p;
        this.resetPic();
        this.$refs.lb.showModal();
    },

    // The photos the viewer steps through: pictures that are on screen (no PDF, no Drive photo still on its way)
    get pics() {
        return (this.photos ?? []).filter((p) => !p.pdf && (!p.drive || p.ready));
    },

    step(d) {
        const n = this.pics.length;
        if (n > 1) this.view = this.pics[(this.pics.indexOf(this.view) + d + n) % n];
        this.resetPic();
    },

    // The viewer's zoom, rotate and download (2026-12-23). Steps 100, 150, 200, 300, 400 %; a turned photo is scaled to still fit.
    resetPic(turn = true) {
        this.z = 1;
        this.px = this.py = 0;
        if (turn) (this.rot = 0), (this.fit = 1);
    },

    zoomTo(z) {
        this.z = Math.min(4, Math.max(1, z));
        if (this.z === 1) this.px = this.py = 0;
    },

    zoom(d) {
        const steps = [1, 1.5, 2, 3, 4];
        this.zoomTo(d > 0 ? steps.find((s) => s > this.z + 0.01) ?? 4 : steps.findLast((s) => s < this.z - 0.01) ?? 1);
    },

    rotate() {
        this.rot += 90;
        this.px = this.py = 0;
        this.fitPic();
    },

    fitPic() {
        const i = this.$refs.pic, s = this.$refs.stage;
        if (!i || !s) return;
        const c = getComputedStyle(s), w = s.clientWidth - parseFloat(c.paddingLeft) - parseFloat(c.paddingRight), h = s.clientHeight - parseFloat(c.paddingTop) - parseFloat(c.paddingBottom);
        this.fit = this.rot % 180 ? Math.min(w / i.offsetHeight, h / i.offsetWidth) : 1; // a turned photo fills the screen as an upright one would
    },

    // on the window, so the keys work wherever focus is while the viewer is open
    keys(e) {
        if (!this.$refs.lb?.open || e.ctrlKey || e.metaKey || e.altKey) return;
        const k = { ArrowLeft: () => this.step(-1), ArrowRight: () => this.step(1), '+': () => this.zoom(1), '=': () => this.zoom(1), '-': () => this.zoom(-1), 0: () => this.resetPic(), r: () => this.rotate(), R: () => this.rotate() }[e.key];
        if (k) e.preventDefault(), k();
    },

    // the press was on the photo itself (the stage holds the pointer while it is down, so events land on the stage)
    onPic(e) {
        const r = this.$refs.pic?.getBoundingClientRect();
        return !!r && e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
    },

    // a click on the dark around the photo closes the viewer; not on the photo, and not at the end of a drag
    outside(e) {
        return (e.target === this.$refs.lb || e.target === this.$refs.stage) && !this.moved && !this.onPic(e);
    },

    // drag to move a zoomed photo; two fingers pinch to zoom
    down(e) {
        if (e.target !== this.$refs.pic) return;
        this.$refs.stage.setPointerCapture(e.pointerId);
        this.pts.set(e.pointerId, { x: e.clientX, y: e.clientY });
        this.moved = false;
        this.pinch = null;
    },

    move(e) {
        const last = this.pts.get(e.pointerId);
        if (!last) return;
        this.pts.set(e.pointerId, { x: e.clientX, y: e.clientY });
        if (this.pts.size === 2) {
            const [a, b] = [...this.pts.values()], d = Math.hypot(a.x - b.x, a.y - b.y);
            this.pinch ??= { d, z: this.z };
            this.zoomTo((this.pinch.z * d) / this.pinch.d);
        } else if (this.z > 1) {
            this.px += e.clientX - last.x;
            this.py += e.clientY - last.y;
        }
        if (Math.abs(e.clientX - last.x) + Math.abs(e.clientY - last.y) > 2) this.moved = true;
    },

    up(e) {
        this.pts.delete(e.pointerId);
        if (this.pts.size < 2) this.pinch = null;
        setTimeout(() => (this.moved = false)); // after this press's click
    },

    // the saved file's name: an upload keeps its own; an old Drive photo is named after the request
    dlName() {
        if (!this.view) return '';
        return this.view.drive ? `${this.r?.ticket ?? 'photo'}-photo-${this.pics.indexOf(this.view) + 1}.jpg` : this.view.name;
    },

    mapEvents: (events) => events.map((e) => ({
        who: e.who,
        what: e.what ?? WHAT[e.action] ?? e.action.replaceAll('_', ' '), // a customer's events arrive already worded
        k: KIND[e.action] ?? '',
        note: e.note,
        at: e.at,
    })),

    // Something changed somewhere (the poll, see pulse.js): read this request again without the skeleton, and keep
    // what is typed in the review panel. Not while an action runs or the popup is closed; a newer load() wins.
    async refresh() {
        if (this.busy || !this.r || (this.pop && !this.$el.open)) return;
        const seq = this.seq;
        const [a, b] = await Promise.all([call('GET', `${this.api}/${this.id}`), call('GET', `${this.api}/${this.id}/history`)]);
        if (!a || !b || seq !== this.seq || this.busy) return;
        if (a.status === 404) return (this.gone = true); // no longer visible to this person
        if (!a.ok) return;
        const was = this.r.stage;
        this.from = this.at; // the bar continues from where it was
        this.r = a.data.request;
        if (b.ok) {
            this.nav = this.mine ? a.data.nav : b.data.nav;
            this.events = this.mapEvents(b.data.events);
        }
        if (was !== this.r.stage) this.msg = `This request just moved to “${this.r.status}”.`;
    },

    async loadReasons() {
        reasonList ??= call('GET', '/api/requests/reasons', undefined, { keep: true }).then((r) => (r?.ok ? r.data.reasons : []));
        this.reasons = await reasonList;
    },

    can(action) {
        return !!this.r?.actions?.includes(action);
    },

    // 615, 615.3 and 615.33, above 0: what the server accepts
    get amountOk() {
        return /^\d{1,10}(\.\d{1,2})?$/.test(this.amount.trim()) && Number(this.amount) > 0;
    },

    async act(action, confirmed = false) {
        if (this.busy) return;
        this.busy = true;
        this.msg = '';
        const body = { action };
        if (action === 'approve') Object.assign(body, { amount: this.amount.trim(), from: this.r.stage, confirmed }); // an RA request is approved from `filed`
        if (action === 'return' || action === 'send_back') body.remarks = this.remarks.trim();
        if (action === 'reject') Object.assign(body, { remarks: this.closeWhy.trim(), from: this.r.stage }); // it can be rejected from several stages
        const r = await call('POST', `/api/requests/${this.id}/review`, body);
        this.busy = false;
        if (!r) return;
        if (!r.ok) {
            // the server asks first about an unusual amount (QA-13); a yes sends the same amount again
            if (r.data.confirm) return confirm(r.data.message) ? this.act(action, true) : undefined;
            const msg = say(r);
            if (r.status === 409 || r.status === 404) await this.load(this.at); // someone moved it first: show where it is now
            this.msg = msg;
            // it is under the whole panel, often off the screen; x-show shows it on the next frame
            this.$nextTick(() => requestAnimationFrame(() => this.$refs.msg?.scrollIntoView({ block: 'center' })));
            return;
        }
        // the list and the Dashboard behind this screen read again; this screen reads again and the eggs move on
        dispatchEvent(new CustomEvent('rq-changed', { detail: { id: this.id } }));
        this.load(this.at);
    },

    // Slice 18b: the server queues the mail; it goes out within a minute
    async resend() {
        if (this.busy) return;
        this.busy = true;
        this.msg = '';
        const r = await call('POST', `/api/requests/${this.id}/resend`, {});
        this.busy = false;
        if (!r) return;
        if (!r.ok) return (this.msg = say(r));
        this.sent = true;
        this.refresh();
    },

    // Slice 10b: keep this request and close the other one on the same DR ("covered by" this one)
    async coverOther() {
        if (this.busy) return;
        this.busy = true;
        this.msg = '';
        const r = await call('POST', `/api/requests/${this.id}/cover`, { other: this.r.other.id });
        this.busy = false;
        if (!r) return;
        if (!r.ok) {
            const msg = say(r);
            await this.load(this.at);
            this.msg = msg;
            return;
        }
        dispatchEvent(new CustomEvent('rq-changed', { detail: { id: this.id } }));
        this.load(this.at);
    },

    go(id) {
        if (!id) return;
        if (this.pop) {
            this.id = id;
            this.load();
        } else {
            dispatchEvent(new CustomEvent('go', { detail: `${this.mine ? '/my-requests' : '/requests'}/${id}` }));
        }
    },

    chip: (stage) => 's-' + (chips[stage] ?? 'review'),
    when: (iso) => (iso ? when.format(new Date(iso)) : ''),
    day,
    peso,

    get headline() {
        const word = { breakages: 'broken', returned_breakages: 'broken', underserved: 'short' }[this.r.issue_code] ?? 'with another issue';
        return `${this.mine ? '' : this.r.customer + ', '}${this.r.pcs} ${this.r.pcs === 1 ? 'pc' : 'pcs'} ${word}`;
    },

    get at() {
        return AT[this.r?.stage] ?? 1;
    },

    // where the bar starts: never past where it ends (a request sent back moves to an earlier egg)
    get start() {
        return Math.min(this.from, this.at);
    },

    // the bar keeps moving while someone still has to act on the open stage
    get working() {
        return ['filed', 'endorsed'].includes(this.r?.stage);
    },

    get steps() {
        const s = this.r.stage;
        const at = this.at;
        const r = this.r;
        // a customer's labels follow the prototype: the system approved it alone, or the RA started it (no Logistics step when the account specialist approved alone)
        const labels = this.mine
            ? [r.source === 'ra' ? 'Created from RA' : 'Filed', s === 'returned' ? 'Returned to customer' : r.auto ? 'Delivery found' : 'Account specialist', r.auto ? 'Approved' : r.skipped ? 'Amount set' : 'Logistics', s === 'used' ? 'Voucher used' : 'Voucher sent']
            : ['Filed', s === 'returned' ? 'Returned to customer' : 'Account specialist', 'Logistics', 'Voucher sent'];
        const icons = ['ok', s === 'returned' ? 'returned' : 'review', 'logistics', 'issued'];

        return labels.map((label, i) => ({
            label,
            icon: icons[i],
            on: i <= at,
            cur: i === at,
            now: i === at && this.working,
            bad: s === 'returned' && i === 1,
            w: i <= this.start ? 0 : Math.max(0, (i - this.start) / (at - this.start || 1)), // when the bar reaches this egg, for its pop-in
        }));
    },

    // The BOS card (staff only: customers never see BOS, docs/rules.md). Null until there is something to say.
    get bos() {
        const c = this.r?.check;
        if (!c || this.r.source === 'import') return null; // an imported request is never checked against BOS

        const found = c.pcs_bos !== null;
        // a customer's claim that does not hold its delivery yet: the account specialist's endorsement makes it theirs
        const confirms = !c.holds && this.r.source === 'customer' && ['filed', 'returned'].includes(this.r.stage);
        const owner = c.owner && {
            label: 'Order',
            a: this.r.order ?? '—',
            b: OWNER_NOTE[c.owner] + (c.owner === 'unknown' && confirms ? '. Endorsing confirms it is theirs.' : ''),
            ok: { own: true, other: false }[c.owner] ?? null,
        };
        const base = { lines: c.lines, rows: owner ? [owner] : null };

        if (c.status === 'pending') return { ...base, cls: 'bad', title: 'Waiting for the BOS check', text: 'It runs every minute. Reload in a moment.' };
        if (!found) {
            return { ...base, cls: 'bad', title: 'Not in BOS', text: 'BOS does not have this DR. The DR may be wrong, or BOS has not synced it yet. It is checked again on the schedule.' };
        }

        const rows = [
            { label: 'Affected', a: `${this.r.pcs} pcs`, b: `${c.pcs_bos} pcs`, ok: this.r.pcs === c.pcs_bos },
            { label: 'Customer', a: this.r.email, b: c.code ? `${c.code}${CODE_NOTE[c.code_status] ?? ''}` : '—', ok: null },
            { label: 'Delivered', a: day(this.r.delivered), b: c.delivered ? day(c.delivered) : '—', ok: c.delivered ? this.r.delivered === c.delivered : null },
            ...(owner ? [owner] : []),
        ];
        const ok = c.status === 'ok';
        // Neither blocks the check, but a green card beside a red cross reads wrong.
        const notTheirs = ok && c.owner === 'other';
        const dateOff = ok && c.delivered && this.r.delivered !== c.delivered;

        return {
            ...base,
            rows,
            cls: ok && !dateOff && !notTheirs ? '' : 'bad',
            title: notTheirs ? 'Pieces match, but it is another customer’s delivery' : dateOff ? 'Pieces match, but the delivery date is different' : ok ? 'Matches BOS' : c.status === 'price_check' ? 'Matches BOS, but the price needs a look' : 'Doesn’t match BOS',
            text: notTheirs
                ? 'The pieces are the same as the returns BOS holds for this DR, but the DR is on another customer’s order.'
                : dateOff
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

    // The note above the details: what staff wrote when they returned it, or when Logistics sent it back
    get banner() {
        if (!this.r?.remarks) return null;
        if (this.mine) return { title: this.r.stage === 'returned' ? 'Needs a fix from you' : 'Closed' };
        if (this.r.stage === 'returned') return { title: 'Returned to customer' };
        if (this.r.stage === 'filed') return { title: 'Sent back by Logistics' };
        if (this.r.stage === 'rejected') return { title: 'Rejected' };

        return null;
    },

    // Approved, but the voucher could not be made: why, in the job's own words (staff only; a customer's screen never gets it)
    get noVoucher() {
        const n = this.r?.no_voucher;
        return n ? `${n.why} ${n.again ? 'Vouchify tries again by itself, at least every hour.' : 'It is not tried again. An admin can reject this request.'}` : null;
    },

    // A customer's request that the RA started (slice 31b, the prototype's note): nothing for them to do
    get raNote() {
        const r = this.r;
        if (!this.mine || r?.source !== 'ra' || r.stage !== 'filed') return null;

        return { title: 'We started this one for you', text: `Your delivery record shows ${r.pcs} ${r.pcs === 1 ? 'pc' : 'pcs'} affected. ${r.specialist ?? 'Your account specialist'} is checking it, so there’s nothing you need to do.` };
    },

    // The side panel: what to do when the person may act, else where the request stands.
    get panel() {
        const r = this.r;
        if (!r) return { title: '', text: '' };
        if (this.mine) {
            const who = r.specialist ?? 'Your account specialist';
            const text = {
                filed: `${who} checks the details and proof next.`,
                returned: 'Read the note above. Once it is fixed and sent again, we check it again.',
                endorsed: 'Logistics checks the delivery and sets the voucher amount next.',
                approved: `Approved${r.amount_approved ? ' for ' + peso(r.amount_approved) : ''}. We are making your voucher now.`,
                issued: `Your ${r.amount_approved ? peso(r.amount_approved) + ' ' : ''}voucher is ready. We emailed you the code.`,
                used: r.used_order ? `You used this voucher on order ${r.used_order}.` : 'You used this voucher.',
                rejected: 'We closed this request.',
                covered: 'We closed this request because another one covers the same delivery.',
            }[r.stage];

            return { title: r.stage === 'returned' ? 'Needs a fix from you' : r.status, text };
        } // nothing is open yet: the popup and this page's shell draw it once before a request loads
        if (r.source === 'import' && ['filed', 'returned', 'endorsed', 'approved'].includes(r.stage)) {
            return { title: 'From the old sheet', text: 'View only here. Its status follows the sheet.' };
        }
        if (this.can('fix')) return { title: 'Fix and send again', text: 'Update what was asked for. Everything else you entered is kept.' };
        if (this.can('reopen')) return { title: 'Closed', text: 'This request was rejected. Reopen it to send it back to the account specialist.' };
        if (this.can('approve') && r.source === 'ra') {
            return { title: 'Approve the voucher', text: 'This came from the RA app, so you approve it and Logistics is not needed. Change the amount if the voucher should be different.' };
        }
        if (this.can('endorse')) return { title: 'Verify this request', text: 'Endorse it to Logistics if it is right, or return it to the customer with remarks.' };
        if (this.can('approve')) {
            return { title: 'Approve the voucher', text: Number(r.check?.amount) > 0 ? 'The amount comes from BOS. Change it if the voucher should be different.' : 'BOS has no amount for this request. Enter the voucher amount.' };
        }
        if (r.you_endorsed) return { title: r.status, text: 'You endorsed this one, so someone else in Logistics must approve it.' };

        const who = this.r.specialist ?? 'The account specialist';
        const text = {
            filed: `${who} checks the details and proof next.`,
            returned: 'Waiting for the customer to fix the request and send it again.',
            endorsed: 'Logistics checks the DR and sets the voucher amount next.',
            approved: `Approved for ${r.amount_approved ? peso(r.amount_approved) : 'the amount'}. ${r.no_voucher ? 'Its voucher could not be made yet.' : 'The voucher is created next.'}`,
            issued: 'The voucher is ready for the customer.',
            used: 'The customer used the voucher.',
            rejected: 'This request was closed.',
            covered: `This request was closed because ${r.covered_by?.ticket ?? 'another request'} covers the same delivery.`,
        }[this.r.stage];

        return { title: this.r.status, text };
    },
}));
