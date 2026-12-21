@extends('layouts.app')

@section('title', 'Home · Vouchify')
@section('page', 'home')

@push('assets')
    {{-- before shell.js: the "dash" and "request" components must exist when Alpine starts. Who sees the Dashboard is decided
         by /api/me (isDash in shell.js), so this shell stays at 1 query and holds no permission data. --}}
    @vite(['resources/js/dashboard.js', 'resources/js/request.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/request.css', 'resources/css/dashboard.css'])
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
                                    <template x-if="b.code === 'underserved'"><i class="hole"></i></template>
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
    {{-- Placeholder until the real home is built. The title comes from the nav (Home). --}}
    <template x-if="pages.length && !isDash">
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
