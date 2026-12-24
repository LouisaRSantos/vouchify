/*
 * What Back and Forward bring back (docs/design.md, In-place navigation): each history entry keeps the filters and page of its screen, and how
 * far it was scrolled. In memory only, never in history.state, which a browser may write to disk: a search can be a customer's name.
 */
const kept = new Map(); // history entry -> { y, filters }
let entry = history.state?.at ?? ''; // the one on screen
let filters = null; // () => what its screen wants kept
let on = true; // its screen is there, not just the outline

history.scrollRestoration = 'manual'; // the rows are not there yet when the browser would do it
addEventListener('pagehide', () => kept.clear());

/** First thing in a screen's `init`: what Back must bring back. It is put back here when this is such a return. */
export function comeBack(screen, names) {
    Object.assign(screen, kept.get(entry)?.filters);
    filters = () => JSON.parse(JSON.stringify(Object.fromEntries(names.map((n) => [n, screen[n]]))));
}

/** The shell moves on: keeps the screen it leaves, then makes the new entry (`url`), or takes the one the browser went back to. */
export function enter(url) {
    if (on) kept.set(entry, { y: scrollY, filters: filters?.() });
    if (url) history.pushState({ at: Math.random() }, '', url);
    entry = history.state?.at ?? '';
    filters = null;
    on = false;
}

/** The new screen is in `main`. After Back: scrolls to where it was as soon as its rows are there, unless the person scrolls first (3 s at most). */
export function arrive(main) {
    on = true;
    const [at, y] = [entry, kept.get(entry)?.y];
    if (!y) return;
    const rows = new ResizeObserver(() => {
        if (at !== entry) return rows.disconnect();
        scrollTo({ top: y, behavior: 'instant' });
        if (scrollY >= y - 1) rows.disconnect();
    });
    rows.observe(main);
    setTimeout(() => rows.disconnect(), 3000);
    for (const e of ['wheel', 'touchstart', 'keydown']) addEventListener(e, () => rows.disconnect(), { once: true, passive: true });
}
