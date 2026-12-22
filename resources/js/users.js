import Alpine from 'alpinejs';
import { call, say } from './http.js';

/*
 * Users (slice 21; prototype-v2 usersPage, userRows, userForm). The Blade page carries no data: this reads GET /api/users
 * (everyone, at most 500, searched and filtered here) and writes with POST /api/users and PATCH /api/users/{id}.
 * `?role=<code>` opens the list on that role's chip (the Roles screen's "N people" button, slice 22).
 * Slice 21b-2: an Add can email an invite instead of taking a typed password, an Edit can send a reset link or the invite again
 * (PATCH {invite: true}; the job SendInvites mails it within a minute), and "Invited" is a status and a chip.
 * Loaded before shell.js (see the @push in users.blade.php).
 */
const ICONS = {
    account_specialist: 'M12 3l7 3v6c0 5-4 8-7 9-3-1-7-4-7-9V6zM9 12l2 2 4-4',
    logistics: 'M2 6h12v11H2zM14 10h4l4 4v3h-8M7 15.500a2 2 0 1 0 .01 0M18 15.500a2 2 0 1 0 .01 0',
    admin: 'M15.500 4a4.500 4.500 0 1 0 .01 0M12 12l-8 8M7 17l2 2',
};
const ABOUT = {
    account_specialist: 'Checks each claim and its proof, then endorses it or sends it back.',
    logistics: 'Checks the DR against the ERP and approves the voucher amount.',
    admin: 'Runs the system: settings, users, roles and reference data.',
};
const SHORT = { account_specialist: 'Specialist' };
const PERSON = 'M12 4a4 4 0 1 0 .01 0M4 21c0-5 4-7 8-7s8 2 8 7';

Alpine.data('users', () => ({
    items: null, // null while loading (skeleton rows)
    roles: [],
    meId: null,
    can: { add: false, edit: false },
    q: '',
    show: '', // '' all, a role code, or 'off'
    form: {},
    err: '',
    busy: false,
    msg: '',
    flash: null,

    async init() {
        this.show = new URLSearchParams(location.search).get('role') ?? '';
        const r = await call('GET', '/api/users');
        if (!r) return;
        if (!r.ok) {
            this.items = [];
            return this.say('Could not load the users. Reload the page.');
        }
        ({ items: this.items, roles: this.roles, me: this.meId, can: this.can } = r.data);
        if (this.show && !['off', 'invited'].includes(this.show) && !this.roles.some((x) => x.code === this.show)) this.show = '';
    },

    get chips() {
        return [['', 'All'], ...this.roles.map((r) => [r.code, SHORT[r.code] ?? r.name]), ['invited', 'Invited'], ['off', 'Turned off']];
    },

    hit(u, k) {
        if (k === 'off') return !u.is_active;
        if (k === 'invited') return u.is_active && u.invited;
        return k ? u.is_active && this.role(u.role_id)?.code === k : true;
    },

    count(k) {
        return this.items.filter((u) => this.hit(u, k)).length;
    },

    pick(k) {
        this.show = k;
        const url = new URL(location.href);
        this.roles.some((r) => r.code === k) ? url.searchParams.set('role', k) : url.searchParams.delete('role'); // only a role goes in the address
        history.replaceState(history.state, '', url);
    },

    get shown() {
        const q = this.q.trim().toLowerCase();
        return (this.items ?? []).filter((u) => this.hit(u, this.show) && (u.name + ' ' + u.email).toLowerCase().includes(q));
    },

    role(id) {
        return this.roles.find((r) => r.id === id);
    },

    roleIcon(id) {
        return ICONS[this.role(id)?.code] ?? PERSON;
    },

    about: (code) => ABOUT[code] ?? '',

    // the drawer can change nothing: viewing someone without users.edit
    get locked() {
        return !!this.form.id && !this.can.edit;
    },

    open(u) {
        this.form = u
            ? { id: u.id, name: u.name, email: u.email, role_id: u.role_id, is_active: u.is_active, seen: u.last_login_at, password: '', self: u.id === this.meId }
            : { id: null, name: '', email: '', role_id: this.roles.find((r) => r.code === 'account_specialist')?.id ?? this.roles[0]?.id, is_active: true, password: '', self: false, mode: 'invite' };
        this.err = '';
        this.$refs.drawer.showModal();
        if (!this.locked) this.$nextTick(() => this.$refs.name.focus());
    },

    async save() {
        const f = this.form;
        if (!f.name.trim()) return (this.err = 'Enter a name.');
        if (!f.id && !f.email.trim()) return (this.err = 'Enter an email.');
        const invite = !f.id && f.mode === 'invite';
        if (!f.id && !invite && !f.password) return (this.err = 'Enter a password.');

        const old = f.id && this.items.find((u) => u.id === f.id);
        const body = { name: f.name };
        if (!f.id) Object.assign(body, { email: f.email, role_id: f.role_id });
        if (invite) body.invite = true;
        // your own role and sign-in are never sent (the server refuses them too)
        if (old && !f.self && f.role_id !== old.role_id) body.role_id = f.role_id;
        if (old && !f.self && f.is_active !== old.is_active) body.is_active = f.is_active;
        if (f.password && !invite) body.password = f.password;

        this.busy = true;
        const r = await call(f.id ? 'PATCH' : 'POST', f.id ? `/api/users/${f.id}` : '/api/users', body);
        this.busy = false;
        if (!r) return;
        if (!r.ok) return (this.err = say(r));

        if (old) Object.assign(old, { name: f.name.trim(), role_id: body.role_id ?? old.role_id, is_active: body.is_active ?? old.is_active });
        else this.items.push(r.data.item);
        this.items.sort((a, b) => a.name.localeCompare(b.name));
        this.$refs.drawer.close();
        this.say(f.id ? 'User updated' : invite ? 'Invite queued. The email goes out within a minute.' : 'User added');
        this.flash = f.id ?? r.data.item.id;
        setTimeout(() => (this.flash = null), 1600);
    },

    // "Today, 3:04 PM", "Dec 20, 3:04 PM", or with the year when it is not this year (stored in Manila time; `today` false always gives the date)
    seen(at, today = true) {
        const d = new Date(at.replace(' ', 'T'));
        const now = new Date();
        const time = d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
        if (today && d.toDateString() === now.toDateString()) return 'Today, ' + time;
        const day = d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', ...(d.getFullYear() !== now.getFullYear() && { year: 'numeric' }) });
        return day + ', ' + time;
    },

    // the person in the open drawer, as the list holds them now
    get cur() {
        return this.items?.find((u) => u.id === this.form.id);
    },

    // the send button: an admin who may edit, on someone else
    get canLink() {
        return !!this.form.id && this.can.edit && !this.form.self;
    },

    get linkLabel() {
        return this.cur?.invite_queued ? 'Queued…' : this.cur?.invited ? 'Send the invite again' : 'Send a password reset link';
    },

    // what the last link did. ponytail: "expired" compares with the browser's clock, so it is off by hours outside Manila time
    get linkNote() {
        const u = this.cur;
        if (!u) return '';
        const what = u.invited ? 'Invite' : 'Reset link';
        if (u.invite_queued) return what + ' waiting to be sent. The email goes out within a minute.';
        if (u.invite_expires_at) {
            const until = this.seen(u.invite_expires_at, false);
            return new Date(u.invite_expires_at.replace(' ', 'T')) < new Date() ? `${what} expired on ${until}.` : `${what} sent, valid until ${until}.`;
        }
        return u.invited ? 'The invite could not be sent. Try again.' : '';
    },

    async sendLink() {
        const u = this.cur;
        if (!u || this.busy) return;
        this.err = '';
        this.busy = true;
        const r = await call('PATCH', `/api/users/${u.id}`, { invite: true });
        this.busy = false;
        if (!r) return;
        if (!r.ok) return (this.err = say(r));
        // the old link stops working at once; the job mails the new one
        Object.assign(u, { invite_queued: true, invite_expires_at: null });
        this.say('Queued. The email goes out within a minute.');
    },

    say(text) {
        this.msg = text;
        clearTimeout(this.timer);
        this.timer = setTimeout(() => (this.msg = ''), 4500);
    },

    initials: (name) => name.split(/\s+/).filter(Boolean).filter((_, i, a) => i === 0 || i === a.length - 1).map((w) => w[0]).join('').toUpperCase(),
}));
