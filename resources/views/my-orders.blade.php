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
                    <template x-for="row in drawn(list)" :key="row.name">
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

            {{-- The order card as a shop receipt (user's OK 2026-12-23): torn paper, receipt type, a status stamp, a barcode drawn from the number --}}
            <dialog class="ocm" x-ref="card" @click="$event.target === $el && $el.close()" aria-label="Order receipt">
                <template x-if="o">
                    <div class="rcw">
                        <button class="rcx" type="button" @click="$refs.card.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                        <article class="rc" :aria-label="'Order ' + o.name">
                            <header class="rch">
                                <svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>
                                <b>BF EGG RESELLER</b>
                                <small>Official order receipt</small>
                            </header>
                            <hr class="cut">
                            <p class="kv"><span>Order</span><i></i><b x-text="o.name"></b></p>
                            <p class="kv"><span>Placed</span><i></i><span x-text="time(o.placed_at)"></span></p>
                            <p class="kv"><span>Payment</span><i></i><span x-text="o.paid ? 'Paid' : 'Not yet'"></span></p>
                            <p class="kv" x-show="who"><span>Customer</span><i></i><span x-text="who"></span></p>
                            <hr class="cut">
                            <template x-for="(s, n) in steps(o)" :key="n">
                                <p class="kv tr" :class="n < o.at ? 'ok' : n === o.at ? 'now' : 'no'"><span x-text="(n < o.at ? '[✓] ' : n === o.at ? '[▸] ' : '[ ] ') + s[0]"></span><i></i><span x-text="s[1]"></span></p>
                            </template>
                            <hr class="cut">
                            <template x-for="(it, n) in o.items" :key="n">
                                <div class="rci"><b x-text="it.title"></b><p class="kv"><span x-text="it.qty + ' × ' + num(it.price)"></span><i></i><span x-text="num(it.amount)"></span></p></div>
                            </template>
                            <hr class="cut">
                            <p class="kv"><span>Subtotal</span><i></i><span x-text="num(o.subtotal)"></span></p>
                            <p class="kv vc" x-show="o.discounts !== '0.00'"><span x-text="o.codes.length ? 'Voucher ' + o.codes.join(', ') : 'Discount'"></span><i></i><span x-text="'−' + num(o.discounts)"></span></p>
                            <hr class="dbl">
                            <p class="rct"><span>Total</span><b x-text="peso(o.total)"></b></p>
                            <p class="save" x-show="o.codes.length && o.discounts !== '0.00'" x-text="'★ You saved ' + peso(o.discounts) + ' with your voucher ★'"></p>
                            <p class="stamp" :class="o.state" aria-hidden="true"><span x-text="o.state === 'delivered' ? 'Delivered' : o.state === 'way' ? 'On the way' : 'Packing'"></span><small x-text="o.state === 'delivered' ? 'Received ' + day(o.delivered_on) : o.state === 'way' ? 'Shipped ' + time(o.fulfilled_at) : o.paid ? 'Paid, being packed' : 'Order placed'"></small></p>
                            <hr class="cut">
                            <footer class="rcf">
                                <b>Thank you, suki!</b>
                                <span x-text="units(o)"></span>
                                <svg class="bars" viewBox="0 0 200 40" preserveAspectRatio="none" aria-hidden="true" x-html="bars(o.name)"></svg>
                                <small x-text="o.name"></small>
                            </footer>
                        </article>
                        <template x-if="o.request">
                            <div class="rca ok"><p>Problem reported<small x-text="o.request.ticket + ', ' + o.request.pcs + (o.request.pcs === 1 ? ' pc ' : ' pcs ') + o.request.issue.toLowerCase() + '.'"></small></p><a class="btn alt" :href="'/my-requests/' + o.request.id" x-text="'Open ' + o.request.ticket"></a></div>
                        </template>
                        <template x-if="!o.request && o.can_report">
                            <div class="rca"><p>Eggs broken or missing?<small>We fill in the order number for you.</small></p><a class="btn" :href="report(o)">Report a problem</a></div>
                        </template>
                        <p class="rca mute" x-show="!o.request && !o.fulfilled_at">You can report a problem once it ships.</p>
                    </div>
                </template>
            </dialog>
        </div>
    </div>
@endsection
