import Alpine from 'alpinejs';
import { call, say } from './http.js';

/*
 * People and roles (slice 14a). The Blade page carries no data; this reads GET /api/team (everyone, searched here) and
 * writes with POST / PATCH. Loaded before shell.js (see the @push in team.blade.php).
 */
Alpine.data('team', () => ({
    items: null, // null while loading (skeleton rows)
    roles: [],
    matrix: null, // the permission switches: { roles: [{ id, name, grants, locked }], permissions }
    pick: null, // the role shown on a phone
    q: '',
    form: { id: null, name: '', email: '', role_id: null, password: '', self: false }, // the drawer; id null = a new person
    err: '',
    busy: false,
    msg: '',
    flash: null,

    async init() {
        const [r, m] = await Promise.all([call('GET', '/api/team'), call('GET', '/api/team/roles')]);
        if (!r) return;
        if (m?.ok) {
            this.matrix = m.data;
            this.pick = m.data.roles[0]?.id;
        }
        if (!r.ok) this.say('Could not load the people. Reload the page.');
        ({ items: this.items = [], roles: this.roles = [] } = r.ok ? r.data : {});
    },

    get shown() {
        const q = this.q.trim().toLowerCase();
        return (this.items ?? []).filter((p) => p.name.toLowerCase().includes(q) || p.email.toLowerCase().includes(q));
    },

    roleName(id) {
        return this.roles.find((r) => r.id === id)?.name ?? '';
    },

    open(p) {
        this.form = { id: p?.id ?? null, name: p?.name ?? '', email: p?.email ?? '', role_id: p?.role_id ?? this.roles[0]?.id, password: '', self: !!p && p.email === this.me?.email };
        this.err = '';
        this.$refs.drawer.showModal();
        this.$nextTick(() => this.$refs.name.focus());
    },

    async save() {
        const f = this.form;
        if (!f.name.trim()) return (this.err = 'Enter a name.');
        if (!f.id && !f.email.trim()) return (this.err = 'Enter an email.');
        this.busy = true;
        const body = f.id ? { name: f.name } : { name: f.name, email: f.email, role_id: f.role_id };
        if (f.id && !f.self) body.role_id = f.role_id;
        if (f.password) body.password = f.password;
        const r = await call(f.id ? 'PATCH' : 'POST', f.id ? `/api/team/${f.id}` : '/api/team', body);
        this.busy = false;
        if (!r) return;
        if (!r.ok) return (this.err = say(r));

        if (f.id) Object.assign(this.items.find((p) => p.id === f.id), { name: f.name.trim(), role_id: body.role_id ?? this.items.find((p) => p.id === f.id).role_id });
        else this.items.push(r.data.item);
        this.items.sort((a, b) => a.name.localeCompare(b.name));
        this.$refs.drawer.close();
        this.flash = f.id ?? r.data.item.id;
        setTimeout(() => (this.flash = null), 1600);
    },

    async toggle(p, e) {
        const on = e.target.checked;
        const r = await call('PATCH', `/api/team/${p.id}`, { is_active: on });
        if (r?.ok) return (p.is_active = on);
        e.target.checked = !on;
        this.say(r ? say(r) : 'Something went wrong. Try again.');
    },

    async grant(role, perm, e) {
        const allowed = e.target.checked;
        const r = await call('PUT', `/api/team/roles/${role.id}/permissions/${perm.code}`, { allowed });
        if (r?.ok) {
            // the server also moved the page's View (grant) or the page's other actions (revoke View): `also`
            const moved = [perm.code, ...(r.data.also ?? [])];
            role.grants = allowed ? [...new Set([...role.grants, ...moved])] : role.grants.filter((c) => !moved.includes(c));
            return this.say('Role updated');
        }
        e.target.checked = !allowed;
        this.say(r ? say(r) : 'Something went wrong. Try again.');
    },

    say(text) {
        this.msg = text;
        clearTimeout(this.timer);
        this.timer = setTimeout(() => (this.msg = ''), 4500);
    },

    initials: (name) => name.split(/\s+/).filter(Boolean).filter((_, i, a) => i === 0 || i === a.length - 1).map((w) => w[0]).join('').toUpperCase(),
}));
