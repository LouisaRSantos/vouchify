import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { call, read, say } from './http.js';
import { ICONS, PERSON } from './roleicons.js';
import { inSteps } from './rows.js';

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
    api: 'M8 8l-4 4 4 4M16 8l4 4-4 4M13.500 5l-3 14',
};
const WORD = { view: 'View', add: 'Add', edit: 'Edit' };

Alpine.data('roles', () => ({
    ...inSteps, // one group of pages at a time
    first: 1,
    step: 1,
    upto: 1,
    groups: [],
    roles: null, // null while loading
    can: { add: false, edit: false },
    sel: null, // the role shown
    form: { id: null, name: '', description: '', is_active: true }, // the drawer: Add (no id) or Edit
    err: '',
    busy: false,
    q: '', // the search box
    cmp: false, // the compare table is open: it is only built then
    msg: '',
    timer: null,

    async init() {
        comeBack(this, ['sel', 'q', 'upto']);
        for await (const r of read('/api/roles')) {
            if (!r) return;
            if (!r.ok) return this.say('Could not load the roles. Reload the page.');
            ({ groups: this.groups, roles: this.roles, can: this.can } = r.data);
            if (!this.cur) this.sel = this.roles[0]?.id ?? null;
            this.draw(this.groups.length);
        }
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

    // ---- Select all (slice 22c): a group, or one column of it (view, add, edit), over the rows on screen only
    // the boxes it would change: the pages the search leaves, minus locked and disabled boxes
    live(g, col) {
        return this.shown(g)
            .flatMap((p) => (col ? (this.has(this.cur, p, col) ? [`${p.key}.${col}`] : []) : this.codes(p).filter((c) => this.open(this.cur, c))))
            .filter((c) => !this.off(c));
    },
    // the header box shows all, some (a dash) or none of them; it is disabled when there is nothing to change
    sync(el, g, col) {
        const codes = this.live(g, col);
        const n = codes.filter((c) => this.on(c)).length;
        el.disabled = !codes.length;
        el.checked = !!codes.length && n === codes.length;
        el.indeterminate = n > 0 && n < codes.length;
    },
    async pick(g, col, e) {
        const allowed = e.target.checked;
        const codes = this.live(g, col).filter((c) => this.on(c) !== allowed);
        if (!codes.length) return this.sync(e.target, g, col);

        const r = await call('PUT', `/api/roles/${this.cur.id}/permissions`, { allowed, codes });
        if (!r?.ok) {
            this.sync(e.target, g, col);
            return this.say(r ? say(r) : 'Something went wrong. Try again.');
        }
        // the server says what is now on (or off): the page's View comes with a grant, a page goes with its View
        const moved = r.data.codes;
        this.cur.grants = allowed ? [...new Set([...this.cur.grants, ...moved])] : this.cur.grants.filter((c) => !moved.includes(c));
        this.sync(e.target, g, col);
        const n = r.data.changed;
        this.say(n ? `${n} permission${n > 1 ? 's' : ''} turned ${allowed ? 'on' : 'off'}` : 'Nothing to change');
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

    // ---- Add role and Edit role (one drawer, slice 22b)
    openForm(role) {
        this.form = role
            ? { id: role.id, name: role.name, description: role.description ?? '', is_active: role.active }
            : { id: null, name: '', description: '', is_active: true };
        this.err = '';
        this.$refs.drawer.showModal();
        this.$nextTick(() => this.$refs.name.focus());
    },

    // the On switch: a built-in role stays on, and so does a role an active person still has (the server says the same)
    get canToggle() {
        const r = this.roles?.find((x) => x.id === this.form.id);
        return !!r && !r.system && !(r.active && r.people > 0);
    },
    get onNote() {
        const r = this.roles?.find((x) => x.id === this.form.id);
        if (!r) return '';
        if (r.system) return 'A built-in role stays on.';
        if (r.active && r.people > 0) return `${r.people} ${r.people === 1 ? 'person still has' : 'people still have'} this role. Move them to another role first.`;
        return 'A role that is off cannot be given to anyone.';
    },

    async save() {
        const f = this.form;
        const name = f.name.trim().replace(/\s+/g, ' ');
        const description = f.description.trim().replace(/\s+/g, ' ');
        if (!name) return (this.err = 'Enter a name.');

        const old = f.id && this.roles.find((r) => r.id === f.id);
        const body = { name, description };
        if (old) {
            // only what changed is sent
            if (name === old.name) delete body.name;
            if (description === (old.description ?? '')) delete body.description;
            if (f.is_active !== old.active) body.is_active = f.is_active;
            if (!Object.keys(body).length) return this.$refs.drawer.close();
        }

        this.busy = true;
        const r = await call(old ? 'PATCH' : 'POST', old ? `/api/roles/${f.id}` : '/api/roles', body);
        this.busy = false;
        if (!r) return;
        if (!r.ok) return (this.err = say(r));

        if (old) {
            Object.assign(old, { name, description: description || null, active: f.is_active });
        } else {
            this.roles.push(r.data.item); // a new role holds nothing: its boxes are all off
            this.sel = r.data.item.id;
        }
        this.$refs.drawer.close();
        this.say(old ? 'Role updated' : 'Role added');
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
