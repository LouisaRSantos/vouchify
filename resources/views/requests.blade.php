@extends('layouts.app')

@section('title', 'Requests · Vouchify')
@section('page', 'requests')

@push('assets')
    {{-- before shell.js: the "reqs" component must exist when Alpine starts --}}
    @vite(['resources/js/requests.js', 'resources/js/request.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/request.css'])
@endpush

@section('content')
    {{-- No data here: requests.js reads GET /api/requests. Markup follows the prototype's reqList() and reqRow(). --}}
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
                        <input type="search" x-model="q" @input="search()" aria-label="Search name, DR or request" placeholder="Search name, DR or request" autocomplete="off">
                    </div>
                    {{-- chips with the sidebar layout (the prototype's admin), a select for the top bar --}}
                    <template x-if="side">
                        <div class="sg rst" role="group" aria-label="Request stage">
                            <template x-for="c in chips" :key="c[0]">
                                <button type="button" :aria-pressed="stage === c[0]" @click="pick(c[0])"><span x-text="c[1]"></span><i x-text="counts?.[c[2]] ?? ''"></i></button>
                            </template>
                        </div>
                    </template>
                    <template x-if="!side">
                        <select aria-label="Request stage" x-model="stage" @change="pick(stage)">
                            <option value="">All stages</option>
                            <template x-for="o in options" :key="o[0]"><option :value="o[0]" x-text="o[1]"></option></template>
                        </select>
                    </template>
                </div>
                <table class="mt rq">
                    <thead>
                        <tr>
                            <template x-for="c in cols" :key="c[0]">
                                <th :class="c[2] ? 'num' : ''" :aria-sort="sort === c[0] ? (dir === 'asc' ? 'ascending' : 'descending') : null">
                                    <button type="button" @click="sortBy(c[0])"><span x-text="c[1]"></span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 15l6-6 6 6"/></svg></button>
                                </th>
                            </template>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="i in (items ? 0 : 6)" :key="i"><tr class="sk" aria-hidden="true"><td><i></i></td><td><i></i></td><td><i></i></td><td><i></i></td><td><i class="s"></i></td></tr></template>
                        <template x-for="r in items ?? []" :key="r.id">
                            <tr class="go" @click="open($event, r.id)">
                                <td class="a">
                                    <div class="who">
                                        <i class="ava" x-text="initials(r.customer)"></i>
                                        <span><a class="rl" :href="'/requests/' + r.id" x-text="r.customer"></a><small class="ids" x-text="r.ticket + ', ' + r.dr"></small></span>
                                    </div>
                                </td>
                                <td class="b"><span x-text="r.pcs + (r.pcs === 1 ? ' pc, ' : ' pcs, ') + r.issue.toLowerCase()"></span><template x-if="r.amount"><b class="po" x-text="', ' + peso(r.amount)"></b></template>
                                    <span class="src" x-show="r.auto"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M13 3 5 13.500h6L10 21l8.500-10.500H12z"/></svg>Auto validated</span>
                                    <span class="src" x-show="r.source === 'ra'"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M3.500 8 12 4l8.500 4v8.500L12 20.500l-8.500-4zM3.500 8l8.500 4 8.500-4M12 12v8.500"/></svg>From RA</span>
                                </td>
                                <td class="e" x-text="age(r.filed_at)"></td>
                                <td class="num dk"><b x-show="r.amount" x-text="peso(r.amount)"></b><span class="mute" x-show="!r.amount">Not set</span></td>
                                <td class="c"><span class="st" :class="chip(r.stage)" x-text="r.status"></span></td>
                            </tr>
                        </template>
                        <template x-if="items && !items.length">
                            <tr class="none"><td colspan="5">
                                <span x-show="q.trim() || stage">No requests match. Clear the search or choose another stage.</span>
                                <span x-show="!q.trim() && !stage">No requests yet.</span>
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
    {{-- The request as a popup (the prototype's admin): request.js fills it when a row asks for it. Same body as the page. --}}
    <dialog class="rqm" x-data="request({ pop: true })" @rq-open.window="show($event.detail)" @click="$event.target === $el && $el.close()" aria-label="Request">
        <div class="mhd">
            <b x-text="r?.ticket ?? ''"></b>
            @include('partials.request-stepper')
            <button class="rnd" type="button" @click="$el.closest('dialog').close()" aria-label="Close"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
        </div>
        @include('partials.request-body', ['page' => false])
    </dialog>
@endsection
