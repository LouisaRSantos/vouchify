import { call } from './http.js';

/*
 * Live updates (docs/optimization.md, Polling). Every 30 seconds GET /api/pulse answers a stamp of the requests this
 * person can see; when it differs from the last one, `rq-changed` goes out with { pulse: true } and the list, the
 * Dashboard and the open request read their own data again. Nothing is pushed: the hosting has no daemon.
 *  - Only while the tab is visible, and only while the person is active: after 10 minutes with no mouse, key or touch
 *    it pauses (a polling tab would keep the session alive for ever) and resumes on the next activity.
 *  - A failed poll waits twice as long, up to 5 minutes. A signed-out session goes to the login page (call()).
 *  - The first answer is only the baseline. `localStorage.pulseMs` overrides the 30 s, for testing.
 */
const MS = Number(localStorage.getItem('pulseMs')) || 30000;
const IDLE = 10 * 60 * 1000;
const MAX_WAIT = 5 * 60 * 1000;

let started = false;
let stamp = null;
let wait = MS;
let timer = 0;
let active = Date.now();

async function tick() {
    clearTimeout(timer);
    if (!document.hidden && Date.now() - active < IDLE) {
        try {
            const r = await call('GET', '/api/pulse');
            if (r?.ok) {
                wait = MS;
                if (stamp !== null && r.data.stamp !== stamp) dispatchEvent(new CustomEvent('rq-changed', { detail: { pulse: true } }));
                stamp = r.data.stamp;
            } else if (r) {
                wait = Math.min(wait * 2, MAX_WAIT);
            }
        } catch {
            wait = Math.min(wait * 2, MAX_WAIT);
        }
    }
    timer = setTimeout(tick, wait);
}

/** Starts the poller once per page; every screen that shows requests calls it. */
export function startPulse() {
    if (started) return;
    started = true;

    const touch = () => {
        const idle = Date.now() - active >= IDLE;
        active = Date.now();
        if (idle) tick(); // back after a pause: catch up now
    };
    for (const e of ['pointerdown', 'keydown', 'touchstart', 'scroll']) addEventListener(e, touch, { passive: true });
    document.addEventListener('visibilitychange', () => document.hidden || tick());

    tick();
}
