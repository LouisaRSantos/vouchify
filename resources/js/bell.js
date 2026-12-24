import { call } from './http.js';

/*
 * The bell (slice 27a, docs/rules.md, Notifications). One store for the whole shell: it polls GET /api/notifications on the
 * interval the server gives (`poll`, seconds, the Settings screen), keeps the list for the dropdown, and tells the person
 * about new ones with a small toast and a soft chime. Nothing is pushed: the hosting has no daemon.
 *  - Polls only while the tab is visible and the person is active (10 minutes without mouse, key or touch pauses it, because a
 *    polling tab would keep the session alive for ever). A failed poll waits twice as long, up to 5 minutes.
 *  - The first answer is only the baseline (what was already waiting shows in the count, not as toasts).
 *  - It lives in the shell, so an in-place page swap never stops it.
 */
const IDLE = 10 * 60 * 1000;
const MAX_WAIT = 5 * 60 * 1000;
const SHOW = 3000; // a toast lasts this long (the fade in bell.css is the same length)
const EVENTS = ['pointerdown', 'keydown', 'touchstart', 'scroll'];

// icon paths (24x24, stroked), from the prototype
export const ICONS = {
    bell: 'M6 16.500V11a6 6 0 0 1 12 0v5.500l1.500 2h-15zM10 21.300h4',
    requests: 'M7 3.500h7l5 5V18.500a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-13a2 2 0 0 1 2-2zM14 3.500v5h5M9 13h6M9 16.500h4',
    logistics: 'M2 6h12v11H2zM14 10h4l4 4v3h-8M7 15.500a2 2 0 1 0 .01 0M18 15.500a2 2 0 1 0 .01 0',
    ras: 'M3.500 8 12 4l8.500 4v8.500L12 20.500l-8.500-4zM3.500 8l8.500 4 8.500-4M12 12v8.500',
    reasons: 'M9 5 4 10l5 5M4 10h10a5 5 0 0 1 0 10h-3',
    peso: 'M8 20V5h5a4 4 0 0 1 0 8H8M5 7.800h14M5 10.500h14',
    bolt: 'M13 3 5 13.500h6L10 21l8.500-10.500H12z',
    // the customer's (slice 35), from the prototype
    as: 'M12 3l7 3v6c0 5-4 8-7 9-3-1-7-4-7-9V6zM9 12l2 2 4-4',
    bag: 'M6 8h12l1 12H5zM9 10V7a3 3 0 0 1 6 0v3',
    vouchers: 'M4.500 6.500h15A1.500 1.500 0 0 1 21 8v1.800a2.250 2.250 0 0 0 0 4.400V16a1.500 1.500 0 0 1-1.500 1.500h-15A1.500 1.500 0 0 1 3 16v-1.800a2.250 2.250 0 0 0 0-4.400V8a1.500 1.500 0 0 1 1.500-1.500zM14.500 7v1.500M14.500 11v2M14.500 15.500V17',
    x: 'M6 6l12 12M18 6 6 18',
};

const soundOn = () => {
    try {
        return localStorage.getItem('vouchify-sound') !== 'off';
    } catch {
        return true;
    }
};

const dayFmt = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila' }); // yyyy-mm-dd, to tell days apart
const timeFmt = new Intl.DateTimeFormat('en-US', { timeZone: 'Asia/Manila', hour: 'numeric', minute: '2-digit' });

export const bell = {
    on: false, // this person has a bell (GET /api/me `bell`)
    items: [],
    unread: 0,
    toasts: [],
    sound: soundOn(),
    icons: ICONS,

    ready: false, // the first answer has come: from now on a new notification is announced
    seen: new Set(),
    wait: 30000,
    timer: 0,
    active: Date.now(),
    started: false,
    toastKey: 0,
    ctx: null,

    start() {
        if (this.started) return;
        this.started = true;
        this.on = true;
        for (const e of EVENTS) addEventListener(e, () => this.touch(), { passive: true });
        document.addEventListener('visibilitychange', () => document.hidden || this.load());
        this.load();
    },

    touch() {
        const idle = Date.now() - this.active >= IDLE;
        this.active = Date.now();
        if (idle) this.load(); // back after a pause: catch up now
    },

    async load() {
        clearTimeout(this.timer);
        if (!document.hidden && Date.now() - this.active < IDLE) {
            try {
                const r = await call('GET', '/api/notifications', undefined, { keep: true });
                if (r?.ok) this.apply(r.data);
                else if (r) this.wait = Math.min(this.wait * 2, MAX_WAIT);
            } catch {
                this.wait = Math.min(this.wait * 2, MAX_WAIT);
            }
        }
        this.timer = setTimeout(() => this.load(), this.wait);
    },

    apply(d) {
        this.wait = Math.max(15, Number(d.poll) || 30) * 1000; // a changed Settings value arrives with the next answer
        const fresh = d.items.filter((i) => i.unread && !this.seen.has(i.id));
        d.items.forEach((i) => this.seen.add(i.id));
        this.items = d.items;
        this.unread = d.unread;
        if (this.ready && fresh.length) this.announce(fresh);
        this.ready = true;
    },

    // what changed since the last answer: a toast each (a single one past three), one chime, the bell swings once
    announce(fresh) {
        if (fresh.length > 3) this.toast({ tone: '', icon: 'bell', title: `${fresh.length} new notifications`, sub: `${fresh[0].title}, and ${fresh.length - 1} more`, many: true });
        else [...fresh].reverse().forEach((i) => this.toast(i));
        this.chime();
        for (const b of document.querySelectorAll('.bell')) {
            b.classList.remove('ring');
            void b.offsetWidth; // restart the animation
            b.classList.add('ring');
        }
    },

    toast(n) {
        const t = { ...n, key: ++this.toastKey };
        while (this.toasts.length >= 3) this.toasts.shift();
        this.toasts.push(t);
        // the fade is CSS; this timer takes it away once it is invisible. Pointing at it holds it, leaving starts it again.
        t.hold = () => clearTimeout(t.timer);
        t.leave = () => {
            clearTimeout(t.timer);
            t.timer = setTimeout(() => this.drop(t.key), SHOW + 350);
        };
        t.leave();
    },

    // gone: the ones below close the gap smoothly, then the toast leaves the list
    drop(key, el = document.querySelector(`#notes [data-k="${key}"]`)) {
        const done = () => (this.toasts = this.toasts.filter((t) => t.key !== key));
        if (!el || matchMedia('(prefers-reduced-motion: reduce)').matches) return done();
        const h = el.offsetHeight;
        el.style.cssText += `;opacity:0;animation:none;overflow:hidden`;
        el.animate([{ height: h + 'px' }, { height: '0px', marginBottom: '-.45rem', paddingTop: 0, paddingBottom: 0, borderWidth: 0 }], { duration: 200, easing: 'ease-out', fill: 'forwards' });
        setTimeout(done, 200);
    },

    // two soft sine notes (E6, A6), 0.35 s, quiet. Made in the browser: no sound file to load.
    chime() {
        if (!this.sound) return;
        try {
            this.ctx ??= new AudioContext();
            this.ctx.resume?.();
            const t = this.ctx.currentTime;
            [[1318.5, 0], [1760, 0.09]].forEach(([f, d]) => {
                const o = this.ctx.createOscillator();
                const g = this.ctx.createGain();
                o.type = 'sine';
                o.frequency.value = f;
                g.gain.setValueAtTime(0, t + d);
                g.gain.linearRampToValueAtTime(0.08, t + d + 0.012);
                g.gain.exponentialRampToValueAtTime(0.0001, t + d + 0.32);
                o.connect(g).connect(this.ctx.destination);
                o.start(t + d);
                o.stop(t + d + 0.34);
            });
        } catch {} // no audio in this browser: the toast is enough
    },

    setSound(v) {
        this.sound = v;
        try {
            localStorage.setItem('vouchify-sound', v ? 'on' : 'off');
        } catch {}
        if (v) this.chime(); // hear what it sounds like
    },

    // a notification (toast or dropdown row) was opened: it is read, and the request opens
    open(n) {
        if (n.many) return dispatchEvent(new CustomEvent('open-bell'));
        const item = this.items.find((i) => i.id === n.id);
        if (item?.unread) {
            item.unread = false;
            this.unread = Math.max(0, this.unread - 1);
        }
        call('POST', '/api/notifications/read', { id: n.id }, { keep: true });
        document.getElementById('notes-dlg')?.close();
        // a customer's notice (slice 35) carries `action`: crack opens Home's reveal (a `crack` event on Home, /home#crack elsewhere), open their own request screen
        if (n.action === 'crack') return dispatchEvent(location.pathname === '/home' ? new CustomEvent('crack') : new CustomEvent('go', { detail: '/home#crack' }));
        if (n.action) return dispatchEvent(new CustomEvent('go', { detail: `/my-requests/${n.request_id}` }));
        const pop = document.querySelector('dialog.rqm') && document.getElementById('app').classList.contains('side');
        dispatchEvent(pop ? new CustomEvent('rq-open', { detail: n.request_id }) : new CustomEvent('go', { detail: `/requests/${n.request_id}` }));
    },

    readAll() {
        this.items.forEach((i) => (i.unread = false));
        this.unread = 0;
        call('POST', '/api/notifications/read', { all: true }, { keep: true });
    },

    // "Today" shows the time; earlier days say how long ago, in Manila days
    when(iso) {
        const d = new Date(iso);
        const days = Math.round((new Date(dayFmt.format(new Date())) - new Date(dayFmt.format(d))) / 864e5);
        return days <= 0 ? timeFmt.format(d) : days === 1 ? 'Yesterday' : `${days} days ago`;
    },

    get fresh() {
        return this.items.filter((i) => i.unread);
    },

    get old() {
        return this.items.filter((i) => !i.unread);
    },
};
