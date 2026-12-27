/*
 * The Guide's steps and words (docs/design.md, Guide), and where its card goes. No DOM and no imports, so node can test it
 * (tests/js/guide.test.mjs). Which steps a person gets is decided by the server (WalkthroughController); button names stay as on screen.
 */

// Each step: `page` = the address it happens on (a function of the waiting requests for staff; null = no such request now, so the card
// sits in the middle), `ready` = what shows once the page has its data, `at` = what to highlight (the first selector with something on
// screen), `alt` = a match that means there is nothing yet, so the `none` words show instead. No `page` = stay where we are.
export const STEPS = {
    welcome: { at: [] }, // the card that opens the Guide: nothing moves until Show me around
    file: { page: () => '/home', ready: '.hero .eyebrow', at: ['#bar .cta', '.hero a.btn[href="/file"]', '#nav a[href="/my-requests"]'], alt: '#nav a' },
    proof: { page: () => '/file', ready: '#main .form:not(.sk)', at: ['#main .drop'] },
    track: { page: () => '/my-requests', ready: '.rqs li:not(.sk)', at: ['.rqs li:not(.sk):not(.none):first-of-type', '.rqs li.none'], alt: '.rqs li.none' },
    egg: { page: () => '/home', ready: '.hero .eyebrow', at: ['.hero .crack', '.hero .nest'] },
    code: { page: () => '/my-vouchers', ready: '.tk.cp, .mod .blank, .cvs > section > p.mute', at: ['.tk.cp:first-of-type', '.mod .blank', '.cvs > section:first-of-type'], alt: '.mod .blank, .cvs > section' },

    needs: { page: () => '/home', ready: '.nxt .sheet:not(.sk), #d-kpi:not(.sk)', at: ['.nxt .sheet:not(.sk)', '#dash .d-next:not(.warn)', '#dash .d-top'], alt: '.nxt .sheet:not(.upn)' },
    verify: { page: (w) => request(w.review), ready: '#main .evi', at: ['#main [data-tour=bos]', '#main .evi'] },
    endorse: { page: (w) => request(w.review), ready: '#main .evi', at: ['#main [data-tour=endorse]'] },
    return: { page: (w) => request(w.review), ready: '#main .evi', at: ['#main [data-tour=return]'] },
    ra: { page: (w) => request(w.ra), ready: '#main .evi', at: ['#main [data-tour=approve]'] },
    dr: { page: (w) => request(w.endorsed), ready: '#main .evi', at: ['#main [data-tour=bos], #main [data-tour=dr]'] },
    amount: { page: (w) => request(w.endorsed), ready: '#main .evi', at: ['#main [data-tour=amount]'] },
    approve: { page: (w) => request(w.endorsed), ready: '#main .evi', at: ['#main [data-tour=approve-btn]'] },
    sendback: { page: (w) => request(w.endorsed), ready: '#main .evi', at: ['#main [data-tour=return]'] },

    guide: { menu: true, at: ['dialog.menu[open] .guide-row'] },
};

function request(id) {
    return id ? `/requests/${id}` : null;
}

export const UI = {
    en: { next: 'Next', back: 'Back', skip: 'Skip', done: 'Finish', start: 'Show me around', of: 'of', lang: 'Language', later: 'You’ll see this on screen when a request is waiting for you.' },
    tl: { next: 'Susunod', back: 'Bumalik', skip: 'Laktawan', done: 'Tapos na', start: 'Ilibot mo ako', of: 'sa', lang: 'Wika', later: 'Makikita mo ito sa screen kapag may request na naghihintay sa’yo.' },
};

// [title, words, words when there is nothing to show yet]
export const TEXT = {
    welcome: {
        en: ['Welcome to Vouchify', 'A quick look around. It takes about a minute.'],
        tl: ['Welcome sa Vouchify', 'Maikling paglilibot sa app. Mga isang minuto lang.'],
    },
    file: {
        en: ['File a request', 'Broken or missing eggs? Start here.', 'Broken or missing eggs? Open Requests, then press File a request.'],
        tl: ['Mag-file ng request', 'May basag o kulang na itlog? Dito ka magsimula.', 'May basag o kulang na itlog? Buksan ang Requests, tapos pindutin ang File a request.'],
    },
    proof: {
        en: ['Add your proof', 'Press Add photos or a PDF. Show the eggs and the signed DR, then press Send request.'],
        tl: ['Maglagay ng proof', 'Pindutin ang Add photos or a PDF. Kunan ang mga itlog at ang pirmadong DR, tapos pindutin ang Send request.'],
    },
    track: {
        en: ['Track it', 'Your requests show here. The four dots show how far each one is.', 'After you file, your request shows here, with four dots that show how far it is.'],
        tl: ['Subaybayan ang request', 'Nandito ang mga request mo. Makikita sa apat na tuldok kung nasaan na ang bawat isa.', 'Kapag nakapag-file ka na, lalabas dito ang request mo, may apat na tuldok na nagsasabi kung nasaan na ito.'],
    },
    egg: {
        en: ['The egg surprise', 'When a voucher is ready, your egg cracks. Tap it to open your codes.'],
        tl: ['Sorpresa sa itlog', 'Kapag may voucher ka na, magkakabitak ang itlog mo. Pindutin ito para makita ang mga code.'],
    },
    code: {
        en: ['Use your voucher', 'Press Copy code, then paste it at checkout.', 'Your codes show here. Press Copy code, then paste it at checkout.'],
        tl: ['Gamitin ang voucher', 'Pindutin ang Copy code, tapos i-paste sa checkout.', 'Dito lalabas ang mga code mo. Pindutin ang Copy code, tapos i-paste sa checkout.'],
    },
    needs: {
        en: ['What needs you', 'Requests waiting for you show here. Start with the oldest.', 'When a request is waiting for you, it shows here.'],
        tl: ['Mga naghihintay sa’yo', 'Nandito ang mga request na kailangan ka. Unahin ang pinakaluma.', 'Kapag may request na naghihintay sa’yo, dito ito lalabas.'],
    },
    verify: {
        en: ['Verify the claim', 'Compare the request and its proof with what BOS shows.'],
        tl: ['Suriin ang claim', 'Ikumpara ang request at ang proof sa nakalagay sa BOS.'],
    },
    endorse: {
        en: ['Endorse it', 'If everything is right, press Endorse to Logistics.'],
        tl: ['I-endorse', 'Kung tama ang lahat, pindutin ang Endorse to Logistics.'],
    },
    return: {
        en: ['Or return it', 'If something is wrong, write what to fix, then press Return to customer.'],
        tl: ['O ibalik ito', 'Kung may mali, isulat ang kailangang ayusin, tapos pindutin ang Return to customer.'],
    },
    ra: {
        en: ['Requests From RA', 'A request marked From RA is yours to finish: check the amount, then press Approve. Logistics is skipped.'],
        tl: ['Mga request na From RA', 'Ikaw na ang tatapos ng request na may From RA: tingnan ang amount, tapos pindutin ang Approve. Hindi na ito dadaan sa Logistics.'],
    },
    dr: {
        en: ['Check the DR number', 'Make sure the DR number and what BOS shows match the delivery.'],
        tl: ['Tingnan ang DR number', 'Siguraduhing tugma ang DR number at ang nasa BOS sa delivery.'],
    },
    amount: {
        en: ['Enter the amount', 'The BOS amount is already in Voucher amount (₱). Change it only if it should be different.'],
        tl: ['Ilagay ang amount', 'Nakalagay na sa Voucher amount (₱) ang amount galing BOS. Palitan lang kung kailangan.'],
    },
    approve: {
        en: ['Approve', 'Press Approve ₱X voucher. The customer’s voucher is then made.'],
        tl: ['I-approve', 'Pindutin ang Approve ₱X voucher. Gagawin na ang voucher ng customer.'],
    },
    sendback: {
        en: ['Doesn’t match?', 'Write your remarks, then press Return to account specialist.'],
        tl: ['Hindi tugma?', 'Isulat ang remarks, tapos pindutin ang Return to account specialist.'],
    },
    guide: {
        en: ['See this again', 'Press Guide here any time. Log out is here too.'],
        tl: ['Panoorin ulit', 'Pindutin ang Guide dito kahit kailan. Nandito rin ang Log out.'],
    },
};

const GAP = 12;
const PAD = 6;

/*
 * Where the highlight and the card go, so the card never covers what it points at. All in viewport pixels.
 * t: the target's box or null; card: { width, height }; view: { width, height }. A phone (820 px and under) puts the card at the
 * bottom or the top; wider screens beside the target. Only when the target is too tall for either is the highlight cut short.
 */
export function place(t, card, view) {
    const edge = 12;
    const clamp = (v, max) => Math.max(edge, Math.min(v, max - edge));
    const middle = { left: (view.width - card.width) / 2, top: (view.height - card.height) / 2 };
    if (!t) return { card: middle, hole: null };

    const left = Math.max(0, t.left - PAD);
    const top = Math.max(0, t.top - PAD);
    const right = Math.min(view.width, t.left + t.width + PAD);
    const bottom = Math.min(view.height, t.top + t.height + PAD);
    const hole = { left, top, width: Math.max(0, right - left), height: Math.max(0, bottom - top) };

    const x = clamp((view.width - card.width) / 2, view.width - card.width);
    const below = bottom + GAP;
    const above = top - GAP - card.height;

    if (view.width > 820) {
        const y = clamp(top, view.height - card.height);
        if (right + GAP + card.width <= view.width - edge) return { card: { left: right + GAP, top: y }, hole };
        if (left - GAP - card.width >= edge) return { card: { left: left - GAP - card.width, top: y }, hole };
        const under = clamp(left, view.width - card.width);
        if (below + card.height <= view.height - edge) return { card: { left: under, top: below }, hole };
        if (above >= edge) return { card: { left: under, top: above }, hole };
    }

    const low = view.height - card.height - edge;
    if (below <= low) return { card: { left: x, top: low }, hole };
    if (above >= edge) return { card: { left: x, top: edge }, hole };
    hole.height = Math.max(0, low - GAP - top);

    return { card: { left: x, top: low }, hole };
}
