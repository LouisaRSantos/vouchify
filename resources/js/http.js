/*
 * One request to a JSON endpoint of ours. A signed-out or expired session goes to the login page and this returns
 * undefined, so callers do `if (!r) return`. Otherwise { ok, status, data }; data is {} when there is no JSON body.
 */
const token = () => document.querySelector('meta[name=csrf-token]').content;

// What the screen on show is still waiting for. Leaving it (shell.js, `visit`) cancels its reads: their `call` returns undefined too. A write is never cancelled.
let screen = new AbortController();
export function dropRequests() {
    screen.abort();
    screen = new AbortController();
    shown.clear();
}

/** `keep`: a read that outlives the screen (the bell, a list kept for the next screen), or a write that changes no screen (a notice was read). */
export async function call(method, url, body, { keep = false } = {}) {
    const form = body instanceof FormData; // a file upload: the browser sets its own Content-Type
    const signal = method === 'GET' && !keep ? screen.signal : undefined;
    const sent = fetch(url, {
        method,
        signal,
        headers: { Accept: 'application/json', ...(form ? {} : { 'Content-Type': 'application/json' }), 'X-CSRF-TOKEN': token() },
        body: form ? body : body && JSON.stringify(body),
    }).catch((e) => {
        if (!signal?.aborted) throw e;
    });
    if (method !== 'GET' && !keep) {
        const done = () => {
            open.delete(sent);
            writes++;
            last.clear(); // something changed: no screen shows what it was before
        };
        open.add(sent);
        sent.then(done, done);
    }
    const res = await sent;
    if (!res) return;
    if (res.status === 401 || res.status === 419) return void location.assign('/login');
    const data = await res.json().catch(() => ({}));
    return signal?.aborted ? undefined : { ok: res.ok, status: res.status, data };
}

// resolves once the browser has drawn what changed. A hidden tab draws nothing, so it only waits a moment; that timer never runs on a tab in view, where a slow screen would let it win
export const painted = () => new Promise((ok) => (document.hidden ? setTimeout(ok, 50) : requestAnimationFrame(() => setTimeout(ok))));

// The last answers of the lists, for `read`. In memory only: a full page load (logging out is one) empties it, and so does every change we send.
const KEEP = 10 * 60 * 1000;
const last = new Map(); // url -> { at, text }
const shown = new Map(); // path -> the url on screen now
const open = new Set(); // changes on their way
let writes = 0; // changes done
addEventListener('pagehide', () => last.clear());

/**
 * What a screen shows: `for await (const r of read(url))` gives the last answer at once (r.old, from the past 10 minutes, unless it is on screen
 * already; the page is drawn before it, so a long list never holds up the change of page), then the fresh one if it is different. r is what `call` answers. The request screen, where money is approved, uses `call`: always fresh.
 */
export async function* read(url) {
    const path = url.split('?')[0];
    let was = last.get(url);
    if (open.size || shown.get(path) === url || Date.now() - was?.at > KEEP) was = undefined;
    shown.set(path, url);
    if (was) {
        const { signal } = screen;
        await painted();
        if (signal.aborted) return yield; // left meanwhile
        yield { ok: true, status: 200, data: JSON.parse(was.text), old: true };
    }

    let r, n;
    for (;;) {
        n = writes;
        r = await call('GET', url);
        if (!r || (n === writes && !open.size)) break;
        await Promise.allSettled(open); // a change was sent meanwhile: this answer may be from before it, ask again after it
    }
    if (!r?.ok) {
        if (r) last.delete(url);
        yield r;
        return;
    }
    const text = JSON.stringify(r.data);
    last.delete(url); // back in as the newest
    last.set(url, { at: Date.now(), text });
    if (last.size > 40) last.delete(last.keys().next().value);
    if (text !== was?.text) yield r;
}

/**
 * An old form photo still in Google Drive (slice 12c): the server answers 202 while it fetches it after the response, so ask
 * again every 1.5 s, up to 5 times. Sets p.url to the picture (shown and opened from memory) and p.ready, or p.failed.
 */
export async function drivePhoto(p) {
    for (let i = 0; i < 6; i++) {
        const res = await fetch(p.url, { headers: { Accept: 'application/json' } }).catch(() => null);
        if (res?.status === 200) {
            p.url = URL.createObjectURL(await res.blob());
            return (p.ready = true);
        }
        if (res?.status !== 202) break;
        await new Promise((r) => setTimeout(r, 1500));
    }
    p.failed = true;
}

/** What to tell the person about a refused request: the first field error, else the message, else a fallback. */
export function say(r, fallback = 'Something went wrong. Try again.') {
    return Object.values(r.data.errors ?? {})[0]?.[0] || r.data.message || fallback;
}
