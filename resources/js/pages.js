/*
 * The page shells of the in-place navigation (shell.js, `visit`), kept in memory so a tap answers at once. A shell carries no data
 * (docs/optimization.md, Page pattern), so nothing about a customer is ever kept here, and a full page load (logging out is one) empties it.
 */
const KEEP = 10 * 60 * 1000; // then it is asked for again, so an app left open for days still picks up a new version
const shells = new Map(); // shell key -> { at, page: a promise }

/** Does the in-place navigation take this path? Not sign-in, the API or the privacy page. The whole first part counts: /api-logs is a screen. */
export const inApp = (path) => !/^\/(login|logout|auth|api|privacy)(\/|$)/.test(path);

/** One shell serves every request: /requests/12 and /requests/7 are the same page, which reads its id from the address. */
export const shellKey = (path) => path.replace(/\/\d+(?=\/|$)/g, '/0');

/** The page at this address: { title, key, main, sheets }. From memory when it is there; asked for once when several want it. Rejects when it is not a screen of the app. */
export function page(url, get = load) {
    const key = shellKey(url.pathname);
    let hit = shells.get(key);
    if (!hit || Date.now() - hit.at > KEEP) {
        hit = { at: Date.now(), page: get(url) };
        shells.set(key, hit);
        hit.page.catch(() => shells.get(key) === hit && shells.delete(key)); // a failed one is asked for again
    }
    return hit.page;
}

/** Fetches a page nobody asked to see yet. A failure is silent: the tap itself asks again. */
export const preload = (url) => page(new URL(url, location.href)).catch(() => {});

async function load(url) {
    const res = await fetch(url, { headers: { Accept: 'text/html' } });
    if (!res.ok || res.redirected || !res.headers.get('content-type')?.includes('text/html')) throw new Error('Not a page of the app');
    const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
    const main = doc.getElementById('main');
    const app = doc.getElementById('app');
    if (!main || !app) throw new Error('Not a page of the app');

    // a script that is already loaded is not run again; a new one registers its components as it loads
    const [sheets] = await Promise.all([
        Promise.all([...doc.querySelectorAll('link[rel=stylesheet]')].map((l) => sheet(l.href))),
        ...[...doc.querySelectorAll('script[type=module][src]')].map((s) => import(/* @vite-ignore */ s.src)),
    ]);
    return { title: doc.title, key: app.dataset.k, main, sheets };
}

// Each stylesheet once. A new one waits switched off (media "not all"), so preloading a page never changes the one on screen: `visit` turns it on.
let sheets;
function sheet(href) {
    sheets ??= new Map([...document.querySelectorAll('link[rel=stylesheet]')].map((l) => [l.href, Promise.resolve(l)]));
    if (!sheets.has(href)) {
        sheets.set(href, new Promise((ok, no) => {
            const l = Object.assign(document.createElement('link'), { rel: 'stylesheet', href, media: 'not all' });
            l.onload = () => ok(l);
            l.onerror = () => {
                sheets.delete(href);
                l.remove();
                no(new Error('Could not load ' + href));
            };
            document.head.append(l);
        }));
    }
    return sheets.get(href);
}
