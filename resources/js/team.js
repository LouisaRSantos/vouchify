import Alpine from 'alpinejs';
import { call, say } from './http.js';

/*
 * Roles (slice 14b): what each role can do. The people moved to Users (slice 21, users.js); slice 22 replaces this page.
 * Loaded before shell.js (see the @push in team.blade.php).
 */
Alpine.data('team', () => ({
    matrix: null, // the permission switches: { roles: [{ id, name, grants, locked }], permissions }
    pick: null, // the role shown on a phone
    msg: '',

    async init() {
        const m = await call('GET', '/api/team/roles');
        if (!m) return;
        if (!m.ok) return this.say('Could not load the roles. Reload the page.');
        this.matrix = m.data;
        this.pick = m.data.roles[0]?.id;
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
}));
