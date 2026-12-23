@extends('layouts.app')

@section('title', 'Home · Vouchify')
@section('page', 'home')

@push('assets')
    {{-- before shell.js: the "customerHome" component must exist when Alpine starts. Rows come from my-requests.css, the Used list from my-vouchers.css, the coral ticket of the reveal from vouchers.css. --}}
    @vite(['resources/js/customer-home.js', 'resources/css/my-requests.css', 'resources/css/my-vouchers.css', 'resources/css/vouchers.css', 'resources/css/customer-home.css', 'resources/css/reveal.css'])
@endpush

@section('content')
    {{-- The customer Home, the egg wallet (slice 32b). No data here: customer-home.js reads GET /api/my/home. Markup follows the prototype's wallet(). --}}
    <div class="cw" x-data="customerHome">
        <div class="band hero" aria-live="polite">
            <div class="two">
                <div class="stack">
                    <h1 x-text="heading">&nbsp;</h1>
                    <p class="hv" x-show="ready"><b x-text="peso(readyAmt)"></b><span>ready to spend</span></p>
                    <p :class="ready ? 'opt' : ''" x-text="lead"></p>
                    {{-- Track the request being checked, else File a request (slice 33; only for a customer who may file, me.file) --}}
                    <div class="row only" x-show="!ready && (wait || me?.file)" x-cloak>
                        <a class="btn" :href="wait ? '/my-requests/' + wait.id : me?.file" x-text="wait ? 'Track ' + wait.ticket : 'File a request'"></a>
                    </div>
                    <div class="row opt" x-show="(!ready && wait) || me?.file || hasVouchers" x-cloak>
                        <a class="btn" x-show="(!ready && wait) || me?.file" x-cloak :href="!ready && wait ? '/my-requests/' + wait.id : me?.file" x-text="!ready && wait ? 'Track ' + wait.ticket : 'File a request'"></a>
                        <a class="btn alt" x-show="hasVouchers" x-cloak href="/my-vouchers">See all vouchers</a>
                    </div>
                </div>

                {{-- The egg is a picture of the 3D egg (public/img, drawn once from the scene); the 3D egg itself is only for the reveal. --}}
                <button class="crack" type="button" x-show="ready" x-cloak @click="$store.reveal.open(ready)" @mouseenter="$store.reveal.hover($el)" @mouseleave="$store.reveal.unhover()">
                    <span>
                        <img src="{{ asset('img/egg-cracked.webp') }}" width="520" height="620" alt="" loading="lazy">
                        <i class="cnt" aria-hidden="true" x-text="ready"></i>
                    </span>
                    Tap to crack it
                </button>
                <div class="nest" x-show="data && !ready" x-cloak>
                    <img src="{{ asset('img/egg-whole.webp') }}" width="520" height="620" alt="" loading="lazy" x-show="wait">
                    <img src="{{ asset('img/egg-empty.webp') }}" width="520" height="620" alt="" loading="lazy" x-show="!wait">
                </div>
            </div>
        </div>

        <div class="band hm" x-show="data" x-cloak>
            <template x-if="data?.can.requests">
                <section class="card">
                    <div class="hmh"><h2>Requests in progress</h2><a href="/my-requests">All requests</a></div>
                    <ul class="rqs" x-show="data.progress.length" aria-label="Requests in progress">
                        <template x-for="r in data.progress" :key="r.id">
                            <li :class="r.stage === 'returned' ? 'bad' : ''">
                                <div class="rqw"><a :href="'/my-requests/' + r.id" x-text="r.pcs + (r.pcs === 1 ? ' pc, ' : ' pcs, ') + r.issue.toLowerCase()"></a><small x-text="r.ticket + ', filed ' + age(r.filed_at).toLowerCase()"></small></div>
                                <div class="rqp">
                                    <div aria-hidden="true"><template x-for="n in [0, 1, 2, 3]" :key="n"><i :class="n < r.at ? 'on' : n === r.at ? 'now' : ''"></i></template></div>
                                    <span x-text="r.line"></span>
                                </div>
                                <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg>
                                <div class="rqf" x-show="r.remarks"><p x-text="r.remarks"></p></div>
                            </li>
                        </template>
                    </ul>
                    <p class="hme" x-show="!data.progress.length"><b>Nothing in progress.</b><br>Broken or missing eggs? File a request and track it here.</p>
                </section>
            </template>

            {{-- always on the side, with an empty state when nothing is used yet (the user's choice, 2026-12-23; the prototype hides it) --}}
            <template x-if="data?.wallet">
                <section class="card">
                    <div class="hmh"><h2>Vouchers used</h2><a href="/my-vouchers" x-show="data.wallet.used.n > 5">See all</a></div>
                    <p class="hmt" x-show="data.wallet.used.n"><b x-text="peso(data.wallet.used.amt)"></b> <span x-text="'across ' + data.wallet.used.n + (data.wallet.used.n === 1 ? ' order' : ' orders')"></span></p>
                    <p class="hme" x-show="!data.wallet.used.n"><b>Nothing used yet.</b><br>Use a voucher code at checkout and the order shows here.</p>
                    <ul class="usd" x-show="data.wallet.used.n">
                        <template x-for="v in data.used" :key="v.id">
                            <li>
                                <span><a href="/my-vouchers" x-text="v.order ? 'Order ' + v.order : 'Used'"></a><small x-text="v.used_at ? day(v.used_at) : ''"></small></span>
                                <b x-text="peso(v.amount)"></b>
                            </li>
                        </template>
                    </ul>
                </section>
            </template>
        </div>

        <p class="err pad" role="alert" x-show="err" x-text="err"></p>
    </div>
    @include('partials.reveal')
@endsection
