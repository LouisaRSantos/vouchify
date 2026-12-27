import Alpine from 'alpinejs';

/*
 * Install on the phone (slice 36). Android and desktop Chrome or Edge hand over `beforeinstallprompt`: the row and the
 * pop-up then run the browser's own install window. iPhone Safari has no such event, so they show the 3 steps instead.
 * Anywhere else, or once installed, `kind` stays '' and nothing shows. No request, no query. See docs/design.md, Install on the phone.
 */

const ua = navigator.userAgent;
const standalone = () => matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
const apple = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
const safari = apple && !/CriOS|FxiOS|EdgiOS|OPiOS/.test(ua);
const OFF = 'vouchify-install-off';
let evt = null; // the browser's install prompt, good for one use (kept out of the store: Alpine's proxy breaks native events)

export const install = {
    kind: safari && !standalone() ? 'ios' : '', // '' (nothing), 'prompt' (the browser installs) or 'ios' (the steps)
    steps: false, // the steps are open in the profile row (iPhone)
    ready: false, // 2 seconds after the shell started: the page and its data come first
    home: false, // the Home page is on screen
    off: false, // closed for good on this device
    hold: false, // the Guide is about to show or showing (walkthrough.js): the pop-up waits
    update: false, // a new version took over while this page was open: "Update available"
    dlg: null,
    mobile: matchMedia('(pointer: coarse)').matches,
    device: /iPad/.test(ua) || (apple && !/iPhone/.test(ua)) ? 'iPad' : 'iPhone',

    get hint() {
        return this.mobile ? 'Add it to your home screen' : 'Opens in its own window';
    },

    start(home) {
        this.home = home;
        try {
            this.off = localStorage.getItem(OFF) === '1';
        } catch {}
        setTimeout(() => {
            this.ready = true;
            this.pop();
        }, 2000);
    },

    // the one-time pop-up: only on Home, only once, never over another dialog
    pop() {
        const d = this.dlg;
        if (!d || this.hold || !this.ready || !this.home || !this.kind || this.off || document.querySelector('dialog[open]')) return;
        d.showModal();
    },

    // however it closes (Install, Not now, the cross, outside, Esc) it does not come back on this device
    dismiss() {
        this.off = true;
        try {
            localStorage.setItem(OFF, '1');
        } catch {}
    },

    async run() {
        if (!evt) {
            this.steps = !this.steps;
            return;
        }
        const e = evt;
        evt = null;
        try {
            e.prompt();
            if ((await e.userChoice).outcome !== 'accepted') this.kind = '';
        } catch {
            this.kind = ''; // the browser refused (no tap behind it): hide the row rather than show one that does nothing
        }
    },
};

addEventListener('beforeinstallprompt', (e) => {
    if (standalone()) return;
    e.preventDefault(); // keep the event; the row and the pop-up start it
    const s = Alpine.store('install');
    evt = e;
    s.kind = 'prompt';
    s.pop();
});

addEventListener('appinstalled', () => {
    const s = Alpine.store('install');
    s.kind = '';
    evt = null;
    s.dlg?.open && s.dlg.close();
});

// public/sw.js keeps the built files and icons and shows the offline page (docs/optimization.md, Installed app).
// 'none': each check asks the server for sw.js and its list, never the browser's own copy.
// A new build takes over at once; a page that was already open on the old one offers to reload (`update`).
if ('serviceWorker' in navigator) {
    const had = !!navigator.serviceWorker.controller;
    navigator.serviceWorker.addEventListener('controllerchange', () => had && (Alpine.store('install').update = true));
    addEventListener('load', () => navigator.serviceWorker.register('/sw.js', { updateViaCache: 'none' }).catch(() => {}));
}
