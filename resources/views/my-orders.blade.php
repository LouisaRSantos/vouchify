@extends('layouts.app')

@section('title', 'Orders · Vouchify')
@section('page', 'orders')

@push('assets')
    {{-- before shell.js: the "myOrders" component must exist when Alpine starts --}}
    @vite(['resources/js/my-orders.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/my-requests.css', 'resources/css/my-orders.css'])
@endpush

@section('content')
    {{-- The customer's Orders (slice 34b, the prototype's ordPage, ordRow and orderCard). No data here: my-orders.js reads GET /api/my/orders.
         A row opens the order card (a dialog, from the same answer: no second request). --}}
    <div class="band">
        <div class="mod" x-data="myOrders">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 8h12l1 12H5zM9 10V7a3 3 0 0 1 6 0v3"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Orders</span></p>
                    <h1>Orders</h1>
                    <p>Your deliveries, and a quick way to report broken or missing eggs.</p>
                </div>
            </div>

            <div class="card">
                <div class="cap">
                    <h2 x-show="!many">Your orders</h2>
                    <div class="find" x-show="many" x-cloak>
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" @input="search()" aria-label="Search order, item or voucher" placeholder="Search order, item or voucher" autocomplete="off" maxlength="50">
                    </div>
                    <div class="sg" role="group" aria-label="Filter">
                        <template x-for="s in segs" :key="s[0]">
                            <button type="button" :aria-pressed="of === s[0]" @click="of = s[0]"><span x-text="s[1]"></span><i x-text="fit(s[0]).length"></i></button>
                        </template>
                    </div>
                </div>
                <ul class="rqs ord" aria-label="Your orders">
                    <template x-for="i in (orders ? 0 : 4)" :key="i"><li class="sk" aria-hidden="true"><div class="rqw"><i></i><i class="s"></i></div><div class="rqp"><i class="s"></i></div></li></template>
                    <template x-for="row in list" :key="row.name">
                        <li>
                            <div class="rqw"><a :href="'#' + row.name" @click.prevent="open(row)" x-text="'Order ' + row.name"></a><small x-text="day(row.placed_at) + ', ' + what(row)"></small></div>
                            <div class="rqp">
                                <div aria-hidden="true"><template x-for="n in [0, 1, 2, 3]" :key="n"><i :class="n < row.at ? 'on' : n === row.at ? 'now' : ''"></i></template></div>
                                <span x-text="line(row)"></span>
                            </div>
                            <b class="otot" x-text="peso(row.total)"></b>
                            <svg class="ic go" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg>
                            <div class="rqf orp" x-show="row.can_report"><p>Eggs broken or missing?</p><a class="btn alt" :href="report(row)">Report a problem</a></div>
                        </li>
                    </template>
                    <template x-if="orders && !list.length">
                        <li class="none" x-text="q.trim() ? `No orders match “${q.trim()}”.` : 'No orders here yet.'"></li>
                    </template>
                </ul>
                <p class="err pad" role="alert" x-show="err" x-text="err"></p>
            </div>

            <dialog class="ocm" x-ref="card" @click="$event.target === $el && $el.close()" aria-label="Order">
                <template x-if="o">
                    <div>
                        <div class="mhd">
                            <b x-text="'Order ' + o.name"></b>
                            <button class="rnd" type="button" @click="$refs.card.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                        </div>
                        <div class="ocd">
                            <p class="row"><span class="st" :class="o.state === 'way' ? 's-logistics' : 's-review'" x-text="o.state === 'way' ? 'On the way' : 'Packing'"></span><span class="mute" x-text="'Placed ' + time(o.placed_at)"></span></p>
                            <ol class="otl">
                                <template x-for="(s, n) in steps(o)" :key="n">
                                    <li :class="n < o.at ? 'on' : n === o.at ? 'now' : ''"><b x-text="s[0]"></b><small x-text="s[1]"></small></li>
                                </template>
                            </ol>
                            <table class="oit">
                                <thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Price</th><th class="num">Amount</th></tr></thead>
                                <tbody>
                                    <template x-for="(it, n) in o.items" :key="n">
                                        <tr><td x-text="it.title"></td><td class="num" x-text="it.qty"></td><td class="num" x-text="peso(it.price)"></td><td class="num" x-text="peso(it.amount)"></td></tr>
                                    </template>
                                </tbody>
                                <tfoot>
                                    <tr><th colspan="3">Subtotal</th><td class="num" x-text="peso(o.subtotal)"></td></tr>
                                    <tr x-show="o.discounts !== '0.00'"><th colspan="3"><span x-text="o.codes.length ? 'Voucher ' : 'Discount'"></span><span class="ids" x-text="o.codes.join(', ')"></span></th><td class="num" x-text="'−' + peso(o.discounts)"></td></tr>
                                    <tr class="tot"><th colspan="3">Total</th><td class="num" x-text="peso(o.total)"></td></tr>
                                </tfoot>
                            </table>
                            <template x-if="o.request">
                                <div class="stack">
                                    <div class="say2 ok"><b>Problem reported</b><p x-text="o.request.ticket + ', ' + o.request.pcs + (o.request.pcs === 1 ? ' pc ' : ' pcs ') + o.request.issue.toLowerCase() + '.'"></p></div>
                                    <a class="btn alt" :href="'/my-requests/' + o.request.id" x-text="'Open ' + o.request.ticket"></a>
                                </div>
                            </template>
                            <template x-if="!o.request && o.can_report">
                                <div class="stack">
                                    <a class="btn" :href="report(o)">Report a problem</a>
                                    <p class="mute">We fill in the order number for you.</p>
                                </div>
                            </template>
                            <p class="mute" x-show="!o.request && !o.fulfilled_at">You can report a problem once it ships.</p>
                        </div>
                    </div>
                </template>
            </dialog>
        </div>
    </div>
@endsection
