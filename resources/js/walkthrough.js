/*
 * The Guide (docs/design.md, Guide): a walkthrough over the real screens. Loaded by shell.js only when it is about to show.
 * It is a modal <dialog> over the whole window, so the page behind it is inert: nothing can be clicked, typed or sent, by mouse or
 * keyboard. It changes pages itself and opens a waiting request to point at its buttons. It only ever reads; the one write is
 * POST /api/walkthrough (seen, language).
 */
import Alpine from 'alpinejs';
import '../css/walkthrough.css';
import { call } from './http.js';
import { place, STEPS, TEXT, UI } from './guide-steps.js';

let running = false;

const visible = (selector) =>
    [...document.querySelectorAll(selector)].filter((e) => e.getClientRects().length && getComputedStyle(e).visibility !== 'hidden');

/** What the step highlights now: the elements of its first selector that has any on screen. */
const found = (step) => {
    for (const selector of step.at) {
        const els = visible(selector);
        if (els.length) return els;
    }
    return [];
};

/** The box around them all. */
const box = (els) => {
    if (!els.length) return null;
    const r = els.map((e) => e.getBoundingClientRect());
    const left = Math.min(...r.map((b) => b.left));
    const top = Math.min(...r.map((b) => b.top));

    return { left, top, width: Math.max(...r.map((b) => b.right)) - left, height: Math.max(...r.map((b) => b.bottom)) - top };
};

const until = async (test, ms) => {
    const end = Date.now() + ms;
    for (;;) {
        const got = test();
        if (got || Date.now() > end) return got;
        await new Promise((r) => setTimeout(r, 60));
    }
};

export async function startGuide(shell) {
    if (running) return;
    running = true;

    const install = Alpine.store('install');
    install.hold = true;
    // another pop-up is open (the install one, on a slow start): wait for it to close
    const other = document.querySelector('dialog[open]');
    if (other) await new Promise((r) => other.addEventListener('close', r, { once: true }));

    const ids = ['welcome', ...shell.me.tour.steps];
    let lang = shell.me.tour.lang;
    let at = 0;
    let turn = 0; // the newest step wins: a quick second Next cancels the first
    let frame = 0;
    let done = false;
    let here = null; // the step whose target is being followed
    let busy = false; // on the way to the next step: the card stays put
    const from = location.pathname;

    const d = document.createElement('dialog');
    d.className = 'wt';
    d.setAttribute('aria-labelledby', 'wt-h');
    d.setAttribute('aria-describedby', 'wt-p');
    d.innerHTML = `<div class="wt-hole none" aria-hidden="true"></div>
        <div class="wt-card">
            <div class="wt-top">
                <svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>
                <span class="wt-n"></span>
                <div class="wt-lang" role="group"><button type="button" data-lang="en" lang="en" aria-label="English">EN</button><button type="button" data-lang="tl" lang="tl" aria-label="Tagalog">TL</button></div>
                <button type="button" class="wt-x">&#10005;</button>
            </div>
            <div class="wt-hero" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 4l1.8 5.2L17 11l-5.2 1.8L10 18l-1.8-5.2L3 11l5.2-1.8zM18 3l.8 2.2L21 6l-2.2.8L18 9l-.8-2.2L15 6l2.2-.8zM18 15l.8 2.2L21 18l-2.2.8L18 21l-.8-2.2L15 18l2.2-.8z"/></svg></div>
            <div class="wt-text" aria-live="polite"><h2 id="wt-h"></h2><p id="wt-p"></p><p class="wt-later"></p></div>
            <div class="wt-dots" aria-hidden="true">${'<i></i>'.repeat(ids.length)}</div>
            <div class="wt-acts">
                <button type="button" class="wt-skip"></button>
                <button type="button" class="btn alt wt-back"></button>
                <button type="button" class="btn wt-next"></button>
            </div>
        </div>`;
    document.body.append(d);
    const $ = (s) => d.querySelector(s);
    const hole = $('.wt-hole');
    const card = $('.wt-card');

    let missing = false; // the step has nothing to point at
    let empty = false; // it points at an empty state

    const words = () => {
        const id = ids[at];
        const [title, text, none] = TEXT[id][lang];
        const ui = UI[lang];
        d.lang = lang;
        d.classList.toggle('welcome', id === 'welcome');
        $('.wt-x').setAttribute('aria-label', ui.skip);
        $('.wt-n').textContent = `${at + 1} ${ui.of} ${ids.length}`;
        $('#wt-h').textContent = title;
        $('#wt-p').textContent = (empty || missing) && none ? none : text;
        $('.wt-later').textContent = missing && STEPS[id].page && !none ? ui.later : '';
        $('.wt-skip').textContent = ui.skip;
        $('.wt-back').textContent = ui.back;
        $('.wt-back').hidden = at === 0;
        $('.wt-next').textContent = id === 'welcome' ? ui.start : at === ids.length - 1 ? ui.done : ui.next;
        $('.wt-skip').hidden = at === ids.length - 1;
        $('.wt-lang').setAttribute('aria-label', ui.lang);
        d.querySelectorAll('[data-lang]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.lang === lang)));
    };

    // every frame: the page may still be drawing, a photo may arrive, the window may turn
    const follow = () => {
        const els = here ? found(here) : [];
        const p = place(box(els), { width: card.offsetWidth, height: card.offsetHeight }, { width: d.clientWidth, height: d.clientHeight });
        if (!busy || !card.style.left) Object.assign(card.style, { left: `${p.card.left}px`, top: `${p.card.top}px` });
        hole.classList.toggle('none', !p.hole);
        const h = p.hole ?? { left: d.clientWidth / 2, top: d.clientHeight / 2, width: 0, height: 0 };
        Object.assign(hole.style, { left: `${h.left}px`, top: `${h.top}px`, width: `${h.width}px`, height: `${h.height}px` });
        frame = requestAnimationFrame(follow);
    };

    // the requests the staff steps open: the oldest that needs this person, of each kind (one GET, asked once)
    let waiting;
    const pick = () =>
        (waiting ??= call('GET', '/api/requests?stage=me', undefined, { keep: true }).then((r) => {
            const rows = r?.ok ? r.data.items : [];
            const first = (test) => rows.find(test)?.id;

            return {
                review: first((x) => x.stage === 'filed' && x.source !== 'ra' && x.source !== 'import'),
                ra: first((x) => x.stage === 'filed' && x.source === 'ra'),
                endorsed: first((x) => x.stage === 'endorsed'),
            };
        }).catch(() => ({})));

    const scroll = (els) => {
        const el = els[0];
        if (!el || el.closest('#bar, dialog')) return; // fixed to the window: scrolling the page would not move it
        const b = box(els);
        if (innerWidth <= 820) scrollTo(0, scrollY + b.top - 80); // under the top bar, the card goes below
        else if (b.top < 70 || b.top + b.height > innerHeight - 20) scrollTo(0, scrollY + b.top - Math.max(90, (innerHeight - b.height) / 2));
    };

    const show = async (n) => {
        at = n;
        const mine = ++turn;
        const step = STEPS[ids[at]];
        here = null;
        busy = true;
        d.setAttribute('aria-busy', 'true');
        missing = empty = false;
        words();
        $('.wt-next').focus({ preventScroll: true });
        if (!step.menu) shell.$refs.menu.close();

        let url = step.page?.(step.page.length ? await pick() : undefined);
        if (mine !== turn) return;
        const nowhere = step.page && !url;
        if (url && location.pathname !== url) {
            dispatchEvent(new CustomEvent('go', { detail: url }));
            await until(() => mine !== turn || (location.pathname === url && !document.querySelector('#main .psk')), 6000);
            if (mine !== turn) return;
        }
        if (step.menu) {
            shell.openMenu();
            d.close(); // back on top of the menu just opened
            d.showModal();
            $('.wt-next').focus({ preventScroll: true });
        }
        let els = [];
        if (!nowhere && step.at.length) {
            if (step.ready) await until(() => mine !== turn || visible(step.ready).length, 6000);
            if (ids[at] === 'proof') {
                // the phone's 3-step form: the drop area is on the third step
                const form = document.querySelector('#main [x-data^="filing("]');
                if (form) Alpine.$data(form).stepNo = 3;
            }
            els = await until(() => (mine !== turn ? [true] : found(step).length ? found(step) : null), 2000) ?? [];
        }
        if (mine !== turn) return;
        scroll(els);
        here = els.length ? step : null;
        busy = false;
        d.removeAttribute('aria-busy');
        missing = !els.length;
        empty = !!step.alt && !!els[0]?.matches(step.alt);
        words();
    };

    const save = (body) => call('POST', '/api/walkthrough', body, { keep: true }).catch(() => {}); // unsaved: it simply starts again next time

    const end = () => {
        if (done) return;
        done = true;
        running = false;
        turn++;
        cancelAnimationFrame(frame);
        d.close();
        d.remove();
        shell.$refs.menu.close();
        shell.me.tour.seen = true;
        save({ seen: true });
        install.hold = false;
        if (location.pathname !== from) dispatchEvent(new CustomEvent('go', { detail: from }));
        else install.pop();
    };

    const move = (by) => {
        const n = at + by;
        if (n >= ids.length) end();
        else if (n >= 0) show(n);
    };

    $('.wt-next').addEventListener('click', () => move(1));
    $('.wt-back').addEventListener('click', () => move(-1));
    $('.wt-skip').addEventListener('click', end);
    $('.wt-x').addEventListener('click', end);
    d.querySelectorAll('[data-lang]').forEach((b) =>
        b.addEventListener('click', () => {
            if (b.dataset.lang === lang) return;
            lang = shell.me.tour.lang = b.dataset.lang;
            words();
            save({ lang });
        }),
    );
    d.addEventListener('keydown', (e) => {
        e.stopPropagation(); // the shell's and the screen's shortcuts stay out of it
        if (e.key === 'ArrowRight') move(1);
        else if (e.key === 'ArrowLeft') move(-1);
    });
    d.addEventListener('cancel', (e) => {
        e.preventDefault();
        end();
    }); // Esc is Skip
    d.addEventListener('close', () => d.open || end()); // closed some other way (a phone's Back gesture)

    d.showModal();
    follow();
    show(0);
}
