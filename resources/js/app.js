import Alpine from 'alpinejs';
import './scrollbar.js';

const loadScript = (src) =>
    new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = src;
        s.async = true;
        s.fetchPriority = 'low';
        s.onload = resolve;
        s.onerror = () => reject(new Error('Could not load ' + src));
        document.head.append(s);
    });

// Cheap check, before spending 600 KB on three.js.
const hasWebGL = () => {
    try {
        const gl = document.createElement('canvas').getContext('webgl2') || document.createElement('canvas').getContext('webgl');
        gl?.getExtension('WEBGL_lose_context')?.loseContext();
        return !!gl;
    } catch {
        return false;
    }
};

/*
 * The login egg. The page and the form come first, with a still picture of the egg. The 3D egg loads beside them, at low
 * priority, and takes the picture's place when ready. `flat` says it is not coming (no WebGL, a failed load, or not within
 * 4 s): only reduced motion needs that, to show the picture it otherwise hides. Pattern: "Heavy visuals" in docs/design.md.
 */
Alpine.data('eggLoader', (threeUrl) => ({
    ready: false,
    flat: false,
    egg: null,

    async init() {
        if (!hasWebGL()) return (this.flat = true);

        const slow = setTimeout(() => (this.flat = !this.ready), 4000);
        try {
            // three must run first (egg3d uses its global), but all of it loads in parallel; the shape is built in a worker
            const chunk = import('./egg3d.js');
            const shape = import('./shell3d.js').then((m) => m.eggShape());
            await loadScript(threeUrl);
            const { startLoginEgg } = await chunk;
            await window.splashDone; // building the egg is heavy: not under the installed app's splash
            const still = matchMedia('(prefers-reduced-motion: reduce)').matches;
            this.egg = await startLoginEgg(this.$refs.gl, this.$root, document.getElementById('stub'), still, await shape);
            requestAnimationFrame(() => (this.ready = true));
        } catch (error) {
            console.warn('3D egg unavailable, showing the flat egg.', error);
            this.flat = true;
        } finally {
            clearTimeout(slow);
        }
    },
}));

const wait = (ms) => new Promise((r) => setTimeout(r, ms));

/*
 * Sign-in form: JSON to POST /login, the answer shown on the card's error line. On success the egg bursts and an
 * orange circle floods the screen (prototype "enter"), then the next page slides the flood away (layouts/guest).
 */
const googleErrors = {
    google_off: 'Google sign-in is not set up yet.',
    google_cancelled: 'Google sign-in was cancelled.',
    google_failed: 'Google sign-in did not work. Try again.',
    google_denied: "This Google account can't sign in. Email biu@bounty.com.ph for help.",
};

Alpine.data('signIn', () => ({
    note: '',
    busy: false,
    show: false, // password visible
    remember: false, // Keep me signed in: sent with the password, and added to the Google link
    bad: false, // wrong sign-in: red borders + shake
    ok: false, // the note is good news (green)

    init() {
        addEventListener('password-changed', () => {
            this.ok = true;
            this.bad = false;
            this.note = 'Password changed. Sign in with your new password.';
        });
        // errors from /auth/google come back as /login?e=<code>; /login?e=password_changed follows a reset (slice 21c)
        const code = new URLSearchParams(location.search).get('e');
        if (code in googleErrors || code === 'password_changed') {
            this.ok = code === 'password_changed';
            this.note = this.ok ? 'Password changed. Sign in with your new password.' : googleErrors[code];
            history.replaceState(null, '', location.pathname);
        }
    },

    async submit(form) {
        if (this.busy) return;
        this.busy = true;
        this.note = '';
        this.ok = false;
        this.bad = false; // cleared first so the shake restarts on every wrong try
        try {
            const res = await fetch(form.action, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({ email: form.email.value, password: form.password.value, remember: this.remember }),
            });
            const body = await res.json().catch(() => ({}));
            if (res.ok) return await enter(body.redirect);
            this.bad = res.status === 401 || res.status === 422;
            this.note = res.status === 419 ? 'This page expired. Reload it and try again.' : body.message || 'Something went wrong. Try again.';
        } catch {
            this.note = 'No connection. Try again.';
        }
        this.busy = false;
    },
}));

/*
 * The emailed set-password page (slice 21b). The token is the last part of the address. The page asks GET /api/invite/{token}
 * first, so an expired link says so before anything is typed; then POST sets the password, and the person is signed in
 * like after a password sign-in (the egg bursts, the flood slides in).
 */
Alpine.data('setPassword', () => ({
    state: 'checking', // checking | ready | gone
    note: '',
    busy: false,
    show: false,
    bad: false,
    url: '/api/invite/' + location.pathname.split('/').pop(),

    async init() {
        try {
            const res = await fetch(this.url, { headers: { Accept: 'application/json' } });
            const body = await res.json().catch(() => ({}));
            this.state = res.ok ? 'ready' : 'gone';
            if (!res.ok) this.note = res.status === 429 ? 'Too many tries. Wait a minute and reload.' : body.message || 'This link has expired or was already used. Ask an admin for a new one.';
        } catch {
            this.state = 'gone';
            this.note = 'No connection. Reload the page.';
        }
    },

    async submit(form) {
        if (this.busy) return;
        this.busy = true;
        this.note = '';
        this.bad = false;
        try {
            const res = await fetch(this.url, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                body: JSON.stringify({ password: form.password.value, password_confirmation: form.confirm.value }),
            });
            const body = await res.json().catch(() => ({}));
            if (res.ok) return await enter(body.redirect);
            if (res.status === 410) this.state = 'gone';
            this.bad = res.status === 422;
            this.note = res.status === 419 ? 'This page expired. Reload it and try again.' : res.status === 429 ? 'Too many tries. Wait a minute.' : Object.values(body.errors ?? {})[0]?.[0] || body.message || 'Something went wrong. Try again.';
        } catch {
            this.note = 'No connection. Try again.';
        }
        this.busy = false;
    },
}));

/*
 * Forgot password (slice 21c-2). Step 1 asks POST /api/forgot (the answer never says whether the email has an account);
 * step 2 sends email + code + new password to POST /api/forgot/reset, then the card slides back to sign in (not signed in
 * here) with a green note. "Send a new code" waits `wait` seconds, as the server says.
 */
Alpine.data('forgot', (base = '/api/forgot') => ({
    step: 'email', // email | code
    email: '',
    note: '',
    busy: false,
    show: false,
    bad: false,
    left: 0, // seconds until a new code can be asked for
    minutes: 0,
    timer: null,
    code: '',
    pw: '',
    pw2: '',

    get masked() {
        return this.email.trim().replace(/^(.)[^@]*(@.*)$/, '$1•••$2');
    },

    async post(url, data) {
        const res = await fetch(url, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
            body: JSON.stringify(data),
        });
        const body = await res.json().catch(() => ({}));
        const msg = res.status === 419 ? 'This page expired. Reload it and try again.' : res.status === 429 ? 'Too many tries. Wait a minute.' : Object.values(body.errors ?? {})[0]?.[0] || body.message || 'Something went wrong. Try again.';
        return { res, body, msg };
    },

    async send(again = false) {
        if (this.busy || (again && this.left > 0)) return;
        this.busy = true;
        this.note = '';
        this.bad = false;
        try {
            const { res, body, msg } = await this.post(base, { email: this.email });
            if (res.ok) {
                this.step = 'code';
                this.minutes = body.minutes;
                this.countdown(body.wait);
                this.note = again ? 'We sent a new code if that email has an account.' : '';
            } else {
                this.bad = res.status === 422;
                this.note = msg;
            }
        } catch {
            this.note = 'No connection. Try again.';
        }
        this.busy = false;
    },

    countdown(seconds) {
        clearInterval(this.timer);
        this.left = seconds;
        if (seconds > 0) this.timer = setInterval(() => { if (--this.left <= 0) clearInterval(this.timer); }, 1000);
    },

    async reset(form) {
        if (this.busy) return;
        this.busy = true;
        this.note = '';
        this.bad = false;
        try {
            const { res, msg } = await this.post(base + '/reset', {
                email: this.email, code: this.code, password: this.pw, password_confirmation: this.pw2,
            });
            if (res.ok) {
                this.other();
                this.code = this.pw = this.pw2 = '';
                this.busy = false;
                return this.$dispatch('password-changed'); // the card slides to sign in; signIn shows the note
            }
            this.bad = res.status === 422;
            this.note = msg;
        } catch {
            this.note = 'No connection. Try again.';
        }
        this.busy = false;
    },

    other() {
        clearInterval(this.timer);
        this.step = 'email';
        this.note = '';
        this.left = 0;
    },
}));

/*
 * The sign-in card: Sign in, Forgot password and Set up your account side by side. The links slide to a panel without a
 * reload and put /forgot, /welcome or /login in the address, so Back and a direct link still work (docs/design.md, Login).
 */
Alpine.data('card', (start) => ({
    p: start,

    init() {
        addEventListener('popstate', () => this.go(location.pathname.match(/\/(forgot|welcome)$/)?.[1] ?? 'login'));
    },

    go(p, url) {
        if (p === this.p) return;
        const track = this.$refs.track;
        track.style.height = track.offsetHeight + 'px'; // from the old height to the new one, then back to auto
        this.p = p;
        if (url) history.pushState(null, '', url);
        this.$nextTick(() => {
            const panel = track.querySelector(`[data-p="${p}"]`);
            document.title = panel.dataset.title;
            track.style.height = panel.offsetHeight + 'px';
            setTimeout(() => (track.style.height = ''), 450);
            panel.querySelector('h2').focus({ preventScroll: true });
        });
    },
}));

async function enter(url) {
    if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
        const egg = Alpine.$data(document.getElementById('login')).egg;
        if (egg) {
            egg.burst();
            await wait(550);
        }
        document.getElementById('flood').className = 'in';
        await wait(600);
        egg?.stop(); // covered now: it must not draw while Home loads
        sessionStorage.setItem('vf-enter', '1');
    }
    location.assign(url);
}

Alpine.start();
