import Alpine from 'alpinejs';
import { call, say } from './http.js';
import { ICONS, PERSON } from './roleicons.js';

/*
 * Roles (slice 22a; prototype-v2 rolesPage2, rSync). The Blade page carries no data: this reads GET /api/roles (the pages of
 * config/roles.php, every role with its grants) and saves one box at a time with PUT /api/roles/{role}/permissions/{code}.
 * Search, the page count and the compare table all run here from that one answer. Loaded before shell.js (see roles.blade.php).
 */
const PAGE = {
    dashboard: 'M5.500 4h3.500A1.500 1.500 0 0 1 10.500 5.500v6A1.500 1.500 0 0 1 9 13H5.500A1.500 1.500 0 0 1 4 11.500v-6A1.500 1.500 0 0 1 5.500 4zM15 11h3.500a1.500 1.500 0 0 1 1.500 1.500v6a1.500 1.500 0 0 1-1.500 1.500H15a1.500 1.500 0 0 1-1.500-1.500v-6A1.500 1.500 0 0 1 15 11z',
    requests: 'M7 3.500h7l5 5V18.500a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-13a2 2 0 0 1 2-2zM14 3.500v5h5M9 13h6M9 16.500h4',
    vouchers: 'M4.500 6.500h15A1.500 1.500 0 0 1 21 8v1.800a2.250 2.250 0 0 0 0 4.400V16a1.500 1.500 0 0 1-1.500 1.500h-15A1.500 1.500 0 0 1 3 16v-1.800a2.250 2.250 0 0 0 0-4.400V8a1.500 1.500 0 0 1 1.500-1.500zM14.500 7v1.500M14.500 11v2M14.500 15.500V17',
    customers: PERSON,
    ras: 'M3.500 8 12 4l8.500 4v8.500L12 20.500l-8.500-4zM3.500 8l8.500 4 8.500-4M12 12v8.500',
    items: 'M12 3c4 0 7 6 7 10.500a7 7 0 0 1-14 0C5 9 8 3 12 3z',
    issues: 'M12 4 3 19.500h18zM12 10v4M12 17v.01',
    reasons: 'M9 5 4 10l5 5M4 10h10a5 5 0 0 1 0 10h-3',
    settings: 'M4 7h9M17 7h3M4 17h3M11 17h9M15 4.500v5M9 14.500v5',
    users: 'M9 11a3.5 3.5 0 1 0-.01 0M2.500 20c0-4 3-6 6.500-6s6.500 2 6.500 6M16 4.500a3.500 3.500 0 0 1 0 6.500M18 14c2.500.700 3.500 3 3.500 6',
    roles: 'M12 3l7.500 3v5.500c0 4.700-3.200 8.300-7.500 9.700-4.300-1.400-7.500-5-7.500-9.700V6zM9 12l2.200 2.200L15.500 10',
    logs: 'M12 7v5l3 2M12 3a9 9 0 1 0 .01 0',
};
const WORD = { view: 'View', add: 'Add', edit: 'Edit' };

Alpine.data('roles', () => ({
    groups: [],
    roles: null, // null while loading
    can: { edit: false },
    sel: null, // the role shown
    q: '', // the search box
    msg: '',
    timer: null,

    async init() {
        const r = await call('GET', '/api/roles');
        if (!r) return;
        if (!r.ok) return this.say('Could not load the roles. Reload the page.');
        ({ groups: this.groups, roles: this.roles, can: this.can } = r.data);
        this.sel = this.roles[0]?.id ?? null;
    },

    get cur() {
        return this.roles?.find((r) => r.id === this.sel);
    },

    roleIcon: (r) => ICONS[r.code] ?? PERSON,
    pageIcon: (key) => PAGE[key] ?? PERSON,
    word: (w) => WORD[w],
    noun: (r) => (r.staff ? (r.people === 1 ? 'person' : 'people') : r.people === 1 ? 'customer' : 'customers'),

    // ---- which boxes a role can have
    codes(p) {
        return [...p.actions.map((a) => `${p.key}.${a}`), ...Object.keys(p.extras).map((x) => `${p.key}.${x}`)];
    },
    open(r, code) {
        return !r.allowed || r.allowed.includes(code); // the Customer role only has its short list
    },
    // the pages a role can be given: every page for staff, only those holding one of the Customer role's codes
    pagesOf(r, g) {
        return g.pages.filter((p) => this.codes(p).some((c) => this.open(r, c)));
    },
    has(r, p, w) {
        return p.actions.includes(w) && this.open(r, `${p.key}.${w}`);
    },
    extrasOf(r, p) {
        return Object.entries(p.extras).map(([x, label]) => ({ code: `${p.key}.${x}`, label })).filter((x) => this.open(r, x.code));
    },
    on(code) {
        return this.cur.grants.includes(code);
    },
    locked(code) {
        return this.cur.locked.includes(code);
    },
    off(code) {
        return !this.can.edit || this.locked(code);
    },

    // ---- search
    hit(p) {
        const q = this.q.trim().toLowerCase();
        if (!q) return true;
        const words = [p.title, p.hint, ...p.actions.map((a) => WORD[a]), ...Object.values(p.extras)].join(' ').toLowerCase();
        return words.includes(q);
    },
    shown(g) {
        return this.pagesOf(this.cur, g).filter((p) => this.hit(p));
    },
    get none() {
        return !!this.q.trim() && this.groups.every((g) => !this.shown(g).length);
    },

    // ---- the role list and the compare table
    pageCount(r) {
        let seen = 0;
        let all = 0;
        for (const g of this.groups) {
            for (const p of this.pagesOf(r, g)) {
                all++;
                if (r.grants.includes(`${p.key}.view`)) seen++;
            }
        }
        return `${seen} of ${all} pages`;
    },
    // what a role holds on a page, in words: "View · Add", or a dash
    held(r, p) {
        const w = this.codes(p)
            .filter((c) => this.open(r, c) && r.grants.includes(c))
            .map((c) => {
                const x = c.slice(p.key.length + 1);
                return WORD[x] ?? p.extras[x];
            });
        return w.length ? w.join(' · ') : '–';
    },

    async toggle(code, e) {
        const role = this.cur;
        const allowed = e.target.checked;
        const r = await call('PUT', `/api/roles/${role.id}/permissions/${code}`, { allowed });
        if (r?.ok) {
            // the server also moved the page's View (grant) or the page's other actions (revoke View): `also`
            const moved = [code, ...(r.data.also ?? [])];
            role.grants = allowed ? [...new Set([...role.grants, ...moved])] : role.grants.filter((c) => !moved.includes(c));
            return this.say('Permission updated');
        }
        e.target.checked = !allowed;
        this.say(r ? say(r) : 'Something went wrong. Try again.');
    },

    say(text) {
        this.msg = text;
        clearTimeout(this.timer);
        this.timer = setTimeout(() => (this.msg = ''), 4500);
    },
}));
