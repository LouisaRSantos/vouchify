@extends('layouts.app')

@section('title', 'Requests · Vouchify')
@section('page', 'requests')

@push('assets')
    {{-- before shell.js: the "reqs" component must exist when Alpine starts --}}
    @vite(['resources/js/requests.js', 'resources/css/lists.css', 'resources/css/requests.css'])
@endpush

@section('content')
    {{-- No data here: requests.js reads GET /api/requests. --}}
    <div class="band">
        <div class="mod" x-data="reqs">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3.500h7l5 5V18.500a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-13a2 2 0 0 1 2-2zM14 3.500v5h5M9 13h6M9 16.500h4"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Requests</span></p>
                    <h1>Requests</h1>
                    <p>Every claim, from filed to voucher.</p>
                </div>
                <template x-if="pages.some((p) => p.key === 'file')">
                    <a class="btn" href="{{ route('requests.create') }}"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>File a request</a>
                </template>
            </div>

            <div class="card">
                <div class="cap">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" @input="search()" aria-label="Search requests" placeholder="Search ticket, DR, order or name" autocomplete="off">
                    </div>
                </div>
                <table class="mt rq">
                    <thead>
                        <tr><th>Request</th><th>DR and order</th><th>What</th><th>Status</th><th class="n">Filed</th></tr>
                    </thead>
                    <tbody>
                        <template x-for="i in (items ? 0 : 4)" :key="i"><tr class="sk" aria-hidden="true"><td><i></i></td><td><i></i></td><td><i></i></td><td><i class="s"></i></td><td class="n"></td></tr></template>
                        <template x-for="r in items ?? []" :key="r.id">
                            <tr class="go" @click="open($event, r.id)">
                                <td class="a"><b><a class="rl" :href="'/requests/' + r.id" x-text="r.customer"></a></b><small class="ids" x-text="r.ticket"></small></td>
                                <td class="b"><span class="ids" x-text="r.dr"></span><small x-text="r.order"></small></td>
                                <td class="c"><span x-text="r.pcs + (r.pcs === 1 ? ' pc' : ' pcs')"></span><small x-text="r.issue"></small></td>
                                <td class="d"><span class="st" :class="chip(r.stage)" x-text="r.status"></span></td>
                                <td class="e n" x-text="when(r.filed_at)"></td>
                            </tr>
                        </template>
                        <template x-if="items && !items.length">
                            <tr class="none"><td colspan="5">
                                <span x-show="q.trim()">Nothing matches that search.</span>
                                <span x-show="!q.trim()">No requests yet.</span>
                            </td></tr>
                        </template>
                    </tbody>
                </table>
                <p class="err pad" role="alert" x-show="err" x-text="err"></p>
                <p class="ft" role="status">
                    <span x-text="items ? 'Showing ' + items.length + (next ? ' so far' : '') : 'Loading'"></span>
                    <button class="link" type="button" x-show="next" :disabled="busy" @click="load(true)">Show more</button>
                </p>
            </div>
        </div>
    </div>
@endsection
