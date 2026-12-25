/*
 * What a list's rows need: dates and money in words, and a long list drawn in steps (docs/optimization.md, Page pattern).
 * Making an Intl formatter is slow (100 API logs rows made 700 of them), so each one is made once, never inside a row's function.
 */
import { painted } from './http.js';

/** A date formatter in the store's time zone, whatever the browser's is: `manila({ day: 'numeric', month: 'short' })(iso)` is "Dec 21". */
export function manila(options, locale = 'en-PH') {
    const f = new Intl.DateTimeFormat(locale, { timeZone: 'Asia/Manila', ...options });
    return (at) => f.format(new Date(at));
}
export const day = manila({ day: 'numeric', month: 'short', year: 'numeric' }); // "Dec 21, 2026"
export const when = manila({ day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }); // "Dec 21, 2:00 AM"
export const clock = manila({ hour: 'numeric', minute: '2-digit' }); // "2:00 AM"
export const full = manila({ weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', second: '2-digit' });
export const ymd = manila({}, 'en-CA'); // "2026-12-21": the calendar day, to tell days apart

/** "Today", "Yesterday" or the date. */
export function dayName(iso) {
    const d = ymd(iso);
    return d === ymd(Date.now()) ? 'Today' : d === ymd(Date.now() - 864e5) ? 'Yesterday' : day(iso);
}

const two = new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
/** Money is a 2-decimal string from the server, shown as pesos: "₱1,234.50". */
export const peso = (v) => '₱' + two.format(Number(v));

/**
 * A long list in steps: what fills the screen first, then a few rows at a time, so a tap in between is answered at once. In the screen `...inSteps`, in its page
 * `x-for="r in drawn(rows)"`, and `draw(n)` when it has n rows to show; `anew` when they are another list (a search, a filter), not the same one refreshed.
 */
export const inSteps = {
    first: 12,
    step: 6,
    upto: 12, // how many are on screen; starts as `first`
    turn: 0,
    drawn(rows) {
        return rows?.slice(0, this.upto) ?? [];
    },
    async draw(n, anew = false) {
        const turn = ++this.turn;
        if (anew) this.upto = this.first;
        while (this.upto < n) {
            await painted();
            if (turn !== this.turn) return;
            this.upto += this.step;
        }
    },
};
