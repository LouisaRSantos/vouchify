<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Vouchify')</title>
    @include('partials.icons')
    @include('partials.enter-script')
    <script>
        // the saved appearance (Light, Dark; Auto leaves the device's setting in charge), applied before first paint
        try {
            const t = localStorage.getItem('vouchify-theme');
            if (t === 'light' || t === 'dark') document.documentElement.dataset.theme = t;
        } catch {}
    </script>
    <link rel="preload" as="font" type="font/woff2" crossorigin href="{{ Vite::asset('node_modules/@fontsource-variable/anybody/files/anybody-latin-wdth-normal.woff2') }}">
    <link rel="preload" as="font" type="font/woff2" crossorigin href="{{ Vite::asset('node_modules/@fontsource-variable/plus-jakarta-sans/files/plus-jakarta-sans-latin-wght-normal.woff2') }}">
    @stack('assets')
    @vite(['resources/css/app.css', 'resources/css/shell.css', 'resources/js/shell.js'])
</head>
<body>
@include('partials.splash')
@include('partials.egg-symbols')
{{-- The staff shell. No data here: shell.js fills the nav and the account from GET /api/me. --}}
<div id="app" x-data="shell" data-k="@yield('page')" :class="{ side, mini: side && mini, metab: tabs.some((t) => t.key === 'me') }">
    <script>
        // the layout used last time, so the sidebar does not jump in after the first paint
        try {
            const a = document.getElementById('app');
            const mini = JSON.parse(localStorage.getItem('vouchify-mini'));
            if (localStorage.getItem('vouchify-side') === '1') a.classList.add('side');
            if (mini ?? innerWidth < 1180) a.classList.add('mini');
        } catch {}
    </script>
    <header id="top">
        <b><svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg><span>Vouchify</span></b>
        <strong id="ttl" aria-hidden="true" x-text="title"></strong>
        <nav id="nav" aria-label="Main">
            <template x-if="!me"><span class="sk-nav" aria-hidden="true"><i></i><i></i><i></i></span></template>
            <template x-for="(p, i) in pages" :key="p.key">
                <div class="ni">
                    <h2 x-show="i === 0 || pages[i - 1].group !== p.group" :class="{ first: i === 0 }" x-text="p.group"></h2>
                    <a :href="p.url" :title="side ? p.label : null" :aria-label="side ? p.label : null"
                       :aria-current="p.key === key ? 'page' : null">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons[p.icon]"/></svg>
                        <span x-text="p.label"></span>
                    </a>
                </div>
            </template>
            <i id="yolk" x-ref="yolk" aria-hidden="true" hidden></i>
        </nav>
        <button id="fold" type="button" @click="fold()" :aria-label="mini ? 'Expand menu' : 'Collapse menu'"
                :title="(mini ? 'Expand menu' : 'Collapse menu') + ' ([)'">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16v14H4zM9.500 5v14M15.500 10l-2 2 2 2"/></svg>
            <span x-text="mini ? 'Expand menu' : 'Collapse menu'">Collapse menu</span>
        </button>
        <div id="acct">
            <button class="bell bell-a" type="button" x-show="$store.bell.on" x-cloak @click="openNotes($el)" aria-haspopup="dialog" :aria-label="$store.bell.unread ? `Notifications, ${$store.bell.unread} new` : 'Notifications'"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="$store.bell.icons.bell"/></svg><i class="cnt" x-show="$store.bell.unread" x-text="$store.bell.unread > 9 ? '9+' : $store.bell.unread" aria-hidden="true"></i></button>
            <button id="me" type="button" x-ref="me" aria-haspopup="dialog" @click="openMenu()"
                    :aria-label="me ? 'Account: ' + me.name : 'Account'">
                <i x-text="me ? initials(me.name) : ''"></i>
                <span><template x-if="me"><span><span x-text="me.name"></span><small x-text="me.role"></small></span></template></span>
            </button>
        </div>
    </header>
    {{-- With the sidebar: where you are, which turns into page search on hover (the prototype's #hub). --}}
    <div id="hub">
        <button id="go" type="button" aria-keyshortcuts="/" aria-label="Search pages" @click="openPalette()">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path :d="icons.search"/></svg>
            <span class="gp">
                <span><template x-if="pages.length && key !== 'home'"><span><span x-text="pages[0].label"></span><em>/</em></span></template><b x-text="title"></b></span>
                <span>Search pages</span>
            </span>
            <kbd aria-hidden="true">/</kbd>
        </button>
        {{-- the bell (slice 27a): here with the sidebar on a desktop, in the top bar otherwise (CSS shows one of the two) --}}
        <button class="bell bell-h" type="button" x-show="$store.bell.on" x-cloak @click="openNotes($el)" aria-haspopup="dialog"
                :aria-label="$store.bell.unread ? `Notifications, ${$store.bell.unread} new` : 'Notifications'">
            <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="$store.bell.icons.bell"/></svg>
            <i class="cnt" x-show="$store.bell.unread" x-text="$store.bell.unread > 9 ? '9+' : $store.bell.unread" aria-hidden="true"></i>
        </button>
    </div>
    <div class="band pvb" x-show="me?.preview?.on" x-cloak>
        <div id="pv" role="status">
            <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons.eye"/></svg>
            <span>Viewing <b x-text="me?.preview?.name"></b>'s pages. Read only.</span>
            <button type="button" @click="previewSet(false)">Stop</button>
        </div>
    </div>
    <main id="main" tabindex="-1">@yield('content')</main>
    {{-- The outline shown while a page that is not in memory yet is on its way (shell.js, visit): the shape of a module, its heading and its list. --}}
    <template id="page-sk">
        <div class="band"><div class="psk" role="status" aria-label="Loading">
            <div class="psk-h"><i class="t"></i><span><i></i><i></i></span></div>
            <div class="card"><div class="q"><i></i></div>@for ($i = 0; $i < 6; $i++)<div><i></i><i></i></div>@endfor</div>
        </div></div>
    </template>

    {{-- Phone bar (820 px and under). The tabs and the egg are drawn from GET /api/me. --}}
    <nav id="bar" aria-label="Main" :class="{ off: typing || wizard, egg: me?.find || me?.file }" x-show="me" x-cloak>
        <div class="tabs">
            <template x-for="(t, i) in tabs" :key="t.key">
                <span class="tw" style="display: contents">
                    <span class="gap" aria-hidden="true" x-show="(me?.find || me?.file) && i === Math.ceil(tabs.length / 2)"></span>
                    <template x-if="t.url">
                        <a class="t new" :style="'--k:' + i" :href="t.url" :aria-current="t.key === key ? 'page' : null"
                           :aria-label="count(t) ? t.label + ', ' + count(t) : null">
                            <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons[t.icon]"/></svg>
                            <span x-text="t.label"></span>
                            <i class="cnt" x-show="count(t)" x-text="count(t)" aria-hidden="true"></i>
                        </a>
                    </template>
                    <template x-if="!t.url">
                        <button class="t new" :style="'--k:' + i" type="button" @click="tab(t, $el)" :aria-current="t.key === 'more' && inMore ? 'true' : null">
                            <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons[t.icon]"/></svg>
                            <span x-text="t.label"></span>
                        </button>
                    </template>
                </span>
            </template>
        </div>
        <template x-if="me?.find">
            <button class="cta" type="button" aria-label="Find a request by DR, VR or name" @click="$dispatch('find-open'); $el.querySelector('.egg').animate([{ transform: 'none' }, { transform: 'scale(1.1,.86)', offset: .3 }, { transform: 'scale(.95,1.08) translateY(-.2rem)', offset: .6 }, { transform: 'none' }], { duration: 480, easing: 'ease-out' })">
                <svg class="egg" viewBox="0 0 60 72" aria-hidden="true"><circle cx="30" cy="36" r="26" fill="#ff9a00"/><path d="M56 36A26 26 0 0 1 10 52.600 26 26 0 0 0 51.500 21.500 26 26 0 0 1 56 36Z" fill="#e98300"/><ellipse cx="19" cy="25" rx="3.200" ry="6" transform="rotate(40 19 25)" fill="#ffc877"/></svg>
                <span class="ei"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons.search"/></svg></span>
                <b>Find</b>
            </button>
        </template>
        {{-- a customer's egg is File (slice 33b, the prototype's customer dock) --}}
        <template x-if="me?.file">
            <a class="cta" :href="me.file" aria-label="File a request" :aria-current="key === 'file' ? 'page' : null">
                <svg class="egg" viewBox="0 0 60 72" aria-hidden="true"><circle cx="30" cy="36" r="26" fill="#ff9a00"/><path d="M56 36A26 26 0 0 1 10 52.600 26 26 0 0 0 51.500 21.500 26 26 0 0 1 56 36Z" fill="#e98300"/><ellipse cx="19" cy="25" rx="3.200" ry="6" transform="rotate(40 19 25)" fill="#ffc877"/></svg>
                <span class="ei"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons.file"/></svg></span>
                <b>File</b>
            </a>
        </template>
    </nav>

    {{-- The account menu. Look: docs/design/account-menu.html (.acct). The padding is on the inner div: a click on the dialog itself closes it. --}}
    <dialog class="menu acct" x-ref="menu" aria-label="Account" @click="$event.target === $el && $el.close()" @close="$refs.me.removeAttribute('aria-expanded')">
        <template x-if="me">
            <div class="acct-in">
                <div class="acct-who">
                    <span class="acct-av" aria-hidden="true" x-text="initials(me.name)"></span>
                    <span class="acct-id">
                        <b><span x-text="me.name"></span><span class="acct-role" x-text="me.role"></span></b>
                        <small x-text="me.email" :title="me.email"></small>
                    </span>
                </div>
                <hr class="acct-sep">
                <div class="acct-row">
                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 3.5v17"/><path d="M12 3.5a8.5 8.5 0 0 1 0 17z" fill="currentColor"/></svg>
                    <span class="acct-lbl" id="p-theme">Theme</span>
                    <span class="acct-seg" role="group" aria-labelledby="p-theme">
                        <template x-for="t in themes" :key="t[0]">
                            <button type="button" @click="setTheme(t[0])" :aria-pressed="theme === t[0]" :aria-label="t[1]" :title="t[1]">
                                <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons[t[2]]"/></svg>
                            </button>
                        </template>
                    </span>
                </div>
                <div class="acct-row" x-show="$store.bell.on">
                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 16V11a6 6 0 0 1 12 0v5l1.5 2h-15zM10 20.5a2 2 0 0 0 4 0"/></svg>
                    <span class="acct-lbl" id="p-sound">Sound</span>
                    <button class="acct-sw" type="button" role="switch" aria-labelledby="p-sound" :aria-checked="$store.bell.sound" @click="$store.bell.setSound(!$store.bell.sound)"></button>
                </div>
                {{-- Customer preview (docs/rules.md): only the tester account gets me.preview --}}
                <div class="acct-row" x-show="me.preview">
                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons.eye"/></svg>
                    <span class="acct-lbl"><span id="p-prev">Preview</span><small x-text="me.preview?.email || 'No customer set in Settings'"></small></span>
                    <button class="acct-sw" type="button" role="switch" aria-labelledby="p-prev" :aria-checked="!!me.preview?.on" :disabled="!me.preview?.email && !me.preview?.on" @click="previewSet(!me.preview?.on)"></button>
                </div>
                <p class="pv-err" role="alert" x-show="pvErr" x-text="pvErr"></p>
                {{-- Install on the phone (slice 36): the whole row is the button. Shown only where the browser can install. --}}
                <template x-if="$store.install.kind">
                    <div>
                        <button class="acct-row acct-btn" type="button" :aria-expanded="$store.install.kind === 'ios' ? String($store.install.steps) : null"
                                @click="$store.install.run(); if ($store.install.kind === 'prompt') $refs.menu.close()">
                            <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="4" width="17" height="13" rx="2"/><path d="M12 7.5v6M9.5 11l2.5 2.5 2.5-2.5M8 20.5h8"/></svg>
                            <span class="acct-lbl">Install Vouchify</span>
                            <span class="acct-new">New</span>
                        </button>
                        <ol class="i-how" :class="{ open: $store.install.kind === 'ios' && $store.install.steps }">
                            @include('partials.install-steps')
                        </ol>
                    </div>
                </template>
                <hr class="acct-sep">
                {{-- The Guide: replays the walkthrough (walkthrough.js) --}}
                <button class="acct-row acct-btn guide-row" type="button" x-show="me.tour?.steps.length" @click="$refs.menu.close(); guide()">
                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M9.6 9.3a2.5 2.5 0 0 1 4.8 1c0 1.7-2.4 2.2-2.4 3.7M12 17.2h.01"/></svg>
                    <span class="acct-lbl">Guide</span>
                </button>
                <a class="acct-row acct-btn" href="{{ route('privacy') }}">
                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7.5 3v5.5c0 4.7-3.2 8.3-7.5 9.7-4.3-1.4-7.5-5-7.5-9.7V6z"/></svg>
                    <span class="acct-lbl">Privacy policy</span>
                </a>
                <hr class="acct-sep">
                <form method="post" action="{{ route('logout') }}">
                    @csrf
                    <button class="acct-row acct-btn acct-out" type="submit">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M14 4h4.5A1.5 1.5 0 0 1 20 5.5v13a1.5 1.5 0 0 1-1.5 1.5H14M10 16l-4-4 4-4M6 12h10"/></svg>
                        <span class="acct-lbl">Log out</span>
                    </button>
                </form>
            </div>
        </template>
    </dialog>

    {{-- The bell's dropdown (slice 27a), the prototype's notifications list. Drawn from the bell store, no data here. --}}
    <dialog class="menu nm" id="notes-dlg" x-ref="notes" aria-label="Notifications" @click="$event.target === $el && $el.close()"
            @close="document.querySelectorAll('.bell').forEach((b) => b.removeAttribute('aria-expanded'))">
        <div class="np">
            <div class="nh">
                <h2>Notifications</h2>
                <button type="button" x-show="$store.bell.unread" @click="$store.bell.readAll()">Mark all as read</button>
            </div>
            <ul class="nl" x-show="$store.bell.items.length">
                <template x-for="g in [['New', $store.bell.fresh], ['Earlier', $store.bell.old]].filter((g) => g[1].length)" :key="g[0]">
                    <li class="ng">
                        <h3 x-text="g[0]"></h3>
                        <ul>
                            <template x-for="n in g[1]" :key="n.id">
                                <li :class="{ un: n.unread }">
                                    <button type="button" @click="$store.bell.open(n)">
                                        <span class="pic" :class="n.tone"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="$store.bell.icons[n.icon]"/></svg></span>
                                        <span><b x-text="n.title"></b><small x-text="n.sub"></small><small x-text="$store.bell.when(n.at)"></small></span>
                                        <i class="dot" aria-hidden="true"></i><span class="sr" x-show="n.unread">New</span>
                                    </button>
                                </li>
                            </template>
                        </ul>
                    </li>
                </template>
            </ul>
            <div class="blank" x-show="!$store.bell.items.length">
                <svg viewBox="0 0 60 72" aria-hidden="true"><circle cx="30" cy="36" r="26" fill="#ff9a00"/><path d="M56 36A26 26 0 0 1 10 52.600 26 26 0 0 0 51.500 21.500 26 26 0 0 1 56 36Z" fill="#e98300"/><ellipse cx="19" cy="25" rx="3.200" ry="6" transform="rotate(40 19 25)" fill="#ffc877"/></svg>
                <h2>Nothing yet</h2>
                <p>Updates on your requests show up here.</p>
            </div>
        </div>
    </dialog>

    {{-- New notifications: a small toast that fades away by itself, under the top bar (slice 27a) --}}
    <div id="notes" role="status" aria-live="polite">
        <template x-for="t in $store.bell.toasts" :key="t.key">
            <div class="nt" :data-k="t.key" tabindex="0" @click="$store.bell.open(t)" @keydown.enter="$store.bell.open(t)"
                 @mouseenter="t.hold()" @mouseleave="t.leave()" @focusin="t.hold()" @focusout="t.leave()">
                <span class="pic" :class="t.tone"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="$store.bell.icons[t.icon]"/></svg></span>
                <span><b x-text="t.title"></b><small x-text="t.sub"></small></span>
                <button class="x" type="button" aria-label="Close" @click.stop="$store.bell.drop(t.key)"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="$store.bell.icons.x"/></svg></button>
            </div>
        </template>
    </div>

    {{-- A new version took over while this page was open (fix 8, install.js): Reload starts it. Styled like the lists' toast. --}}
    <div class="upd" role="status" x-show="$store.install.update" x-cloak x-transition.opacity>
        <span>Update available</span>
        <button class="btn" type="button" @click="location.reload()">Reload</button>
    </div>

    {{-- Find (slice 29), the phone egg: the prototype's "Find a request" sheet. Drawn by the `finder` component, no data here. --}}
    <dialog class="menu fd" x-data="finder" x-ref="dlg" @find-open.window="open()" @click="$event.target === $el && $el.close()" aria-label="Find a request">
        <div class="np">
            <div class="nh">
                <h2>Find a request</h2>
                <button type="button" @click="$refs.dlg.close()">Close</button>
            </div>
            <div class="pq">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path :d="icons.search"/></svg>
                <input x-ref="q" type="search" x-model="q" @input="type()" @keydown="key($event)" placeholder="DR, VR number or name" aria-label="DR, VR number or name" autocomplete="off"
                       role="combobox" aria-controls="fl" aria-expanded="true">
            </div>
            <div class="fc" x-show="!q.trim() && recent.length">
                <template x-for="r in recent" :key="r">
                    <button type="button" @click="refind(r)"><span x-text="r"></span></button>
                </template>
            </div>
            <ul class="fl" id="fl" role="listbox" aria-label="Requests">
                <li class="fh" x-show="!q.trim() && items.length" x-text="heading"></li>
                <template x-for="(r, n) in items" :key="r.id">
                    <li>
                        <a :href="'/requests/' + r.id" role="option" :aria-selected="n === i ? 'true' : 'false'" @mousemove="i = n" @click="remember()">
                            <span class="pic"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="r.waiting ? 'M5 12h14M13 6l6 6-6 6' : 'M7 3.500h7l5 5V18.500a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-13a2 2 0 0 1 2-2zM14 3.500v5h5M9 13h6M9 16.500h4'"/></svg></span>
                            <span><b x-text="r.customer"></b><small class="ids" x-text="r.ticket + ' · ' + r.dr"></small></span>
                            <span class="fr"><span class="st" :class="chip(r.stage)" x-text="r.status"></span><small x-text="r.pcs + ' pcs'"></small></span>
                        </a>
                    </li>
                </template>
            </ul>
            <p class="pe" x-show="loaded && !items.length" role="status">No request matches that.</p>
        </div>
    </dialog>

    {{-- The one-time install pop-up (slice 36): Home only, 2 seconds after it opens, never again once closed. Drawn from the install store. --}}
    <dialog class="menu inst" x-init="$store.install.dlg = $el" @click="$event.target === $el && $el.close()" @close="$store.install.dismiss()"
            :aria-label="$store.install.kind === 'ios' ? 'Add Vouchify to your ' + $store.install.device : 'Get the Vouchify app'">
        <div class="np">
            <button class="i-x" type="button" aria-label="Close" @click="$el.closest('dialog').close()">
                <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
            </button>
            <span class="i-hero"><span class="i-tile"><svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg></span><span class="plus"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></span></span>
            <h2 x-text="$store.install.kind === 'ios' ? 'Add Vouchify to your ' + $store.install.device : 'Get the Vouchify app'"></h2>
            <p x-text="$store.install.kind === 'ios' ? 'Three taps in Safari.' : $store.install.mobile ? 'Put Vouchify on your home screen.' : 'Open Vouchify in its own window.'"></p>
            <template x-if="$store.install.kind === 'ios'">
                <div class="i-body">
                    <ol class="i-how open">@include('partials.install-steps')</ol>
                    <button class="i-go" type="button" @click="$el.closest('dialog').close()">Got it</button>
                    <svg class="ic i-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v15M6 13l6 6 6-6"/></svg>
                </div>
            </template>
            <template x-if="$store.install.kind === 'prompt'">
                <div class="i-body">
                    <ul class="i-perks">
                        <template x-if="$store.install.mobile">
                            <li><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.500l4.500 4.500L19 7"/></svg>Opens in one tap, like any app</li>
                        </template>
                        <template x-if="!$store.install.mobile">
                            <li><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.500l4.500 4.500L19 7"/></svg>Opens from your taskbar or desktop</li>
                        </template>
                        <li><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.500l4.500 4.500L19 7"/></svg><span x-text="$store.install.mobile ? 'Full screen, no browser bar' : 'Its own window, no browser tabs'"></span></li>
                        <li x-show="$store.install.mobile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.500l4.500 4.500L19 7"/></svg>No app store, nothing big to download</li>
                    </ul>
                    <button class="i-go" type="button" @click="$store.install.run(); $el.closest('dialog').close()">Install</button>
                    <button class="i-later" type="button" @click="$el.closest('dialog').close()">Not now</button>
                </div>
            </template>
        </div>
    </dialog>

    {{-- Page search: opens from the pill, or with / or Ctrl+K --}}
    <dialog class="pal" x-ref="pal" aria-label="Search pages" @click="$event.target === $el && $el.close()">
        <div class="pq">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path :d="icons.search"/></svg>
            <input x-ref="palq" x-model="palQ" @input="palType()" @keydown="palKey($event)" placeholder="Search pages and requests" aria-label="Search pages and requests" autocomplete="off"
                   role="combobox" aria-controls="pl" aria-expanded="true">
            <kbd>Esc</kbd>
            <button type="button" class="pq-x" aria-label="Close search" @click="$refs.pal.close()"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </div>
        <div id="pl" role="listbox" aria-label="Pages">
            <template x-for="(p, i) in palList" :key="p.key">
                <div style="display: contents">
                    <h3 x-show="i === 0 || palList[i - 1].group !== p.group" x-text="p.group"></h3>
                    <a :href="p.url" role="option" :aria-selected="i === palI ? 'true' : 'false'" @mousemove="palI = i">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons[p.icon]"/></svg>
                        <span x-text="p.label"></span>
                        <small x-show="p.key === key">You are here</small>
                    </a>
                </div>
            </template>
            <template x-for="(r, j) in reqs" :key="r.id">
                <div style="display: contents">
                    <h3 x-show="j === 0">Requests</h3>
                    <a :href="'/requests/' + r.id" role="option" :aria-selected="palList.length + j === palI ? 'true' : 'false'" @mousemove="palI = palList.length + j">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons.requests"/></svg>
                        <span x-text="r.customer + ' · ' + r.ticket"></span>
                        <small x-text="r.status"></small>
                    </a>
                </div>
            </template>
        </div>
        <p class="pe" x-show="!palList.length && !reqs.length">No page matches</p>
    </dialog>

    {{-- "More" on a phone: the pages that did not fit in the bar --}}
    <dialog class="menu" x-ref="more" @click="$event.target === $el && $el.close()" aria-label="More pages">
        <div class="np mo">
            <header>
                <h2>More</h2>
                <button class="mo-s" type="button" aria-label="Search pages and requests" @click="$refs.more.close(); openPalette()"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons.search"/></svg>Search</button>
                <button type="button" aria-label="Close" @click="$refs.more.close()"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
            </header>
            <div class="mo-b">
                <template x-for="g in moreGroups" :key="g.name">
                    <section>
                        <h3 x-text="g.name"></h3>
                        <div class="mo-g">
                            <template x-for="p in g.items" :key="p.key">
                                <a :href="p.url" :aria-current="p.key === key ? 'page' : null">
                                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="icons[p.icon]"/></svg><span x-text="p.label"></span>
                                </a>
                            </template>
                        </div>
                    </section>
                </template>
            </div>
        </div>
    </dialog>
</div>
<div id="flood" aria-hidden="true"></div>
</body>
</html>
