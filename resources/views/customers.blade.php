@extends('layouts.app')

@section('title', 'Customers · Vouchify')
@section('page', 'customers')

@push('assets')
    {{-- before shell.js: the "custs" component must exist when Alpine starts. The list look is shared with Requests. --}}
    @vite(['resources/js/customers.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/customers.css'])
@endpush

@section('content')
    {{-- No data here: customers.js reads GET /api/customers. Markup follows the prototype's custPage(). --}}
    <div class="band">
        <div class="mod" x-data="custs">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4a4 4 0 1 0 .01 0M4 21c0-5 4-7 8-7s8 2 8 7"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Customers</span></p>
                    <h1>Customers</h1>
                    <p>Everyone who buys from your Shopify store. The list refreshes every night.</p>
                </div>
            </div>

            <div class="card">
                <div class="cap">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" @input="search()" aria-label="Search name, email, store code or ID" placeholder="Search name, email, store code or ID" autocomplete="off">
                    </div>
                    <div class="sg" role="group" aria-label="BOS codes">
                        <template x-for="c in chips" :key="c[0]">
                            <button type="button" :aria-pressed="codes === c[0]" @click="pick(c[0])"><span x-text="c[1]"></span><i x-text="c[2] === null ? '' : c[2].toLocaleString('en-US')"></i></button>
                        </template>
                    </div>
                </div>
                <table class="mt rq cu">
                    <thead>
                        <tr>
                            <template x-for="c in cols" :key="c[0]">
                                <th :aria-sort="sort === c[0] ? (dir === 'asc' ? 'ascending' : 'descending') : null">
                                    <button type="button" @click="sortBy(c[0])"><span x-text="c[1]"></span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 15l6-6 6 6"/></svg></button>
                                </th>
                            </template>
                            <th>BOS codes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="i in (items ? 0 : 8)" :key="i"><tr class="sk" aria-hidden="true"><td><i></i></td><td><i></i></td><td><i class="s"></i></td><td><i class="s"></i></td></tr></template>
                        <template x-for="c in items ?? []" :key="c.id">
                            <tr class="go" @click="open(c)">
                                <td class="a">
                                    <div class="who">
                                        <i class="ava" x-text="initials(c.name)"></i>
                                        <button type="button" :aria-label="'BOS codes of ' + c.name"><b class="cn" x-text="c.name"></b><small x-text="c.email"></small></button>
                                    </div>
                                </td>
                                <td class="b"><span class="po">Store code </span><span class="ids" x-show="c.store_code" x-text="c.store_code"></span><span class="mute" x-show="!c.store_code">None</span></td>
                                <td class="e"><span class="po">ID </span><span class="ids" x-show="c.shopify_id" x-text="c.shopify_id"></span><span class="mute" x-show="!c.shopify_id">Not in Shopify</span></td>
                                <td class="f"><span class="st" :class="chip(c)" x-text="label(c)"></span></td>
                            </tr>
                        </template>
                        <template x-if="items && !items.length">
                            <tr class="none"><td colspan="4">
                                <span x-show="q.trim() || codes">No customers match. Clear the search or the filter.</span>
                                <span x-show="!q.trim() && !codes">No customers yet. The nightly Shopify sync fills this list.</span>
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

            {{-- The BOS codes under one customer (slice 15c). Staff only: customers never see BOS. --}}
            <dialog class="drawer" x-ref="drawer" aria-labelledby="codes-h" @click="$event.target === $el && $el.close()" @close="closed()">
                <form novalidate @submit.prevent="add()">
                    <div class="dh">
                        <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg></span>
                        <h2 id="codes-h">BOS codes</h2>
                        <button type="button" @click="$refs.drawer.close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
                    </div>
                    <div class="fields">
                        <p class="who-is"><b x-text="cur?.name"></b><small x-text="cur?.email"></small></p>
                        <p class="mute" x-show="list === null">Loading the codes</p>
                        <p class="mute" x-show="list && !list.length">No code yet. Add the customer's BOS code below.</p>
                        <ul class="cds" x-show="list?.length">
                            <template x-for="k in list ?? []" :key="k.id">
                                <li :class="{ flash: flash === k.id }">
                                    <div class="cd">
                                        <b x-text="k.code"></b>
                                        <small x-text="(k.source === 'manual' ? 'Added by hand' : 'From past requests') + (k.branch_name ? ' · ' + k.branch_name : '')"></small>
                                    </div>
                                    <span class="st" :class="k.confirmed_at ? 's-issued' : 's-review'" x-text="k.confirmed_at ? 'Confirmed ' + day(k.confirmed_at) : 'Not confirmed'"></span>
                                    <div class="act">
                                        <button class="btn alt" type="button" :disabled="busy" @click="confirm(k)" x-text="k.confirmed_at ? 'Unconfirm' : 'Confirm'"></button>
                                        <button class="btn alt rm" type="button" :disabled="busy" @click="remove(k)" x-text="k.ask ? 'Sure? Remove' : 'Remove'"></button>
                                    </div>
                                </li>
                            </template>
                        </ul>
                        <label for="c-code">Add a code
                            <input id="c-code" x-ref="code" x-model="form.code" maxlength="50" autocomplete="off" placeholder="BOS customer code">
                        </label>
                        <label for="c-branch">Branch name (optional)
                            <input id="c-branch" x-model="form.branch" maxlength="150" autocomplete="off">
                        </label>
                        <p class="err" role="alert" x-text="err"></p>
                    </div>
                    <div class="foot">
                        <button class="btn" type="submit" :disabled="busy || !form.code.trim()">Add code</button>
                        <button class="btn alt" type="button" @click="$refs.drawer.close()">Close</button>
                    </div>
                </form>
            </dialog>

            <div class="toast" role="status" x-show="msg" x-cloak x-transition.opacity x-text="msg"></div>
        </div>
    </div>
@endsection
