/*
 * Scrollbars show only while something scrolls (the CSS is in base.css): .scr = solid, .sc2 = fading, then clear.
 * The page's own bar is styled from <body>, because the document can't take a class.
 */
const root = document.documentElement;
root.style.setProperty('--sb', Math.max(0, innerWidth - root.clientWidth) + 'px'); // width of the page's bar, for the dialog lock

addEventListener('scroll', (e) => {
    const el = e.target === document ? document.body : e.target;
    if (!el.classList) return;
    el.classList.remove('sc2');
    el.classList.add('scr');
    clearTimeout(el.sbT);
    el.sbT = setTimeout(() => {
        el.classList.replace('scr', 'sc2');
        el.sbT = setTimeout(() => el.classList.remove('sc2'), 120);
    }, 800);
}, { capture: true, passive: true });
