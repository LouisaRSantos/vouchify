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
                </div>
                <table class="mt rq cu">
                    <thead>
                        <tr>
                            <template x-for="c in cols" :key="c[0]">
                                <th :aria-sort="sort === c[0] ? (dir === 'asc' ? 'ascending' : 'descending') : null">
                                    <button type="button" @click="sortBy(c[0])"><span x-text="c[1]"></span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 15l6-6 6 6"/></svg></button>
                                </th>
                            </template>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="i in (items ? 0 : 8)" :key="i"><tr class="sk" aria-hidden="true"><td><i></i></td><td><i></i></td><td><i class="s"></i></td></tr></template>
                        <template x-for="c in items ?? []" :key="c.id">
                            <tr>
                                <td class="a">
                                    <div class="who">
                                        <i class="ava" x-text="initials(c.name)"></i>
                                        <span><b class="cn" x-text="c.name"></b><small x-text="c.email"></small></span>
                                    </div>
                                </td>
                                <td class="b"><span class="po">Store code </span><span class="ids" x-show="c.store_code" x-text="c.store_code"></span><span class="mute" x-show="!c.store_code">None</span></td>
                                <td class="e"><span class="po">ID </span><span class="ids" x-show="c.shopify_id" x-text="c.shopify_id"></span><span class="mute" x-show="!c.shopify_id">Not in Shopify</span></td>
                            </tr>
                        </template>
                        <template x-if="items && !items.length">
                            <tr class="none"><td colspan="3">
                                <span x-show="q.trim()">No customers match. Clear the search.</span>
                                <span x-show="!q.trim()">No customers yet. The nightly Shopify sync fills this list.</span>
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
        </div>
    </div>
@endsection
