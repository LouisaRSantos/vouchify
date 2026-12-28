@extends('layouts.app')

@section('title', 'Home · Vouchify')
@section('page', 'home')

@push('assets')
    {{-- before shell.js: the "customerHome" component must exist when Alpine starts. The coral ticket of the reveal comes from vouchers.css. --}}
    @vite(['resources/js/customer-home.js', 'resources/css/vouchers.css', 'resources/css/customer-home.css', 'resources/css/reveal.css'])
@endpush

@php
    // how the egg fills up, shown when there is nothing yet (copy, not data)
    $steps = [['File a request', 'Broken or missing eggs? Tell us with a photo.'], ['We check it', 'Your account specialist and Logistics verify it.'], ['Voucher in your egg', 'Crack it and use the code at checkout.']];
@endphp

@section('content')
    {{--
        The customer Home, the egg wallet (slice 32b, redone in 32d). No data here: customer-home.js reads GET /api/my/home.
        Desktop: the egg in the spotlight, the activity behind chips in a glass pop-up. Phone: the hero card, then the activity sections.
    --}}
    <div class="cw" x-data="customerHome">
        <div class="band hero wait" :class="{ wait: !data && !err }" aria-live="polite">
            <div class="txt">
                <span class="eyebrow" x-show="data" x-cloak>Your egg wallet</span>
                <h1 x-text="heading">&nbsp;</h1>
                <p class="lead" x-show="!ready && lead" x-cloak x-text="lead"></p>
                <p class="hv" x-show="ready" x-cloak><b x-text="peso(readyAmt)"></b><span>ready to spend</span></p>
                {{-- Fix the request sent back (its screen carries the remarks and Fix and resend), else Track the request being checked, else File a
                     request (only for a customer who may file, me.file); See all vouchers once there are any --}}
                <div class="row" x-show="(!ready && (fixing || wait)) || me?.file || hasVouchers" x-cloak>
                    <a class="btn" x-show="(!ready && (fixing || wait)) || me?.file" x-cloak :href="mainReq ? '/my-requests/' + mainReq.id : me?.file" x-text="!ready && fixing ? 'Fix ' + fixing.ticket : !ready && wait ? 'Track ' + wait.ticket : 'File a request'"></a>
                    <a class="btn alt" x-show="hasVouchers" x-cloak href="/my-vouchers">See all vouchers</a>
                </div>
            </div>

            {{-- The egg is a picture of the 3D egg (public/img, drawn once from the scene); the 3D egg itself is only for the reveal (reveal.js: open, and the hover tick-tock). --}}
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

            {{-- desktop: a chip per list that has something opens the pop-up on its tab; nothing at all shows how the egg fills up --}}
            <div class="chips" x-show="openN || usedN" x-cloak>
                <button class="chip" :class="needsYou && 'bad'" type="button" x-show="openN" @click="act('p')" aria-haspopup="dialog">
                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path x-show="!needsYou" d="M12 7v5l3 2"/><path x-show="needsYou" d="M12 8v5M12 16.5v.01"/><circle cx="12" cy="12" r="9"/></svg>
                    Requests in progress<span class="sub" x-show="needsYou" x-text="needsYou + (needsYou === 1 ? ' needs' : ' need') + ' you'"></span><em x-text="openN"></em>
                </button>
                <button class="chip ok" type="button" x-show="usedN" @click="act('u')" aria-haspopup="dialog">
                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
                    Vouchers used<span class="sub" x-text="peso(data?.wallet?.used.amt ?? 0)"></span><em x-text="usedN"></em>
                </button>
            </div>
            <ol class="hsteps" x-show="nothing" x-cloak>
                @foreach ($steps as [$b, $t])
                    <li><b>{{ $b }}</b><small>{{ $t }}</small></li>
                @endforeach
            </ol>
        </div>

        {{-- phone: the same activity as sections on the page (CSS hides them on a desktop, where the chips open the pop-up) --}}
        <div class="band acts" x-show="data" x-cloak>
            <template x-if="openN">
                <section class="sec" :class="needsYou && 'bad'">
                    <header>
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path x-show="!needsYou" d="M12 7v5l3 2"/><path x-show="needsYou" d="M12 8v5M12 16.5v.01"/><circle cx="12" cy="12" r="9"/></svg></span>
                        <h2>Requests in progress<small x-text="openN + ' open' + (needsYou ? ', ' + needsYou + (needsYou === 1 ? ' needs' : ' need') + ' you' : '')"></small></h2>
                        <a href="/my-requests">All</a>
                    </header>
                    <ul aria-label="Requests in progress"><template x-for="r in data.progress" :key="r.id"><li>@include('partials.home-rows', ['kind' => 'p'])</li></template></ul>
                </section>
            </template>
            <template x-if="usedN">
                <section class="sec ok">
                    <header>
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></span>
                        <h2>Vouchers used<small x-text="usedN + (usedN === 1 ? ' order' : ' orders')"></small></h2>
                        <a href="/my-vouchers">All</a>
                    </header>
                    <p class="tot"><b x-text="peso(data.wallet.used.amt)"></b><span x-text="'across ' + usedN + (usedN === 1 ? ' order' : ' orders')"></span></p>
                    <ul aria-label="Vouchers used"><template x-for="v in data.used" :key="v.id"><li>@include('partials.home-rows', ['kind' => 'u'])</li></template></ul>
                </section>
            </template>
            <template x-if="nothing">
                <section class="how">
                    <h2>How your egg fills up</h2>
                    <p>Nothing here yet. Your requests and used vouchers show up here.</p>
                    <ol>
                        @foreach ($steps as [$b, $t])
                            <li><b>{{ $b }}</b><small>{{ $t }}</small></li>
                        @endforeach
                    </ol>
                </section>
            </template>
        </div>

        {{-- desktop: "Your activity", the glass pop-up the chips open. A link inside closes it before the page moves on. --}}
        <dialog class="act" x-ref="act" aria-labelledby="act-h" @click="($event.target === $el || $event.target.closest('a')) && $el.close()">
            <header>
                <h2 id="act-h">Your activity</h2>
                <button class="x" type="button" aria-label="Close" @click="$el.closest('dialog').close()"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
            </header>
            <div class="seg" role="tablist" :data-t="tab" x-show="data?.can.requests && data?.wallet">
                <i aria-hidden="true"></i>
                <button type="button" role="tab" :aria-selected="tab === 'p'" @click="tab = 'p'">In progress<em x-text="openN"></em></button>
                <button type="button" role="tab" :aria-selected="tab === 'u'" @click="tab = 'u'">Used<em x-text="usedN"></em></button>
            </div>
            <div class="pane">
                {{-- x-if: a tab switch builds the rows again, so they rise in again --}}
                <template x-if="tab === 'p'">
                    <div class="pl">
                        <template x-for="r in data?.progress ?? []" :key="r.id">@include('partials.home-rows', ['kind' => 'p'])</template>
                        <p class="none" x-show="!openN"><b>Nothing in progress.</b>Broken or missing eggs? File a request and track it here.</p>
                    </div>
                </template>
                <template x-if="tab === 'u'">
                    <div class="pl">
                        <p class="tot" x-show="usedN"><b x-text="peso(data?.wallet?.used.amt ?? 0)"></b><span x-text="'across ' + usedN + (usedN === 1 ? ' order' : ' orders')"></span></p>
                        <template x-for="v in data?.used ?? []" :key="v.id">@include('partials.home-rows', ['kind' => 'u'])</template>
                        <p class="none" x-show="!usedN"><b>Nothing used yet.</b>Use a voucher code at checkout and the order shows here.</p>
                    </div>
                </template>
            </div>
            <footer>
                <a class="btn" :href="tab === 'p' ? '/my-requests' : '/my-vouchers'"><span x-text="tab === 'p' ? 'All requests' : 'All vouchers'"></span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.5 6l6 6-6 6"/></svg></a>
            </footer>
        </dialog>

        <p class="err pad" role="alert" x-show="err" x-text="err"></p>
    </div>
    @include('partials.reveal')
@endsection
