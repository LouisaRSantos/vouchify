/*
 * One request to a JSON endpoint of ours. A signed-out or expired session goes to the login page and this returns
 * undefined, so callers do `if (!r) return`. Otherwise { ok, status, data }; data is {} when there is no JSON body.
 */
const token = () => document.querySelector('meta[name=csrf-token]').content;

export async function call(method, url, body) {
    const form = body instanceof FormData; // a file upload: the browser sets its own Content-Type
    const res = await fetch(url, {
        method,
        headers: { Accept: 'application/json', ...(form ? {} : { 'Content-Type': 'application/json' }), 'X-CSRF-TOKEN': token() },
        body: form ? body : body && JSON.stringify(body),
    });
    if (res.status === 401 || res.status === 419) return void location.assign('/login');
    return { ok: res.ok, status: res.status, data: await res.json().catch(() => ({})) };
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
