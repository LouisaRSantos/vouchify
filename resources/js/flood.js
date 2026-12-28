/*
 * Arriving from sign-in (partials/enter-script): the orange slides up off the page from its first paint (base.css). It moves by `transform`, so a
 * page that is still starting cannot make it stutter. Heavy or animated work that can wait (number rolls, the Guide, three.js) waits for
 * `arrived`. On any other page load there is no orange, and `arrived` is there at once.
 */
const root = document.documentElement;

export const arrived = (async () => {
    if (!root.classList.contains('entering')) return;
    await Promise.allSettled(document.getElementById('flood').getAnimations().map((a) => a.finished));
    root.classList.remove('entering');
})();
