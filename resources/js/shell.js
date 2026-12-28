import Alpine from 'alpinejs';
import { stopPulse } from './pulse.js';
import { bell } from './bell.js';
import { finder, lookup } from './find.js';
import { install } from './install.js';
import { call, dropRequests, painted, say } from './http.js';
import { inApp, page as getPage, preload } from './pages.js';
import { arrive, enter } from './back.js';
import { arrived } from './flood.js';
import './scrollbar.js';

/*
 * The signed-in staff shell. The Blade page carries no data: this reads GET /api/me (name, role, the pages this
 * person can open) and draws the nav and the account menu. See docs/design.md, "Layout and navigation".
 */

// Icon paths from docs/design/prototype.html (24x24, stroked)
const icons = {
    home: 'M3.800 10.800 10.700 4.600a2 2 0 0 1 2.600 0l6.900 6.200V18a2 2 0 0 1-2 2H5.800a2 2 0 0 1-2-2zM9.500 20v-4.500a1 1 0 0 1 1-1h3a1 1 0 0 1 1 1V20',
    dash: 'M5.500 4h3.500A1.500 1.500 0 0 1 10.500 5.500v6A1.500 1.500 0 0 1 9 13H5.500A1.500 1.500 0 0 1 4 11.500v-6A1.500 1.500 0 0 1 5.500 4zM15 11h3.500a1.500 1.500 0 0 1 1.500 1.500v6a1.500 1.500 0 0 1-1.500 1.500H15a1.500 1.500 0 0 1-1.500-1.500v-6A1.500 1.500 0 0 1 15 11zM15 4h3.500A1.500 1.500 0 0 1 20 5.500v1A1.500 1.500 0 0 1 18.500 8H15a1.500 1.500 0 0 1-1.500-1.500v-1A1.500 1.500 0 0 1 15 4zM5.500 16h3.500a1.500 1.500 0 0 1 1.500 1.500v1A1.500 1.500 0 0 1 9 20H5.500A1.500 1.500 0 0 1 4 18.500v-1A1.500 1.500 0 0 1 5.500 16z',
    requests: 'M7 3.500h7l5 5V18.500a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-13a2 2 0 0 1 2-2zM14 3.500v5h5M9 13h6M9 16.500h4',
    vouchers: 'M4.500 6.500h15A1.500 1.500 0 0 1 21 8v1.800a2.250 2.250 0 0 0 0 4.400V16a1.500 1.500 0 0 1-1.500 1.500h-15A1.500 1.500 0 0 1 3 16v-1.800a2.250 2.250 0 0 0 0-4.400V8a1.500 1.500 0 0 1 1.500-1.500zM14.500 7v1.500M14.500 11v2M14.500 15.500V17',
    customers: 'M12 4a4 4 0 1 0 .01 0M4 21c0-5 4-7 8-7s8 2 8 7',
    ras: 'M3.500 8 12 4l8.500 4v8.500L12 20.500l-8.500-4zM3.500 8l8.500 4 8.500-4M12 12v8.500',
    file: 'M12 5v14M5 12h14',
    orders: 'M6 8h12l1 12H5zM9 10V7a3 3 0 0 1 6 0v3',
    items: 'M12 3c4 0 7 6 7 10.500a7 7 0 0 1-14 0C5 9 8 3 12 3z',
    issues: 'M12 4 3 19.500h18zM12 10v4M12 17v.01',
    reasons: 'M9 5 4 10l5 5M4 10h10a5 5 0 0 1 0 10h-3',
    roles: 'M12 3l7.5 3v5.5c0 4.700-3.200 8.300-7.500 9.700-4.300-1.400-7.500-5-7.500-9.700V6zM9 12l2.200 2.200L15.500 10',
    users: 'M9 11a3.5 3.5 0 1 0-.01 0M2.5 20c0-4 3-6 6.500-6s6.500 2 6.500 6M16 4.500a3.500 3.500 0 0 1 0 6.500M18 14c2.500.700 3.500 3 3.500 6',
    settings: 'M4 7h9M17 7h3M4 17h3M11 17h9M15 4.500v5M9 14.500v5',
    logs: 'M12 7v5l3 2M12 3a9 9 0 1 0 .01 0',
    api: 'M8 8l-4 4 4 4M16 8l4 4-4 4M13.500 5l-3 14',
    eye: 'M2.500 12S6 5.500 12 5.500 21.500 12 21.500 12 18 18.500 12 18.500 2.500 12 2.500 12zM12 9a3 3 0 1 0 .01 0',
    exit: 'M10 4H6a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h4M15 8l4 4-4 4M19 12H9.500',
    search: 'M11 4a7 7 0 1 0 .01 0M16 16l5 5',
    me: 'M12 4a4 4 0 1 0 .01 0M4 21c0-5 4-7 8-7s8 2 8 7',
    more: 'M5.500 4.500h4a1 1 0 0 1 1 1v4a1 1 0 0 1-1 1h-4a1 1 0 0 1-1-1v-4a1 1 0 0 1 1-1zM14.500 4.500h4a1 1 0 0 1 1 1v4a1 1 0 0 1-1 1h-4a1 1 0 0 1-1-1v-4a1 1 0 0 1 1-1zM5.500 13.500h4a1 1 0 0 1 1 1v4a1 1 0 0 1-1 1h-4a1 1 0 0 1-1-1v-4a1 1 0 0 1 1-1zM14.500 13.500h4a1 1 0 0 1 1 1v4a1 1 0 0 1-1 1h-4a1 1 0 0 1-1-1v-4a1 1 0 0 1 1-1z',
    sun: 'M12 8a4 4 0 1 0 .01 0M12 2.500v2M12 19.500v2M2.500 12h2M19.500 12h2M5.300 5.300l1.400 1.400M17.300 17.300l1.400 1.400M5.300 18.700l1.400-1.400M17.300 6.700l1.400-1.400',
    moon: 'M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z',
    screen: 'M5 4.5h14a2 2 0 0 1 2 2V15a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6.5a2 2 0 0 1 2-2zM9 21h6M12 17v4',
};

// Theme: kept in this browser (no query). Auto removes the override, so the device's light or dark setting decides.
const themes = [['light', 'Light', 'sun'], ['dark', 'Dark', 'moon'], ['auto', 'Auto', 'screen']];
const savedTheme = () => {
    try {
        const t = localStorage.getItem('vouchify-theme');
        return t === 'light' || t === 'dark' ? t : 'auto';
    } catch {
        return 'auto';
    }
};

const store = {
    get: (key) => {
        try {
            return JSON.parse(localStorage.getItem(key));
        } catch {
            return null;
        }
    },
    set: (key, value) => {
        try {
            localStorage.setItem(key, JSON.stringify(value));
        } catch {}
    },
};

// Back or Forward can restore a page from the browser's memory without asking the server. For a signed-in page
// that could show it after logging out: when that happens, reload, and the server sends a signed-out visitor to login.
addEventListener('pageshow', (e) => e.persisted && location.reload());

Alpine.data('shell', () => ({
    icons,
    themes,
    theme: savedTheme(),
    me: null,
    pages: [],
    key: '',
    typing: false, // a text box has focus (the keyboard is open on a phone): the bottom bar steps aside
    wizard: false, // the phone's 3-step filing wizard is open (slice 33b): it has its own Back / Next dock, so the bar steps aside
    // the last layout, so the sidebar is already there on the first paint (the layout also sets these classes)
    side: store.get('vouchify-side') === 1,
    mini: store.get('vouchify-mini') ?? innerWidth < 1180,

    // page search (the pill at the top, with the sidebar): the pages that match what was typed, in nav order
    palQ: '',
    palI: 0,
    reqs: [], // requests that match what was typed (slice 29), listed under the pages: up to 5
    askReqs: null,

    get palList() {
        const q = this.palQ.trim().toLowerCase();
        return this.pages.filter((p) => !q || p.label.toLowerCase().includes(q));
    },

    palType() {
        this.palI = 0;
        const q = this.palQ.trim();
        if (q && this.me?.find) this.askReqs(q);
        else {
            this.askReqs.stop(); // a search still on its way
            this.reqs = [];
        }
    },

    openPalette() {
        const d = this.$refs.pal;
        if (d.open) return;
        this.palQ = '';
        this.palI = 0;
        this.reqs = [];
        d.showModal();
        this.$refs.palq.focus();
    },

    palKey(e) {
        const pages = this.palList.length;
        const n = pages + this.reqs.length;
        if (/^Arrow(Up|Down)$/.test(e.key) && n) {
            e.preventDefault();
            this.palI = (this.palI + (e.key === 'ArrowDown' ? 1 : -1) + n) % n;
            this.$nextTick(() => this.$refs.pal.querySelector('[aria-selected=true]')?.scrollIntoView({ block: 'nearest' }));
        } else if (e.key === 'Enter' && this.palI < n) {
            e.preventDefault();
            this.$refs.pal.close();
            dispatchEvent(new CustomEvent('go', { detail: this.palI < pages ? this.palList[this.palI].url : `/requests/${this.reqs[this.palI - pages].id}` }));
        }
    },

    // Home is the Dashboard for whoever holds dashboard.view: /api/me gives that page the 'dash' icon
    get isDash() {
        return this.pages.find((p) => p.key === 'home')?.icon === 'dash';
    },

    // File is not in a customer's menu (it is the egg), so its name is given here (QA-32)
    get title() {
        return this.pages.find((p) => p.key === this.key)?.label ?? (this.key === 'file' ? 'File a request' : '');
    },

    // phone tabs, never more than 4 (the egg takes the middle): up to 3 pages show as they are, plus Me. More pages:
    // the first 3 plus More (Me stays in the top bar). A customer's four pages all show (the prototype's customer dock, slice 34b).
    get tabs() {
        const p = this.pages;
        if (this.me?.role === 'Customer' && p.length === 4) return p;
        return p.length > 3
            ? [...p.slice(0, 3), { key: 'more', label: 'More', icon: 'more' }]
            : [...p, { key: 'me', label: 'Me', icon: 'me' }];
    },

    // the pages behind More, under the sidebar's group names
    get moreGroups() {
        const groups = [];
        for (const p of this.pages.slice(3)) {
            const g = groups.find((x) => x.name === p.group);
            if (g) g.items.push(p);
            else groups.push({ name: p.group, items: [p] });
        }
        return groups;
    },

    get inMore() {
        return this.pages.slice(3).some((p) => p.key === this.key);
    },

    count(t) {
        return this.me?.counts?.[t.key] || 0;
    },

    tab(t, el) {
        if (t.key === 'me') this.openMenu(el);
        else this.openMore();
    },

    openMore() {
        const m = this.$refs.more;
        m.className = 'menu';
        m.style.cssText = '';
        m.showModal();
    },

    pvErr: '',

    /** The tester's customer preview switch (docs/rules.md, Customer preview): a full reload, so every part of the page swaps owner. */
    async previewSet(on) {
        if (!!this.me.preview?.on === on) return;
        const r = await call('POST', '/api/my/preview', { on });
        if (!r) return;
        if (r.ok || r.data.reload) return location.reload();
        this.pvErr = say(r);
    },

    async init() {
        this.key = this.$root.dataset.k;
        this.askReqs = lookup((items) => (this.reqs = this.palQ.trim() ? items.slice(0, 5) : []));
        const field = (e) => e.target.closest('input:not([type=checkbox],[type=radio],[type=button],[type=submit]), textarea, select');
        addEventListener('focusin', (e) => (this.typing = !!field(e)));
        addEventListener('focusout', () => (this.typing = false));
        addEventListener('wizard', (e) => (this.wizard = !!e.detail));

        // the yolk bar follows the current page: after the nav draws, after the menu folds, and on resize
        this.$watch('pages', () => this.$nextTick(() => this.yolk()));
        this.$watch('mini', () => setTimeout(() => this.yolk(), 340));
        addEventListener('resize', () => this.yolk());
        addEventListener('keydown', (e) => {
            const typing = e.target.closest('input, textarea, select, [contenteditable]');
            if (e.key === '[' && !typing) this.fold();
            // / or Ctrl+K opens page search, with the sidebar on a desktop screen
            const hot = (e.key === 'k' && (e.ctrlKey || e.metaKey)) || (e.key === '/' && !e.ctrlKey && !e.metaKey && !typing);
            if (hot && this.side && matchMedia('(min-width: 821px)').matches && !document.querySelector('dialog[open]')) {
                e.preventDefault();
                this.openPalette();
            }
        });

        this.$watch('key', (k) => {
            this.$root.dataset.k = k; // the phone's top bar: the logo on Home, the page title elsewhere (shell.css)
            this.$nextTick(() => this.yolk());
            Alpine.store('install').home = k === 'home';
            Alpine.store('install').pop();
        });
        Alpine.store('install').start(this.key === 'home');
        this.wireNav();
        addEventListener('open-bell', () => this.openNotes([...document.querySelectorAll('.bell')].find((b) => b.offsetParent)));

        try {
            const res = await fetch('/api/me', { headers: { Accept: 'application/json' } });
            if (res.status === 401) return location.assign('/login');
            this.me = await res.json();
            this.pages = this.me.pages;
            if (this.me.bell) Alpine.store('bell').start(); // the bell polls from here on, on every screen
            // five or more pages get the sidebar; remember it for next time
            this.side = this.pages.length >= 5;
            store.set('vouchify-side', this.side ? 1 : 0);
            this.preloadBar();
            // first sign-in: the Guide starts by itself, on Home only (not under someone opening a link, nor the egg's /home#crack)
            if (this.me.tour?.steps.length && !this.me.tour.seen && this.key === 'home' && !location.hash) {
                Alpine.store('install').hold = true;
                arrived.then(() => this.guide());
            }
        } catch {
            this.me = { name: 'Account', email: '', role: '', pages: [] };
        }
    },

    // The Guide (walkthrough.js): its code and styles load only when it is about to show
    async guide() {
        try {
            (await import('./walkthrough.js')).startGuide(this);
        } catch {
            Alpine.store('install').hold = false; // it could not load: the page works without it
        }
    },

    // In-place navigation (docs/design.md, Layout and navigation): a click on a link inside the app marks its tab at once, takes the page
    // from memory (pages.js) or fetches it with its scripts and styles, then swaps only <main>. Anything unexpected falls back to a normal load.
    navSeq: 0,

    /** The link under this event, when the in-place navigation takes it. */
    link(e) {
        const a = e.target.closest?.('a[href]');
        return a && !a.target && !a.hasAttribute('download') && a.origin === location.origin && this.$root.contains(a) && inApp(a.pathname) ? a : null;
    },

    wireNav() {
        document.addEventListener('click', (e) => {
            const a = this.link(e);
            if (!a || e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            if (a.pathname === location.pathname && a.search === location.search && a.hash) return; // a jump inside the page
            e.preventDefault();
            a.closest('dialog')?.close();
            this.visit(a.href);
        });
        addEventListener('go', (e) => this.visit(e.detail));
        addEventListener('popstate', () => this.visit(location.href, false));

        // the page is on its way before the tap ends: when a finger lands on a link, or a mouse rests on it (not when it only passes over)
        let rest = 0;
        document.addEventListener('pointerover', (e) => {
            clearTimeout(rest);
            const a = this.link(e);
            if (a) rest = setTimeout(() => preload(a.href), e.pointerType === 'mouse' ? 60 : 0);
        }, { passive: true });
    },

    // on a phone the bar's pages are fetched while nothing else happens, one after another (not when the person saves data)
    preloadBar() {
        if (!matchMedia('(max-width: 820px)').matches || navigator.connection?.saveData) return;
        const urls = [...this.tabs.map((t) => t.url), this.me.file].filter(Boolean);
        arrived.then(() => (window.requestIdleCallback ?? ((f) => setTimeout(f, 800)))(async () => {
            for (const url of urls) await preload(url);
        }, { timeout: 2500 }));
    },

    /** The nav entry an address belongs to, known before its page is here: a request belongs to Requests. */
    keyFor(path) {
        if (path === this.me?.file) return 'file';
        return this.pages.find((p) => p.url === path.replace(/\/\d+$/, ''))?.key;
    },

    async visit(url, push = true) {
        const u = new URL(url, location.href);
        const seq = ++this.navSeq;
        const old = () => seq !== this.navSeq; // a newer click won
        const here = document.getElementById('main');
        dropRequests(); // nobody waits for the old screen's answers any more
        this.key = this.keyFor(u.pathname) ?? this.key;

        let left = false;
        const leave = () => {
            if (left) return;
            left = true;
            enter(push && u); // first: it notes the scroll while the rows are still there, and the next screen reads the address when it starts
            const gone = [...here.children];
            Alpine.mutateDom(() => here.replaceChildren());
            painted().then(() => gone.forEach((c) => Alpine.destroyTree(c))); // clearing a long list takes a moment: the next screen is drawn first
            stopPulse(); // the next screen that shows requests starts it again
            this.wizard = false; // the filing wizard, if it was open, is gone
            scrollTo(0, 0);
        };
        // the page is not in memory and takes a moment: its outline shows meanwhile
        const slow = setTimeout(() => {
            if (old()) return;
            leave();
            here.replaceChildren(document.getElementById('page-sk').content.cloneNode(true));
        }, 60);

        try {
            const page = await getPage(u);
            clearTimeout(slow);
            await painted(); // the tab first: a heavy screen may take a moment to draw
            if (old()) return;
            leave();
            page.sheets.forEach((l) => (l.media = 'all'));
            document.title = page.title;
            this.key = page.key;
            here.replaceChildren(...document.importNode(page.main, true).childNodes); // a copy: the page stays in memory for the next visit
            arrive(here);
            here.focus({ preventScroll: true });
            if (!matchMedia('(prefers-reduced-motion: reduce)').matches) here.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 80, easing: 'ease-out' });
        } catch {
            clearTimeout(slow);
            if (!old()) location.assign(u);
        }
    },

    initials(name) {
        return name
            .split(/\s+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((w) => w[0].toUpperCase())
            .join('');
    },

    setTheme(value) {
        this.theme = value;
        const root = document.documentElement;
        if (value === 'auto') delete root.dataset.theme;
        else root.dataset.theme = value;
        try {
            value === 'auto' ? localStorage.removeItem('vouchify-theme') : localStorage.setItem('vouchify-theme', value);
        } catch {}
    },

    fold() {
        if (!this.side) return;
        this.mini = !this.mini;
        store.set('vouchify-mini', this.mini);
    },

    yolk() {
        const bar = this.$refs.yolk;
        const current = this.$root.querySelector('#nav a[aria-current]');
        bar.hidden = !(this.side && current);
        if (bar.hidden) return;
        bar.style.height = current.offsetHeight - 16 + 'px';
        bar.style.transform = `translateY(${current.offsetTop + 8}px)`;
    },

    // opens under the avatar (top bar) or above it (sidebar, bottom of the screen); a bottom sheet on phones
    openMenu(btn = this.$refs.me) {
        const menu = this.$refs.menu;
        const q = btn.getBoundingClientRect();
        const up = q.top > innerHeight / 2;

        menu.className = 'menu acct' + (up ? ' up' : '');
        menu.style.inset = up
            ? `auto auto ${innerHeight - q.top + 12}px ${q.left}px`
            : `${q.bottom + 12}px ${Math.max(12, document.documentElement.clientWidth - q.right)}px auto auto`;
        menu.style.maxHeight = (up ? q.top : innerHeight - q.bottom) - 24 + 'px';
        menu.style.transformOrigin = up ? '0 100%' : '100% 0';
        this.$refs.me.setAttribute('aria-expanded', 'true');
        menu.showModal();
    },

    // the bell's dropdown: under the bell, right-aligned (the bell is at the right end of the pill row and of the top bar); a bottom sheet on phones
    openNotes(btn) {
        const menu = this.$refs.notes;
        if (!btn || menu.open) return;
        const q = btn.getBoundingClientRect();

        menu.className = 'menu nm';
        menu.style.inset = `${q.bottom + 12}px ${Math.max(12, document.documentElement.clientWidth - q.right)}px auto auto`;
        menu.style.maxHeight = innerHeight - q.bottom - 24 + 'px';
        menu.style.transformOrigin = '100% 0';
        btn.setAttribute('aria-expanded', 'true');
        menu.showModal();
        Alpine.store('bell').load(); // the list is never older than the click
    },
}));

Alpine.data('finder', finder);
Alpine.store('bell', bell);
Alpine.store('install', install);
Alpine.start();
