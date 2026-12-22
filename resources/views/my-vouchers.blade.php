@extends('layouts.app')

@section('title', 'Vouchers · Vouchify')
@section('page', 'vouchers')

@push('assets')
    {{-- before shell.js: the "myVouchers" component must exist when Alpine starts. The coral ticket and the bar come from vouchers.css. --}}
    @vite(['resources/js/my-vouchers.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/vouchers.css', 'resources/css/my-vouchers.css'])
@endpush

@section('content')
    {{-- The customer's Vouchers (slice 32a). No data here: my-vouchers.js reads GET /api/my/vouchers. Markup follows the prototype's vouchers() for a customer. --}}
    <div class="band">
        <div class="mod" x-data="myVouchers">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4zM14 6v12"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Vouchers</span></p>
                    <h1>Vouchers</h1>
                    <p>Codes you can use, and where you used the rest.</p>
                </div>
            </div>

            <p class="err pad" role="alert" x-show="err" x-text="err"></p>

            {{-- nothing yet --}}
            <div class="card" x-show="empty" x-cloak>
                <div class="blank">
                    <h2>No vouchers yet</h2>
                    <p class="mute">When a request is approved, its voucher shows up here with the code to use at checkout.</p>
                </div>
            </div>

            <div class="card" x-show="!empty">
                <div class="sum">
                    <div>
                        <p class="big" x-text="data ? peso(data.counts.ready.amt) : ''">&nbsp;</p>
                        <p x-text="data ? 'still usable out of ' + peso(data.counts.issued) + ' issued' : ''">&nbsp;</p>
                    </div>
                    <div>
                        <div class="bar" role="img" :aria-label="data ? peso(data.counts.ready.amt) + ' usable, ' + peso(data.counts.used.amt) + ' used' : ''"><i :style="'width:' + share + '%'"></i></div>
                        <p class="row sp mute"><span x-text="data ? data.counts.ready.n + ' ready to use' : ''"></span><span x-text="data ? data.counts.used.n + ' used, ' + peso(data.counts.used.amt) : ''"></span></p>
                    </div>
                </div>
            </div>

            <div class="card" x-show="data && data.counts.search" x-cloak>
                <div class="cap">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" @input="search()" aria-label="Search code or order" placeholder="Search code or order" autocomplete="off">
                    </div>
                </div>
            </div>

            <div class="cvs" x-show="!empty">
                <section>
                    <h2>Ready to use</h2>
                    <div class="tks" x-show="!data" aria-hidden="true">
                        <template x-for="i in 2" :key="i"><div class="tk sk"></div></template>
                    </div>
                    <div class="tks" x-show="data">
                        <template x-for="v in data?.ready.items ?? []" :key="v.id">
                            <div class="tk cp">
                                <span><small x-text="detail(v)"></small><b x-text="peso(v.amount)"></b><em x-text="v.code"></em></span>
                                <button type="button" @click="copy(v.code)" :aria-label="'Copy ' + v.code">
                                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 8.500h10.500V20H9zM15 8.500V4H4.500v11.500H9"/></svg>
                                    <span x-text="copied === v.code ? 'Copied' : 'Copy code'">Copy code</span>
                                </button>
                            </div>
                        </template>
                    </div>
                    <p class="mute" x-show="data && !data.ready.total">
                        <span x-show="q.trim()">No ready voucher matches. Clear the search.</span>
                        <span x-show="!q.trim()">Nothing to use right now. The next approved request adds a voucher here.</span>
                    </p>
                    <p class="more" x-show="data && data.ready.total > data.ready.items.length">
                        <span x-text="'Showing ' + data?.ready.items.length + ' of ' + data?.ready.total"></span>
                        <button type="button" class="btn alt" :disabled="busy" @click="more('ready')">Show 50 more</button>
                    </p>
                </section>

                <section class="card" x-show="data && data.used.total" x-cloak>
                    <div class="hmh"><h2>Used</h2></div>
                    <ul class="usd">
                        <template x-for="v in data?.used.items ?? []" :key="v.id">
                            <li>
                                <span><b class="on" x-text="v.order ? 'Order ' + v.order : 'Used'"></b><small x-text="(v.used_at ? day(v.used_at) + ', ' : '') + v.code"></small></span>
                                <b x-text="peso(v.amount)"></b>
                            </li>
                        </template>
                    </ul>
                    <p class="more pad" x-show="data && data.used.total > data.used.items.length">
                        <span x-text="'Showing ' + data?.used.items.length + ' of ' + data?.used.total"></span>
                        <button type="button" class="btn alt" :disabled="busy" @click="more('used')">Show 20 more</button>
                    </p>
                </section>

                <p x-show="data && q.trim() && !data.ready.total && !data.used.total">No vouchers match. Clear the search.</p>
            </div>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection
