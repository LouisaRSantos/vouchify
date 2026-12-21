@extends('layouts.app')

@section('title', 'Request · Vouchify')
@section('page', 'requests')

@push('assets')
    {{-- before shell.js: the "request" component must exist when Alpine starts. requests.css has the status chips. --}}
    @vite(['resources/js/request.js', 'resources/css/requests.css', 'resources/css/request.css'])
@endpush

@section('content')
    {{-- No data here: request.js reads GET /api/requests/{id} and /history (the id comes from the address). --}}
    <div x-data="request">
        <div class="band">
            <div class="crumb">
                <a class="bk" href="{{ route('requests.index') }}"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M14.500 6l-6 6 6 6"/></svg>Back to Requests</a>
                <div class="stp" x-show="nav" x-cloak>
                    <button type="button" :disabled="!nav?.newer" @click="go(nav.newer)" aria-label="Previous request"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M14.500 6l-6 6 6 6"/></svg><span>Previous</span></button>
                    <span x-text="nav ? nav.pos + ' of ' + nav.total : ''"></span>
                    <button type="button" :disabled="!nav?.older" @click="go(nav.older)" aria-label="Next request"><span>Next</span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg></button>
                </div>
            </div>

            <template x-if="gone">
                <div class="rq-gone">
                    <h1>Request not found</h1>
                    <p class="mute">It may have been removed, or it is not one of yours.</p>
                </div>
            </template>
            <p class="err" role="alert" x-show="err" x-text="err"></p>

            <template x-if="!r && !gone && !err">
                <div class="rq-sk" aria-hidden="true"><i class="h"></i><i class="s"></i><i class="e"></i></div>
            </template>

            <template x-if="r">
                <div>
                    <h1 x-text="headline"></h1>
                    <p class="row"><span class="st" :class="chip(r.stage)" x-text="r.status"></span><span x-text="r.ticket + ', filed ' + when(r.filed_at)"></span></p>
                    <div class="prg" :class="{ go: at > 0 }" x-show="at > 0" :style="{ '--from': 0, '--to': at, '--ms': at * 0.55 + 's' }">
                        <div class="trk"><i></i><b x-show="working"></b></div>
                        <ol class="steps">
                            <template x-for="s in steps" :key="s.label">
                                <li :class="{ on: s.on, bad: s.bad, now: s.now }" :style="{ '--w': s.w }" :aria-current="s.cur ? 'step' : null">
                                    <span class="nd"><svg aria-hidden="true" viewBox="0 0 60 72"><use :href="'#e-' + s.icon"/></svg></span>
                                    <span x-text="s.label"></span>
                                </li>
                            </template>
                        </ol>
                    </div>
                </div>
            </template>
        </div>

        <div class="band white" x-show="r" x-cloak>
            <div class="rq-wrap">
                <div class="det">
                    <div class="stack">
                        <div class="say2" x-show="r?.remarks && r.stage === 'returned'">
                            <b>Returned to customer</b>
                            <p x-text="r?.remarks"></p>
                        </div>

                        <div class="evi">
                            <div>
                                <h2>Proof</h2>
                                <p class="mute">No photos yet.</p>
                            </div>
                            <div class="stack">
                                <template x-if="bos">
                                    <section class="bos" :class="bos.cls">
                                        <h2 x-text="bos.title"></h2>
                                        <p x-text="bos.text"></p>
                                        <table class="cmp" x-show="bos.rows">
                                            <thead><tr><th></th><th>Request</th><th>BOS</th><th></th></tr></thead>
                                            <tbody>
                                                <template x-for="row in bos.rows ?? []" :key="row.label">
                                                    <tr :class="{ no: row.ok === false }">
                                                        <th scope="row" x-text="row.label"></th>
                                                        <td x-text="row.a"></td>
                                                        <td x-text="row.b"></td>
                                                        <td>
                                                            <svg x-show="row.ok === true" viewBox="0 0 24 24" role="img" aria-label="Match"><path d="M5 13l4.500 4.500L19 7"/></svg>
                                                            <svg x-show="row.ok === false" viewBox="0 0 24 24" role="img" aria-label="Different"><path d="M6 6l12 12M18 6 6 18"/></svg>
                                                        </td>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </table>
                                        <p class="mute" x-show="bos.rows">The customer code is not mapped to a customer yet, so it cannot be compared.</p>
                                        <template x-if="bos.lines.length">
                                            <div>
                                                <table class="cmp lines">
                                                    <thead><tr><th>Returned in BOS</th><th class="n">Pcs</th><th class="n">Amount</th></tr></thead>
                                                    <tbody>
                                                        <template x-for="l in bos.lines" :key="l.code">
                                                            <tr><td x-text="l.item"></td><td class="n" x-text="l.pcs"></td><td class="n" x-text="peso(l.amount)"></td></tr>
                                                        </template>
                                                        <tr class="tot"><th scope="row">Amount from BOS</th><td class="n"></td><td class="n" x-text="peso(r.check.amount)"></td></tr>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </template>
                                    </section>
                                </template>

                                <dl>
                                    <dt>Shopify email</dt><dd x-text="r?.email"></dd>
                                    <dt>DR number</dt><dd x-text="r?.dr"></dd>
                                    <dt>Order</dt><dd x-text="r?.order"></dd>
                                    <dt>Delivered</dt><dd x-text="r ? day(r.delivered) : ''"></dd>
                                    <dt>Issue</dt><dd x-text="r?.issue"></dd>
                                    <dt>Quantity</dt><dd x-text="r ? r.pcs + (r.pcs === 1 ? ' pc' : ' pcs') : ''"></dd>
                                    <dt>Account specialist</dt><dd x-text="r?.specialist ?? 'Not assigned'"></dd>
                                    <template x-if="r?.notes"><dt>Notes</dt></template>
                                    <template x-if="r?.notes"><dd x-text="r.notes"></dd></template>
                                </dl>
                            </div>
                        </div>

                        <div class="hist">
                            <h2>History</h2>
                            <ul class="log" aria-live="polite">
                                <template x-if="!events"><li class="sk" aria-hidden="true"><span></span><i></i></li></template>
                                <template x-for="(e, i) in events ?? []" :key="i">
                                    <li :class="e.k">
                                        <span><b x-text="e.who"></b> <span x-text="e.what"></span></span>
                                        <time x-text="when(e.at)"></time>
                                        <p x-show="e.note" x-text="e.note"></p>
                                    </li>
                                </template>
                            </ul>
                        </div>
                    </div>

                    <aside class="stick sheet" id="act">
                        <h2 x-text="panel.title"></h2>
                        <p x-text="panel.text"></p>
                    </aside>
                </div>
            </div>
        </div>
    </div>
@endsection
