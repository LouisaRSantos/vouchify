import Alpine from 'alpinejs';
import { call, say } from './http.js';

/*
 * Settings (slice 13). The Blade page carries no data; this reads GET /api/settings and saves one value at a time
 * with PUT /api/settings/{key}. Loaded before shell.js (see the @push in settings.blade.php).
 */
const groups = [
    {
        title: 'Auto-approval',
        about: 'When the system approves a claim without anyone acting.',
        fields: [
            { key: 'auto_approve_limit', type: 'peso', label: 'Largest amount approved by itself', help: 'A claim over this amount goes to a person. Enter 0 for no limit.' },
        ],
    },
    {
        title: 'BOS check',
        about: 'How a claim is compared with the delivery record.',
        fields: [
            { key: 'bos_price_check_on', type: 'switch', label: 'Flag a price that looks too high', help: 'A matching claim whose price per piece is over the limit waits for a person.' },
            { key: 'bos_max_price_per_pc', type: 'peso', label: 'Highest price per piece', help: 'In pesos, above 0.' },
            { key: 'bos_recheck_times', type: 'times', label: 'Check again at', help: 'Claims still waiting for delivery data are checked after each of these times (up to 6).' },
            { key: 'bos_recheck_days', type: 'days', label: 'Keep checking for', help: 'A waiting claim older than this many days is left alone (1 to 60).' },
        ],
    },
    {
        title: 'Old sheet',
        about: 'The Google Sheet the old form still fills.',
        fields: [
            { key: 'sheet_sync_on', type: 'switch', label: 'Copy new rows from the sheet', help: 'Reads the sheet every 15 minutes and updates the imported requests.' },
        ],
    },
];

Alpine.data('settings', () => ({
    groups,
    values: null, // null while loading (skeleton rows)
    errs: {},
    newTime: '',
    msg: '',

    async init() {
        const r = await call('GET', '/api/settings');
        if (!r) return;
        if (!r.ok) return this.say('Could not load the settings. Reload the page.');
        this.values = r.data.settings;
    },

    /** Save one value. `e` (an input) is put back to the saved value when it is refused. */
    async save(f, value, e) {
        this.errs[f.key] = '';
        const r = await call('PUT', `/api/settings/${f.key}`, { value });
        if (!r) return false;
        if (r.ok) {
            this.values[f.key] = r.data.value;
            if (e?.target) e.target.value = r.data.value;
            this.say(r.data.changed ? 'Saved' : 'No change');
            return true;
        }
        if (r.data.reload) return location.reload();
        this.errs[f.key] = say(r);
        if (e?.target) e.target.value = this.values[f.key];
        return false;
    },

    async flip(f, e) {
        const on = e.target.checked;
        if (f.key === 'sheet_sync_on' && on && !confirm('Turn this on? The system will read the live Google Sheet every 15 minutes.')) return (e.target.checked = false);
        if (!(await this.save(f, on))) e.target.checked = !on;
    },

    addTime(f) {
        const t = this.newTime;
        this.newTime = '';
        if (t && !this.values[f.key].includes(t)) this.save(f, [...this.values[f.key], t]);
    },

    dropTime(f, t) {
        this.save(f, this.values[f.key].filter((x) => x !== t));
    },

    say(text) {
        this.msg = text;
        clearTimeout(this.timer);
        this.timer = setTimeout(() => (this.msg = ''), 3000);
    },
}));
