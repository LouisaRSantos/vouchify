import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { call, read, say } from './http.js';

/*
 * The reference-data lists (issue types, return reasons): one Alpine component for both.
 * The Blade page carries no data; this reads GET {api} and writes with POST / PATCH. See docs/design.md.
 * Loaded before shell.js (see the @push in reference.blade.php): components must exist before Alpine starts.
 */
Alpine.data('ref', () => ({
    api: '',
    items: null, // null while loading (the page shows skeleton rows)
    q: '',
    f: '', // '' all, 'on', 'off'
    sorted: false,
    dir: 1,
    form: { id: null, name: '' }, // the drawer; id null = a new one. Never null: its input reads form.name from the first load (QA-21)
    err: '',
    busy: false,
    msg: '',
    flash: null,

    async init() {
        this.api = this.$root.dataset.api;
        comeBack(this, ['q', 'f', 'sorted', 'dir']);
        await this.load();
    },

    async load() {
        for await (const r of read(this.api)) {
            if (!r) return;
            if (!r.ok) this.say('Could not load the list. Reload the page.');
            this.items = r.ok ? r.data.items : (this.items ?? []);
        }
    },

    get shown() {
        const q = this.q.trim().toLowerCase();
        const list = (this.items ?? []).filter((x) => (!this.f || x.is_active === (this.f === 'on')) && x.name.toLowerCase().includes(q));
        return this.sorted ? list.toSorted((a, b) => this.dir * a.name.localeCompare(b.name)) : list;
    },

    count(f) {
        return (this.items ?? []).filter((x) => !f || x.is_active === (f === 'on')).length;
    },

    // Name header: ascending, then descending, then back to the order they were added
    sort() {
        if (!this.sorted) [this.sorted, this.dir] = [true, 1];
        else if (this.dir === 1) this.dir = -1;
        else this.sorted = false;
    },

    clear() {
        this.q = this.f = '';
    },

    open(item) {
        this.form = { id: item?.id ?? null, name: item?.name ?? '' };
        this.err = '';
        this.$refs.drawer.showModal();
        this.$nextTick(() => this.$refs.name.focus());
    },

    async save() {
        const name = this.form.name.trim();
        if (!name) return (this.err = 'Enter a name.');
        this.busy = true;
        const r = await call(this.form.id ? 'PATCH' : 'POST', this.form.id ? `${this.api}/${this.form.id}` : this.api, { name });
        this.busy = false;
        if (!r) return;
        if (r.status === 409) return this.stale(r);
        if (!r.ok) return (this.err = say(r));

        this.merge(r.data.item);
        this.$refs.drawer.close();
        this.flash = r.data.item.id;
        setTimeout(() => (this.flash = null), 1600);
    },

    async toggle(item, e) {
        const on = e.target.checked;
        const r = await call('PATCH', `${this.api}/${item.id}`, { is_active: on });
        if (r?.ok) return this.merge(r.data.item);
        e.target.checked = !on;
        if (r?.status === 409) return this.stale(r);
        this.say(r ? say(r) : 'Something went wrong. Try again.');
    },

    // The server's list was cold: reload ours, and ask for the change again
    async stale(r) {
        this.$refs.drawer.close();
        await this.load();
        this.say(r.data.message);
    },

    merge(item) {
        const i = this.items.findIndex((x) => x.id === item.id);
        if (i < 0) this.items.push(item);
        else this.items[i] = item;
    },

    say(text) {
        this.msg = text;
        clearTimeout(this.timer);
        this.timer = setTimeout(() => (this.msg = ''), 4500);
    },
}));
