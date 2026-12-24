@extends('layouts.app')

@section('title', 'Home · Vouchify')
@section('page', 'home')

@push('assets')
    {{-- before shell.js: the "dash" and "request" components must exist when Alpine starts. Who sees the Dashboard is decided
         by /api/me (isDash in shell.js), so this shell stays at 1 query and holds no permission data. --}}
    @vite(['resources/js/dashboard.js', 'resources/js/requests.js', 'resources/js/request.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/request.css', 'resources/css/dashboard.css'])
@endpush

@section('content')
    <template x-if="isDash"><div>
        {{-- The Dashboard. No data here: dashboard.js reads /api/dashboard, /eggs and /vouchers. Markup follows the prototype's dash(). --}}
        <div class="band dw">
            <div id="dash" x-data="dash" @rq-changed.window="load(false)">
                <div class="d-top">
                    <div>
                        <h1 x-text="title"></h1>
                        <p class="mute" id="d-vs" x-text="vs" aria-live="polite"></p>
                    </div>
                    <div class="sg" role="group" aria-label="Period">
                        <template x-for="d in [7, 30, 90]" :key="d"><button type="button" :aria-pressed="days === d" @click="pick(d)" x-text="d + ' days'"></button></template>
                    </div>
                </div>

                <p class="err" role="alert" x-show="err" x-text="err"></p>

                <div x-show="need.n">
                    <button type="button" class="d-next" @click="openOldest()"><b x-text="need.text"></b><span>Open the oldest <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="IC.next"/></svg></span></button>
                </div>
                {{-- only while something is wrong (QA-18) --}}
                <div class="stack" x-show="stuck.vouchers || stuck.mails" x-cloak>
                    <a class="d-next warn" href="/requests?stage=stuck" x-show="stuck.vouchers"><b x-text="stuck.vouchers === 1 ? '1 approved request has no voucher yet' : stuck.vouchers + ' approved requests have no voucher yet'"></b><span x-text="stuck.vouchers === 1 ? 'See it' : 'See them'"></span></a>
                    <p class="d-next warn" x-show="stuck.mails"><b x-text="stuck.mails === 1 ? '1 email could not be sent' : stuck.mails + ' emails could not be sent'"></b><span>Trying again every hour</span></p>
                </div>

                <dl class="d-kpi" id="d-kpi" :class="!(idx && vch) && 'sk'">
                    <template x-for="k in kpis" :key="k.label">
                        <div>
                            <dt><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="IC[k.icon]"/></svg><span x-text="k.label"></span></dt>
                            <dd x-roll="{ v: k.v, f: k.f }">0</dd>
                            <dd class="sub" x-text="k.sub"></dd>
                            <dd class="sub vs">
                                <template x-if="k.d">
                                    <span x-show="k.d.same">Same as before</span>
                                </template>
                                <template x-if="k.d && !k.d.same">
                                    <span :class="k.d.tone"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="k.d.up ? IC.up : IC.down"/></svg><span x-text="k.d.text"></span></span>
                                </template>
                            </dd>
                        </div>
                    </template>
                </dl>

                <section class="d-money">
                    <div class="d-h">
                        <h2 x-text="moneyTitle">&nbsp;</h2>
                        <p class="d-key"><span><i style="background:var(--v1)"></i>Issued</span><span><i style="background:var(--v2)"></i>Used</span></p>
                    </div>
                    <div class="d-plot" x-ref="plot">
                        <svg id="ch" x-ref="ch" tabindex="0" role="img"></svg>
                        <div id="tip" x-ref="tip" hidden></div>
                    </div>
                    <details class="d-tab">
                        <summary>See as a table <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="IC.down"/></svg></summary>
                        <table>
                            <thead><tr><th>Day</th><th>Issued so far</th><th>Used so far</th><th>Still usable</th></tr></thead>
                            <tbody>
                                <template x-for="p in table" :key="p.full">
                                    <tr><td x-text="p.full"></td><td x-text="peso(p.a)"></td><td x-text="peso(p.b)"></td><td x-text="peso(p.a - p.b)"></td></tr>
                                </template>
                            </tbody>
                        </table>
                    </details>
                </section>

                <section class="d-hold">
                    <div class="d-h"><h2 x-text="openTitle">&nbsp;</h2></div>
                    <ul id="d-ho">
                        <template x-for="h in holders" :key="h.k + h.n">
                            <li>
                                <a :href="'/requests?stage=' + h.k" :aria-label="h.label + ': ' + h.n + ' open. See them'">
                                    <span class="pic"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="IC[h.icon]"/></svg></span>
                                    <span><span class="d-l"><span x-text="h.label"></span><b x-text="h.n"></b></span><span class="d-tr"><i :style="`--w:${h.w}%;--i:${h.i}`"></i></span></span>
                                </a>
                            </li>
                        </template>
                    </ul>
                    <h3>Waiting the longest</h3>
                    <ul class="d-old">
                        <template x-for="w in waits()" :key="w.id">
                            <li>
                                <button type="button" @click="$dispatch('rq-open', w.id)">
                                    <span><b x-text="w.customer"></b><small x-text="w.ticket + ', ' + w.pcs + ' pcs'"></small></span>
                                    <span class="d-w"><span x-text="w.wait"></span><span class="st" :class="w.chip" x-text="w.status"></span></span>
                                </button>
                            </li>
                        </template>
                        <li class="mute" x-show="idx && !idx.waiting.length">Every request is done.</li>
                    </ul>
                </section>

                <section class="d-why">
                    <div class="d-h"><h2>Why customers claimed</h2></div>
                    <div id="d-is">
                        <template x-for="b in why ?? []" :key="idx.days + b.code">
                            <div class="d-bar">
                                <span>
                                    <template x-if="b.code === 'breakages' || b.code === 'returned_breakages'"><svg viewBox="0 0 60 72" aria-hidden="true"><use href="#e-broken"/></svg></template>
                                    <template x-if="b.code === 'un_served'"><i class="hole"></i></template>
                                    <template x-if="!['breakages', 'returned_breakages', 'underserved'].includes(b.code)"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path :d="IC.other"/></svg></template>
                                    <span x-text="b.name"></span>
                                </span>
                                <span class="d-tr"><i :style="`--w:${b.w}%;--i:${b.i}`"></i></span>
                                <b><span x-text="b.pcs"></span> pcs <small x-text="b.pct + '%'"></small></b>
                            </div>
                        </template>
                        <p class="mute" x-show="why && !why.length" x-text="'No claims in the last ' + days + ' days.'"></p>
                    </div>
                </section>

                <section class="d-prod">
                    <div class="d-h"><h2>Which eggs were claimed</h2></div>
                    <div id="d-pr">
                        <template x-for="b in prod ?? []" :key="eggs.days + b.name">
                            <div class="d-bar">
                                <span><span x-html="shell(b.name)"></span><span x-text="b.name"></span></span>
                                <span class="d-tr"><i :style="`--w:${b.w}%;--i:${b.i}`"></i></span>
                                <b><span x-text="b.pcs"></span> pcs <small x-text="b.pct + '%'"></small></b>
                            </div>
                        </template>
                        <p class="mute" x-show="prod && !prod.length" x-text="'No claims in the last ' + days + ' days.'"></p>
                    </div>
                </section>
            </div>
        </div>
        @include('partials.request-popup')
    </div></template>
    {{-- The staff Home (slice 25; the prototype's staff()): what waits for you, the stage chips and the Requests list. No data
         here: requests.js reads GET /api/requests. Needs the Requests page, so a person without it gets the placeholder below. --}}
    <template x-if="pages.length && !isDash && pages.some((p) => p.key === 'requests')"><div>
        <div class="band" x-data="reqs" data-home="1" @rq-changed.window="load(); loadNext()">
            <h1 x-text="heading" aria-live="polite">&nbsp;</h1>
            <div class="stages" role="group" aria-label="Filter by stage">
                <template x-for="t in tabs" :key="t[0]">
                    <button type="button" :aria-pressed="stage === t[0]" @click="pick(t[0])">
                        <i class="sdot" :class="'s-' + t[0]" x-show="t[0] && t[0] !== 'me'"></i>
                        <b x-text="counts?.[t[2]] ?? ''"></b><span x-text="t[0] === 'me' ? 'Needs you' : t[1]"></span>
                    </button>
                </template>
            </div>
            <div class="two work" :class="counts && counts.me == null && 'solo'">
                <div class="stack">
                    <div class="mod">@include('partials.request-list')</div> {{-- .mod: the list's phone rows and card styles hang on it --}}
                </div>
                {{-- Up next (the prototype's .upn): the oldest request that needs you. Only for someone who can act. --}}
                <div class="stack nxt" x-show="!counts || counts.me != null">
                    <div class="sheet upn sk" x-show="next === undefined" aria-hidden="true"><i class="s"></i><i></i><i class="s"></i></div>
                    <template x-if="next">
                        <div class="sheet upn">
                            <h2>Up next</h2>
                            <button type="button" class="upp" @click="openNext()" :aria-label="'Open ' + next.ticket" x-show="next.photo">
                                <img :src="'/api/photos/' + next.photo" alt="" loading="lazy">
                            </button>
                            <div class="upw-who">
                                <i class="ava" x-text="initials(next.customer)"></i>
                                <div>
                                    <h3 x-text="next.customer"></h3>
                                    <p x-text="next.pcs + (next.pcs === 1 ? ' pc, ' : ' pcs, ') + next.issue.toLowerCase()"></p>
                                    <p class="mute"><span x-text="next.dr + ', filed ' + age(next.filed_at).toLowerCase()"></span></p>
                                </div>
                            </div>
                            <p class="upw" x-show="next.warning" x-text="next.warning"></p>
                            <button type="button" class="btn" @click="openNext()" x-text="next.action + ' ' + next.ticket"></button>
                        </div>
                    </template>
                    <div class="sheet" x-show="next === null && counts && counts.me != null">
                        <h2>Nothing needs you right now</h2>
                        <p>New requests show up here when it’s your turn.</p>
                    </div>
                </div>
            </div>
        </div>
        @include('partials.request-popup')
    </div></template>
    {{-- Placeholder for a person who cannot open the Requests page. The title comes from the nav (Home). --}}
    <template x-if="pages.length && !isDash && !pages.some((p) => p.key === 'requests')">
        <div class="band">
            <h1 x-text="title"></h1>
            <div class="card placeholder">
                <svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>
                <h2>You're signed in</h2>
                <p class="hint">The staff screens arrive in the next slices.</p>
            </div>
        </div>
    </template>
@endsection
