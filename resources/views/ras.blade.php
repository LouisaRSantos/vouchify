@extends('layouts.app')

@section('title', 'RA records · Vouchify')
@section('page', 'ras')

@push('assets')
    {{-- before shell.js: the "raList" component must exist when Alpine starts. The look is the Requests list's (same table rules), and
         a row opens the request popup, so the popup's script and styles come too. --}}
    @vite(['resources/js/ras.js', 'resources/js/request.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/request.css'])
@endpush

@section('content')
    {{-- No data here: ras.js reads GET /api/ras. Markup follows the prototype's raPage() and raFill() (slice 28). --}}
    <div class="band">
        <div class="mod" x-data="raList" @rq-changed.window="load()">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M3.500 8 12 4l8.500 4v8.500L12 20.500l-8.500-4zM3.500 8l8.500 4 8.500-4M12 12v8.500"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}" x-text="pages[0]?.label ?? 'Home'">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>RA records</span></p>
                    <h1>RA records</h1>
                    <p>Returns from the RA project. A DR with no request yet gets one, and its account specialist checks it.</p>
                </div>
            </div>

            <div class="card">
                <div class="cap">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" @input="search()" aria-label="Search name, RA or DR" placeholder="Search name, RA or DR" autocomplete="off">
                    </div>
                </div>
                <table class="mt rq">
                    <thead>
                        <tr>
                            <template x-for="c in cols" :key="c[0]">
                                <th :class="c[2] ? 'num' : ''" :aria-sort="sort === c[0] ? (dir === 'asc' ? 'ascending' : 'descending') : null">
                                    <button type="button" @click="sortBy(c[0])"><span x-text="c[1]"></span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 15l6-6 6 6"/></svg></button>
                                </th>
                            </template>
                            <th><span>Request</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="i in (items ? 0 : 6)" :key="i"><tr class="sk" aria-hidden="true"><td><i></i></td><td><i></i></td><td><i></i></td><td><i></i></td><td><i class="s"></i></td></tr></template>
                        <template x-for="r in items ?? []" :key="r.id">
                            <tr class="go" @click="open($event, r.id)">
                                <td class="a">
                                    <div class="who">
                                        <i class="ava" x-text="initials(r.customer)"></i>
                                        <span><a class="rl" :href="'/requests/' + r.id" x-text="r.customer"></a><small class="ids" x-text="r.ra + ', ' + r.dr"></small></span>
                                    </div>
                                </td>
                                <td class="b" x-text="r.pcs + (r.pcs === 1 ? ' pc, ' : ' pcs, ') + r.issue.toLowerCase()"></td>
                                <td class="e" x-text="age(r.received_at)"></td>
                                <td class="num dk"><b x-show="Number(r.amount) > 0" x-text="peso(r.amount)"></b><span class="mute" x-show="!(Number(r.amount) > 0)">Not set</span></td>
                                <td class="c"><span class="st s-issued">Created<span class="wd">&nbsp;<span x-text="r.ticket"></span></span></span></td>
                            </tr>
                        </template>
                        <template x-if="items && !items.length">
                            <tr class="none"><td colspan="5">
                                <span x-show="q.trim()">No RA matches. Clear the search.</span>
                                <span x-show="!q.trim()">No RA records yet. Returns the RA app sends show up here.</span>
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
    @include('partials.request-popup')
@endsection
