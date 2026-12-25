/*
 * Scrollbars show only while something scrolls (the CSS is in base.css): .sb-on = solid, .sb-fade = fading, then clear.
 * With a mouse the page's own bar is hidden (it took a strip in its own flat colour at the right edge) and #sbt, a thumb
 * that floats over the page, takes its place: the same timing, the same look, and it can be dragged.
 */
const MIN = 40; // px, the thumb's min-height (2.5rem)

/** The thumb's height and top, in px, for a page `full` tall seen through a window `view` tall at `y`; null when it does not scroll. */
export function thumbBox(view, full, y) {
    if (full <= view + 1) return null;
    const h = Math.max(MIN, (view * view) / full);
    const top = (Math.min(Math.max(y, 0), full - view) / (full - view)) * (view - h);
    return { h, top };
}

if (typeof document !== 'undefined') {
    const root = document.documentElement;
    root.style.setProperty('--sb', Math.max(0, innerWidth - root.clientWidth) + 'px'); // width of the page's bar, for the dialog lock

    let thumb = null;

    const place = () => {
        const box = thumbBox(innerHeight, root.scrollHeight, scrollY);
        thumb.hidden = !box;
        if (box) {
            thumb.style.height = box.h + 'px';
            thumb.style.transform = `translateY(${box.top}px)`;
        }
        return !!box;
    };

    if (matchMedia('(pointer: fine)').matches) {
        thumb = document.createElement('div');
        thumb.id = 'sbt';
        thumb.hidden = true;
        thumb.setAttribute('aria-hidden', 'true'); // the page still scrolls by wheel, keys and touch
        document.body.append(thumb);

        thumb.addEventListener('pointerdown', (e) => {
            e.preventDefault();
            thumb.setPointerCapture(e.pointerId);
            thumb.classList.add('drag');
            const y0 = e.clientY;
            const s0 = scrollY;
            thumb.onpointermove = (m) => {
                const travel = innerHeight - thumb.offsetHeight;
                if (travel > 0) scrollTo(0, s0 + ((m.clientY - y0) * (root.scrollHeight - innerHeight)) / travel);
            };
            thumb.onpointerup = thumb.onpointercancel = () => {
                thumb.onpointermove = null;
                thumb.classList.remove('drag');
            };
        });
    }

    addEventListener('scroll', (e) => {
        const page = e.target === document;
        if (page && thumb && !place()) return;
        const el = page ? thumb ?? document.body : e.target;
        if (!el.classList) return;
        el.classList.remove('sb-fade');
        el.classList.add('sb-on');
        clearTimeout(el.sbT);
        el.sbT = setTimeout(() => {
            el.classList.replace('sb-on', 'sb-fade');
            el.sbT = setTimeout(() => el.classList.remove('sb-fade'), 120);
        }, 800);
    }, { capture: true, passive: true });
}
