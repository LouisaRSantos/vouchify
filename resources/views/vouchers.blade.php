@extends('layouts.app')

@section('title', 'Vouchers · Vouchify')
@section('page', 'vouchers')

@push('assets')
    {{-- before shell.js: the "voucherList" component must exist when Alpine starts. The list look is shared with Requests. --}}
    @vite(['resources/js/vouchers.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/vouchers.css'])
@endpush

@section('content')
    {{-- No data here: vouchers.js reads GET /api/vouchers. Markup follows the prototype's vouchDesk() (slice 26a: the list; pickers and By customer come in 26b). --}}
    <div class="band">
        <div class="mod" x-data="voucherList">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4zM14 6v12"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Vouchers</span></p>
                    <h1>Vouchers</h1>
                    <p>What was issued, used and is still usable.</p>
                </div>
            </div>

            <div class="card vst" role="group" aria-label="Status" aria-live="polite">
                <template x-for="c in cards" :key="c[0]">
                    <button type="button" :aria-pressed="status === c[0]" @click="pick(c[0])">
                        <span x-text="c[1]"></span>
                        <b x-text="counts ? peso(counts[c[2]].amt) : ''">&nbsp;</b>
                        <small x-text="counts ? plural(counts[c[2]].n) : ''">&nbsp;</small>
                    </button>
                </template>
            </div>

            <div class="card">
                <div class="cap">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" @input="search()" aria-label="Search code, name or order" placeholder="Search code, name or order" autocomplete="off">
                    </div>
                </div>
                <table class="mt vl">
                    <thead>
                        <tr>
                            <template x-for="c in cols" :key="c[0]">
                                <th :class="c[2]" :aria-sort="c[3] ? (sort === c[0] ? (dir === 'asc' ? 'ascending' : 'descending') : 'none') : null">
                                    <template x-if="c[3]"><button type="button" @click="sortBy(c[0])"><span x-text="c[1]"></span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 15l6-6 6 6"/></svg></button></template>
                                    <template x-if="!c[3]"><span x-text="c[1]"></span></template>
                                </th>
                            </template>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="i in (vouchers ? 0 : 8)" :key="i"><tr class="sk" aria-hidden="true"><td><i></i></td><td><i class="s"></i></td><td><i class="s"></i></td><td><i class="s"></i></td></tr></template>
                        <template x-for="v in vouchers ?? []" :key="v.id">
                            <tr class="go" @click="open(v)">
                                <td>
                                    <span class="vc"><button type="button" class="ids" x-text="v.code"></button><small x-text="v.customer"></small></span>
                                </td>
                                <td class="cu"><span class="nm"><span x-text="v.customer"></span><small x-text="v.email"></small></span></td>
                                <td class="or">
                                    <template x-if="v.used"><span><span class="ids" x-show="v.order" x-text="v.order"></span><small x-show="v.used_at" x-text="day(v.used_at)"></small></span></template>
                                    <span class="d" x-show="!v.used">Not used yet</span>
                                </td>
                                <td class="d is" x-text="v.issued ? day(v.issued) : '–'"></td>
                                <td class="stc"><span class="st" :class="v.used ? 's-used' : 's-issued'" x-text="v.used ? 'Used' : 'Ready'"></span></td>
                                <td class="num"><b x-text="peso(v.amount)"></b></td>
                            </tr>
                        </template>
                        <template x-if="vouchers && !vouchers.length">
                            <tr class="none"><td colspan="6">
                                <span x-show="q.trim() || status">No voucher matches. Try another search or status.</span>
                                <span x-show="!q.trim() && !status">No vouchers yet. Approved requests show up here.</span>
                            </td></tr>
                        </template>
                    </tbody>
                </table>
                <p class="err pad" role="alert" x-show="err" x-text="err"></p>
                <p class="ft" role="status">
                    <span x-text="foot"></span>
                    <span class="pgr" x-show="pageCount > 1">
                        <button type="button" :disabled="page <= 1 || busy" @click="go(page - 1)" aria-label="Previous page"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M14.500 6l-6 6 6 6"/></svg></button>
                        <span x-text="'Page ' + page + ' of ' + pageCount"></span>
                        <button type="button" :disabled="page >= pageCount || busy" @click="go(page + 1)" aria-label="Next page"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg></button>
                    </span>
                </p>
            </div>

            {{-- One voucher: the coral ticket with the code, and what happened to it (prototype: the voucher drawer). --}}
            <dialog class="drawer" x-ref="drawer" aria-labelledby="vch-h" @click="$event.target === $el && $el.close()" @close="cur = null">
                <form novalidate @submit.prevent>
                    <div class="dh">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4zM14 6v12"/></svg></span>
                        <h2 id="vch-h" x-text="cur?.code"></h2>
                        <button type="button" @click="$refs.drawer.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </div>
                    <div class="fields" x-show="cur">
                        <div class="tk" :class="{ used: cur?.used }">
                            <span><small x-text="cur?.customer"></small><b x-text="cur ? peso(cur.amount) : ''"></b><em x-text="cur?.code"></em></span>
                            <span x-html="cur?.used ? 'Used' + (cur.used_at ? '<br>' + short(cur.used_at) : '') : 'Ready<br>to use'"></span>
                        </div>
                        <dl class="kv">
                            <dt>Customer</dt><dd><span x-text="cur?.customer"></span><small class="sm" x-text="cur?.email"></small></dd>
                            <dt>Issued</dt><dd x-text="cur?.issued ? day(cur.issued) : '–'"></dd>
                            <dt>Approved by</dt><dd x-text="cur?.approver ?? 'Not recorded'"></dd>
                            <dt>Request</dt><dd><a :href="'/requests/' + cur?.request" x-text="cur?.ticket"></a></dd>
                            <dt>Used on</dt>
                            <dd>
                                <span x-show="!cur?.used">Not used yet</span>
                                <span x-show="cur?.used"><span x-show="cur?.order" x-text="cur?.order"></span><span x-show="!cur?.order">Used</span><small class="sm" x-show="cur?.used_at" x-text="cur?.used_at ? day(cur.used_at) : ''"></small></span>
                            </dd>
                        </dl>
                        <p class="err" role="alert" x-show="drawerErr" x-text="drawerErr"></p>
                    </div>
                    <div class="foot">
                        <button class="btn" type="button" @click="copy()"><span x-text="copied ? 'Copied' : 'Copy code'">Copy code</span></button>
                        <button class="btn alt" type="button" x-show="cur?.resend" x-cloak :disabled="sending" @click="resend()"><span x-text="sending ? 'Queueing…' : 'Resend email'">Resend email</span></button>
                    </div>
                </form>
            </dialog>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection
