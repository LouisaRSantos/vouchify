/*
 * Find (slice 29, docs/design.md, Layout and navigation): requests by DR, VR number (the ticket), order or customer, from
 * the phone's egg (the `finder` dialog) and from the desktop page search (shell.js, via `lookup`). Both ask
 * GET /api/requests/find?q= (2 queries, 8 results) and open a result as the full request page.
 */

// the status chip colours of the Requests list (`.st` and `.s-*` live in shell.css, so every screen has them)
const CHIPS = { filed: 'review', returned: 'returned', endorsed: 'logistics', approved: 'logistics', issued: 'issued', used: 'used', rejected: 'closed', covered: 'closed' };
export const chip = (stage) => 's-' + (CHIPS[stage] ?? 'review');

/** A debounced, abortable search: `const ask = lookup((items) => ...); ask('maria')`. A newer ask cancels the one before it; `ask.stop()` cancels without asking. */
export function lookup(set) {
    let timer;
    let ctl;
    const ask = (q, wait = 200) => {
        ask.stop();
        timer = setTimeout(async () => {
            ctl = new AbortController();
            try {
                const res = await fetch('/api/requests/find?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' }, signal: ctl.signal });
                if (res.status === 401 || res.status === 419) return location.assign('/login');
                if (res.ok) set((await res.json()).items);
            } catch {} // aborted by a newer search, or offline: the list stays as it was
        }, wait);
    };
    ask.stop = () => {
        clearTimeout(timer);
        ctl?.abort();
    };

    return ask;
}

// the last searches, kept in this browser only (no query)
const KEY = 'vouchify-recent';
const recent = () => {
    try {
        const r = JSON.parse(localStorage.getItem(KEY));
        return Array.isArray(r) ? r.filter((x) => typeof x === 'string').slice(0, 5) : [];
    } catch {
        return [];
    }
};

export const finder = () => ({
    q: '',
    items: [],
    loaded: false, // the first answer is in (so "No request matches that" never flashes before it)
    i: 0, // the row the arrow keys are on
    recent: recent(),
    ask: null,
    chip,

    init() {
        this.ask = lookup((items) => {
            this.items = items;
            this.loaded = true;
            this.i = 0;
        });
    },

    // "Waiting for you, then recent" when something needs this person, else "Recent"
    get heading() {
        return this.items.some((r) => r.waiting) ? 'Waiting for you, then recent' : 'Recent';
    },

    open() {
        const d = this.$refs.dlg;
        if (d.open) return;
        this.q = '';
        this.items = [];
        this.loaded = false;
        this.recent = recent();
        this.ask('', 0);
        d.showModal();
        this.$refs.q.focus();
    },

    type() {
        this.ask(this.q.trim());
    },

    refind(q) {
        this.q = q;
        this.ask(q, 0);
        this.$refs.q.focus();
    },

    // a search is remembered once it led to a request
    remember() {
        const q = this.q.trim();
        if (!q) return;
        try {
            localStorage.setItem(KEY, JSON.stringify([q, ...recent().filter((x) => x.toLowerCase() !== q.toLowerCase())].slice(0, 5)));
        } catch {}
    },

    key(e) {
        const n = this.items.length;
        if (/^Arrow(Up|Down)$/.test(e.key) && n) {
            e.preventDefault();
            this.i = (this.i + (e.key === 'ArrowDown' ? 1 : -1) + n) % n;
            this.$nextTick(() => this.$refs.dlg.querySelector('[aria-selected=true]')?.scrollIntoView({ block: 'nearest' }));
        } else if (e.key === 'Enter' && this.items[this.i]) {
            e.preventDefault();
            this.remember();
            this.$refs.dlg.close();
            dispatchEvent(new CustomEvent('go', { detail: `/requests/${this.items[this.i].id}` }));
        }
    },
});
