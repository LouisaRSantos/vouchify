@extends('layouts.app')

@section('title', 'Items · Vouchify')
@section('page', 'items')

@push('assets')
    {{-- before shell.js: the "itemList" component must exist when Alpine starts. The list look is shared with Requests. --}}
    @vite(['resources/js/items.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/items.css'])
@endpush

@section('content')
    {{-- No data here: items.js reads GET /api/items. Markup follows the prototype's itemsPage(); read only (slice 19). --}}
    <div class="band">
        <div class="mod" x-data="itemList">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3c4 0 7 6 7 10.500a7 7 0 0 1-14 0C5 9 8 3 12 3z"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Items</span></p>
                    <h1>Items</h1>
                    <p>Every egg product from the BOS item master, and how often each one is claimed.</p>
                </div>
                {{-- Admin only (items.sync): it queues the job, the page never reads BOS. --}}
                <button class="btn alt" type="button" x-show="canSync" x-cloak :disabled="syncing" :class="{ spin: syncing }" @click="sync()">
                    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 0 0-14.500-3.500L4 9M4 4.500V9h4.500M4 13a8 8 0 0 0 14.500 3.500L20 15M20 19.500V15h-4.500"/></svg><span x-text="syncing ? 'Syncing…' : 'Sync from BOS'">Sync from BOS</span>
                </button>
            </div>

            <div class="kpis" aria-live="polite">
                <div><small>Items</small><b x-text="num(all)">&nbsp;</b><span x-text="claimed === null ? '' : num(claimed) + ' claimed'">&nbsp;</span></div>
                <div><small>Claims</small><b x-text="totals ? num(totals.claims) : ''">&nbsp;</b><span x-text="claimed === null ? '' : 'on ' + num(claimed) + ' items'">&nbsp;</span></div>
                <div><small>Pieces claimed</small><b x-text="totals ? num(totals.pcs) : ''">&nbsp;</b><span>broken or missing</span></div>
                <div><small>Refunded</small><b x-text="totals ? peso(totals.amt) : ''">&nbsp;</b><span>in vouchers</span></div>
            </div>

            <div class="card">
                <div class="cap">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" @input="search()" aria-label="Search item name or code" placeholder="Search item name or code" autocomplete="off">
                    </div>
                    <div class="sg" role="group" aria-label="Filter items">
                        <template x-for="c in chips" :key="c[0]">
                            <button type="button" :aria-pressed="show === c[0]" @click="pick(c[0])"><span x-text="c[1]"></span><i x-text="c[2] === null ? '' : num(c[2])"></i></button>
                        </template>
                    </div>
                </div>
                <table class="mt it">
                    <thead>
                        <tr>
                            <template x-for="c in cols" :key="c[0]">
                                <th :class="(c[2] ? 'num n ' : '') + c[3]" :aria-sort="c[4] ? (sort === c[0] ? (dir === 'asc' ? 'ascending' : 'descending') : 'none') : null">
                                    <template x-if="c[4]"><button type="button" @click="sortBy(c[0])"><span x-text="c[1]"></span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 15l6-6 6 6"/></svg></button></template>
                                    <template x-if="!c[4]"><span x-text="c[1]"></span></template>
                                </th>
                            </template>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="i in (items ? 0 : 8)" :key="i"><tr class="sk" aria-hidden="true"><td><i></i></td><td><i class="s"></i></td><td><i class="s"></i></td><td><i class="s"></i></td></tr></template>
                        <template x-for="i in items ?? []" :key="i.id">
                            <tr class="go" @click="open(i)">
                                <td>
                                    <div class="who">
                                        <span class="pic" aria-hidden="true" x-html="egg(i)"></span>
                                        <span><button type="button" x-text="i.name"></button><small class="code" x-text="i.code"></small></span>
                                    </div>
                                </td>
                                <td class="d ty" x-text="i.type ?? '–'"></td>
                                <td class="d" x-text="unit(i)"></td>
                                <td class="num"><span x-text="i.n || '–'"></span><span class="ph" x-show="i.n"> claims</span></td>
                                <td class="num" x-text="i.pcs ? i.pcs.toLocaleString('en-US') + ' pcs' : '–'"></td>
                                <td class="num"><b x-text="Number(i.amt) ? peso(i.amt) : '–'"></b></td>
                                <td class="num d la" x-text="i.last ? day(i.last) : 'Never'"></td>
                            </tr>
                        </template>
                        <template x-if="items && !items.length">
                            <tr class="none"><td colspan="7">
                                <span x-show="q.trim() || show">No item matches. Try another search or filter.</span>
                                <span x-show="!q.trim() && !show">No items yet. The nightly BOS sync fills this list.</span>
                            </td></tr>
                        </template>
                    </tbody>
                </table>
                <p class="err pad" role="alert" x-show="err" x-text="err"></p>
                <p class="ft" role="status">
                    <span :class="{ bad: run?.status === 'failed' && !syncing }" x-text="foot"></span>
                    <span class="pgr" x-show="pageCount > 1">
                        <button type="button" :disabled="page <= 1 || busy" @click="go(page - 1)" aria-label="Previous page"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M14.500 6l-6 6 6 6"/></svg></button>
                        <span x-text="'Page ' + page + ' of ' + pageCount"></span>
                        <button type="button" :disabled="page >= pageCount || busy" @click="go(page + 1)" aria-label="Next page"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg></button>
                    </span>
                </p>
            </div>

            {{-- One item: product info from BOS, and the claim numbers of the row (slice 19b; the latest claims come with 19c). --}}
            <dialog class="drawer" x-ref="drawer" aria-labelledby="item-h" @click="$event.target === $el && $el.close()" @close="cur = null">
                <form novalidate @submit.prevent>
                    <div class="dh">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3c4 0 7 6 7 10.500a7 7 0 0 1-14 0C5 9 8 3 12 3z"/></svg></span>
                        <h2 id="item-h" x-text="cur?.name"></h2>
                        <button type="button" @click="$refs.drawer.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </div>
                    <div class="fields" x-show="cur">
                        <div class="uhd"><span class="pic" aria-hidden="true" x-html="cur ? egg(cur) : ''"></span><span><b x-text="cur?.code"></b><small>From the BOS item master</small></span></div>
                        <h3 class="sub3">Product info</h3>
                        <dl class="kv">
                            <dt>Item code</dt><dd x-text="cur?.code"></dd>
                            <dt>Item name</dt><dd x-text="cur?.name"></dd>
                            <dt>Type</dt><dd x-text="cur?.type ?? '–'"></dd>
                            <dt>Unit</dt><dd x-text="cur ? unit(cur, true) : ''"></dd>
                        </dl>
                        <h3 class="sub3">Claim info</h3>
                        <dl class="kv">
                            <dt>Times claimed</dt><dd x-text="cur?.n"></dd>
                            <dt>Pieces claimed</dt><dd x-text="cur ? cur.pcs.toLocaleString('en-US') + ' pcs' : ''"></dd>
                            <dt>Total amount</dt><dd x-text="cur ? peso(cur.amt) : ''"></dd>
                            <dt>Last claimed</dt><dd x-text="cur?.last ? day(cur.last) : 'Never'"></dd>
                        </dl>
                        <template x-if="claims?.length">
                            <div>
                                <h3 class="sub3">Latest claims</h3>
                                <ul class="mini">
                                    <template x-for="c in claims" :key="c.id">
                                        <li>
                                            <a :href="'/requests/' + c.id" x-text="c.ticket"></a>
                                            <span x-text="c.customer + ' · ' + c.pcs + ' pcs'"></span>
                                            <span class="st" :class="chip(c.stage)" x-text="c.label"></span>
                                        </li>
                                    </template>
                                </ul>
                            </div>
                        </template>
                    </div>
                    <div class="foot"><button class="btn alt" type="button" @click="$refs.drawer.close()">Close</button></div>
                </form>
            </dialog>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection
