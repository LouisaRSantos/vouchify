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

/** What to tell the person about a refused request: the first field error, else the message, else a fallback. */
export function say(r, fallback = 'Something went wrong. Try again.') {
    return Object.values(r.data.errors ?? {})[0]?.[0] || r.data.message || fallback;
}
