import Alpine from 'alpinejs';
import { comeBack } from './back.js';
import { call, read, say } from './http.js';
import { when } from './rows.js';

/*
 * Settings (slices 13 and 20). The Blade page carries no data; this reads GET /api/settings. Edits stay in `draft` until
 * Save, which sends one PUT /api/settings/{key} per changed value, one after another (docs/rules.md, Settings).
 * Loaded before shell.js (see the @push in settings.blade.php).
 */
const sections = [
    { key: 'general', label: 'General', icon: 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM3 12h18M12 3c2.500 2.500 3.500 5.500 3.500 9S14.500 18.500 12 21c-2.500-2.500-3.500-5.500-3.500-9S9.500 5.500 12 3z' },
    { key: 'vouchers', label: 'Vouchers', icon: 'M4 8a2 2 0 0 0 0 4v0a2 2 0 0 1 0 4v2h16v-2a2 2 0 0 1 0-4v0a2 2 0 0 0 0-4V6H4zM10 6v12' },
    { key: 'approvals', label: 'Approvals', icon: 'M5 12.500l4.500 4.500L19 7.500' },
    { key: 'connections', label: 'Connections', icon: 'M20 11a8 8 0 0 0-14.500-3.500L4 9M4 4.500V9h4.500M4 13a8 8 0 0 0 14.500 3.500L20 15M20 19.500V15h-4.500' },
    { key: 'jobs', label: 'Background jobs', icon: 'M5 5h14v15H5zM5 10h14M9 3v4M15 3v4' },
];

// the values that can change, in the order they show; `sec` is the section (Approvals unless it says otherwise)
const fields = [
    { key: 'auto_approve_on', type: 'switch', label: 'Auto-approve matching claims', help: 'On: a claim that matches BOS is approved by itself. Off: a person approves every claim. Turning it on again does not approve claims already waiting with a match.' },
    { key: 'auto_approve_limit', type: 'peso', label: 'Auto-approve up to', help: 'A claim over this amount goes to a person. Enter 0 for no limit.' },
    { key: 'max_voucher_amount', type: 'peso', label: 'Highest voucher amount', help: 'Nobody can approve a voucher above this, and neither can the system.' },
    { key: 'voucher_flag_amount', type: 'peso', label: 'Flag vouchers from', help: 'A Ready voucher at or above this amount shows under Needs a look on Vouchers until an admin marks it as checked.' },
    { key: 'max_claim_pcs', type: 'number', unit: 'pcs', label: 'Most pieces in one request', help: 'Customers and staff cannot file more than this (1 to 100,000). A tray is 30 pcs.' },
    { key: 'bos_price_check_on', type: 'switch', label: 'Flag a price that looks too high', help: 'A matching claim whose price per piece is over the limit waits for a person.' },
    { key: 'bos_max_price_per_pc', type: 'peso', label: 'Highest price per piece', help: 'In pesos, above 0.' },
    { key: 'bos_recheck_times', type: 'times', label: 'Check again at', help: 'Claims still waiting for delivery data are checked after each of these times (up to 6).' },
    { key: 'bos_recheck_days', type: 'number', unit: 'days', label: 'Keep checking for', help: 'A waiting claim older than this many days is left alone (1 to 60).' },
    { key: 'invite_valid_days', sec: 'general', type: 'number', unit: 'days', label: 'Invite link is valid for', help: 'How long an emailed invite or password reset link works, in days (1 to 60). A link already sent keeps its date.' },
    { key: 'reset_code_minutes', sec: 'general', type: 'number', unit: 'minutes', label: 'Password code is valid for', help: 'How long the emailed "Forgot password" code works (1 to 60).' },
    { key: 'reset_code_tries', sec: 'general', type: 'number', unit: 'tries', label: 'Wrong tries before a code stops', help: 'After this many wrong codes the person must ask for a new one (1 to 10).' },
    { key: 'reset_resend_seconds', sec: 'general', type: 'number', unit: 'seconds', label: 'Wait before a new code', help: 'How long someone waits before asking for another code (0 to 600; 0 means no wait).' },
    { key: 'reset_codes_per_hour', sec: 'general', type: 'number', unit: 'codes', label: 'Codes per email, per hour', help: 'The most codes one email address can ask for in an hour (1 to 20).' },
    { key: 'sheet_two_way_on', sec: 'jobs', type: 'switch', label: 'Write back to the old sheet', help: 'On: what staff do in Vouchify on a Google Form request shows in the old app. Needs "Copy old sheet rows" on too.', ask: 'Turn this on? Vouchify will write to the live Google Sheet. Try it on a copy of the sheet first.' },
    { key: 'orders_sync_minutes', sec: 'jobs', type: 'number', unit: 'minutes', label: 'Sync Shopify orders every', help: 'How long the order sync waits between runs (15 to 1440, a day). While older orders are still being fetched it runs every 15 minutes.' },
    { key: 'orders_history_months', sec: 'jobs', type: 'number', unit: 'months', label: 'Keep orders from the last', help: 'How far back the order sync copies orders for the customers\' Orders page (2 to 36). Raising it fetches the older ones over the next runs; lowering it keeps what is already copied.' },
    { key: 'orders_history_all', sec: 'jobs', type: 'switch', label: 'Fetch every order', help: 'On: every order since the store began, and the months above are ignored. The first fill takes some hours.' },
    { key: 'report_window_on', sec: 'general', type: 'switch', label: 'Limit when customers can report a problem', help: 'On: "Report a problem" shows on an order only for the days below after it is delivered. Off: no time limit. Customers can still file from the File button at any time.' },
    { key: 'report_window_days', sec: 'general', type: 'number', unit: 'days', label: 'Report a problem shows for', help: 'Days after the latest delivery BOS records (1 to 365). Until BOS has a delivery it stays open, up to 60 days after shipping. Used only while the limit is on.' },
    { key: 'preview_on', sec: 'general', type: 'switch', label: 'Customer preview', help: 'On: the tester account below can switch, from its account menu, to see the preview customer\'s orders, vouchers and requests, read only. Off: nobody can.' },
    { key: 'preview_tester', sec: 'general', type: 'email', label: 'Tester account', help: 'The customer account that may preview (its sign-in email). Leave empty for none.' },
    { key: 'preview_customer', sec: 'general', type: 'email', label: 'Preview customer', help: 'The real customer whose pages the tester sees (their email). A change ends a preview that is open.' },
    { key: 'test_mail_on', sec: 'general', type: 'switch', label: 'Send all emails to a test address', help: 'On: every email Vouchify sends goes to the address below instead of the customer or staff member. For testing only.' },
    { key: 'test_mail_to', sec: 'general', type: 'email', label: 'Test address', help: 'Where every email goes while the switch above is on.' },
    { key: 'notifications_poll_seconds', sec: 'general', type: 'number', unit: 'seconds', label: 'Look for new notifications every', help: 'How often every open screen checks the bell (15 to 600). A change reaches open screens on their next check.' },
];

// which section a changed value belongs to (for the dot on the section list)
const home = { test_mail_on: 'general', test_mail_to: 'general', preview_on: 'general', preview_tester: 'general', preview_customer: 'general', report_window_on: 'general', report_window_days: 'general', sheet_sync_on: 'jobs', sheet_two_way_on: 'jobs', orders_sync_on: 'jobs', orders_sync_minutes: 'jobs', orders_history_months: 'jobs', orders_history_all: 'jobs', drs_sync_on: 'jobs', invite_valid_days: 'general', reset_code_minutes: 'general', reset_code_tries: 'general', reset_resend_seconds: 'general', reset_codes_per_hour: 'general', notifications_poll_seconds: 'general' };

// a plain copy: the page's reactive objects cannot go through structuredClone
const clone = (v) => JSON.parse(JSON.stringify(v));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

Alpine.data('settings', () => ({
    sections,
    fields,
    sec: 'general',
    values: null, // what the server has; null while loading (skeleton rows)
    draft: null, // what is on screen
    can: { edit: false },
    jobs: [],
    conn: null,
    errs: {},
    newTime: '',
    tmTo: '', // the address typed in the test email popup
    msg: '',
    saveErr: '',
    saving: false,
    busy: {}, // 'shopify', 'erp' or 'job:<key>' -> true while a queued run is awaited

    async init() {
        comeBack(this, ['sec']);
        for await (const r of read('/api/settings')) {
            if (!r) return;
            if (!r.ok) return this.say('Could not load the settings. Reload the page.');
            const typed = Object.fromEntries(this.changed.map((k) => [k, this.draft[k]])); // while the last answer was on screen
            this.values = r.data.settings;
            this.draft = { ...clone(r.data.settings), ...typed };
            this.can = r.data.can;
            this.jobs = r.data.jobs;
            this.conn = r.data.connections;
        }
    },

    /** The editable rows of one section. */
    fieldsFor(sec) {
        return fields.filter((f) => (f.sec ?? 'approvals') === sec);
    },

    get changed() {
        return this.draft ? Object.keys(this.draft).filter((k) => !same(this.draft[k], this.values[k])) : [];
    },

    dirtySection(key) {
        return this.changed.some((k) => (home[k] ?? 'approvals') === key);
    },

    async save() {
        this.saving = true;
        this.saveErr = '';
        this.errs = {};
        let failed = 0;
        // turning test email off goes before its address is saved, turning it on goes after (the server checks both)
        const rank = (k) => (k === 'test_mail_on' ? (this.draft[k] ? 1 : -1) : 0);
        for (const key of [...this.changed].sort((a, b) => rank(a) - rank(b))) {
            const r = await call('PUT', `/api/settings/${key}`, { value: this.draft[key] });
            if (!r) return (this.saving = false);
            if (r.data.reload) return location.reload();
            if (r.ok) {
                this.values[key] = r.data.value;
                this.draft[key] = clone(r.data.value);
            } else {
                failed++;
                this.errs[key] = say(r);
            }
        }
        this.saving = false;
        if (failed) {
            this.saveErr = failed === 1 ? '1 value was refused' : `${failed} values were refused`;
            this.sec = this.errSection();
        } else this.say('Saved');
    },

    /** The section that holds the first refused value, so the message is on screen. */
    errSection() {
        const k = Object.keys(this.errs)[0];
        return home[k] ?? 'approvals';
    },

    discard() {
        this.draft = clone(this.values);
        this.errs = {};
        this.saveErr = '';
    },

    /** A switch row of a section; one with `ask` is confirmed before it goes on. */
    flipField(f, e) {
        if (f.key === 'test_mail_on' && e.target.checked) {
            e.target.checked = false; // on only after the popup's Turn on
            this.tmTo = this.draft.test_mail_to;
            return this.$refs.tm.showModal();
        }
        if (e.target.checked && f.ask && !confirm(f.ask)) e.target.checked = false;
        this.draft[f.key] = e.target.checked;
    },

    testOn() {
        this.draft.test_mail_to = this.tmTo;
        this.draft.test_mail_on = true;
        this.$refs.tm.close();
        this.say('Press Save changes to start.');
    },

    flip(j, e) {
        const on = e.target.checked;
        const ask = { sheet: on && 'Turn this on? The system will read the live Google Sheet every 5 minutes.', orders: !on && 'Turn the order sync off? Customers stop seeing new orders until it is on again.' }[j.key];
        if (ask && !confirm(ask)) return (e.target.checked = !on);
        this.draft[j.switch] = on;
    },

    /** How often a job runs; the order sync follows its saved minutes (the same words as SettingsController::every). */
    whenOf(j) {
        if (j.key !== 'orders' || !this.values) return j.when;
        const m = this.values.orders_sync_minutes;
        return m === 1440 ? 'Once a day' : m === 60 ? 'Every hour' : m % 60 === 0 ? `Every ${m / 60} hours` : `Every ${m} minutes`;
    },

    /** What Shopify lets the order sync read, from the latest Shopify Test (slice 34h). */
    get reach() {
        const a = this.conn?.shopify?.all_orders;
        return a === true ? 'Every order' : a === false ? 'Only the last 60 days' : 'Not checked yet';
    },

    addTime(f) {
        const t = this.newTime;
        this.newTime = '';
        if (t && !this.draft[f.key].includes(t)) this.draft[f.key] = [...this.draft[f.key], t].sort();
    },

    dropTime(f, t) {
        this.draft[f.key] = this.draft[f.key].filter((x) => x !== t);
    },

    /**
     * Ask for a queued run (a connection test or a job). The page never calls Shopify or BOS: it only queues, then looks every 10 s for up to
     * 2 minutes for a run newer than the click (`lastOf` reads the newest). Only the Connections and Jobs data is refreshed: unsaved edits stay.
     * `done` is the word for success ("passed", "finished"); `none` says what it means when no run shows up.
     */
    async ask(id, url, label, lastOf, done, none) {
        if (this.busy[id]) return;
        const before = lastOf()?.at ?? null;
        this.busy[id] = true;
        const r = await call('POST', url);
        if (!r || !r.ok) {
            this.busy[id] = false;
            if (r?.data.reload) return location.reload();
            return r && this.say(say(r));
        }
        this.say(r.data.queued ? `${label} queued. The result shows here in about a minute.` : r.data.message);
        for (let i = 0; i < 12; i++) {
            await sleep(10000);
            const n = await call('GET', '/api/settings');
            if (!n?.ok) continue;
            this.jobs = n.data.jobs;
            this.conn = n.data.connections;
            const last = lastOf();
            if (last && last.at !== before && last.status !== 'running') {
                this.busy[id] = false;
                return this.say(last.status === 'done' ? `${label} ${done}` : `${label} failed`);
            }
        }
        this.busy[id] = false;
        this.say(none);
    },

    test(name) {
        const label = { erp: 'ERP test', bos_api: 'BOS order API test' }[name] ?? 'Shopify test';
        return this.ask(name, `/api/settings/connections/${name}/test`, label, () => this.conn[name].last, 'passed', 'No result yet. The background worker may not be running.');
    },

    runNow(j) {
        return this.ask('job:' + j.key, `/api/settings/jobs/${j.key}/run`, j.name, () => this.jobs.find((x) => x.key === j.key).last, 'finished',
            'No new run was recorded. Either there was nothing to do, or the background worker is not running.');
    },

    // ---- display
    /** The status chip of a connection from the last run of the jobs that use it. */
    link: (last) =>
        !last ? { cls: 's-used', text: 'No run yet' } : last.status === 'failed' ? { cls: 's-returned', text: 'Last run failed' } : { cls: 's-issued', text: 'Connected' },

    runChip: (status) => ({ done: { cls: 's-issued', text: 'OK' }, failed: { cls: 's-returned', text: 'Failed' }, running: { cls: 's-review', text: 'Running' } })[status],

    lastLine(last) {
        return last ? `Last used ${this.ago(last.at)}.` : 'Nothing has used it yet on this server.';
    },

    ago(iso) {
        const m = Math.round((Date.now() - new Date(iso)) / 60000);
        if (m < 1) return 'just now';
        if (m < 60) return `${m} min ago`;
        if (m < 1440) return `${Math.round(m / 60)} h ago`;
        return when(iso);
    },

    say(text) {
        this.msg = text;
        clearTimeout(this.timer);
        this.timer = setTimeout(() => (this.msg = ''), 3000);
    },
}));
