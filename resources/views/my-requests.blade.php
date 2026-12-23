@extends('layouts.app')

@section('title', 'Requests · Vouchify')
@section('page', 'requests')

@push('assets')
    {{-- before shell.js: the "myRequests" component must exist when Alpine starts --}}
    @vite(['resources/js/my-requests.js', 'resources/css/lists.css', 'resources/css/requests.css', 'resources/css/my-requests.css'])
@endpush

@section('content')
    {{-- The customer's Requests (slice 31a). No data here: my-requests.js reads GET /api/my/requests. Rows follow the prototype's track(); a row opens /my-requests/{id} (slice 31b). --}}
    <div class="band">
        <div class="mod" x-data="myRequests">
            <div class="mh">
                <span class="tile"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3.500h7l5 5V18.500a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-13a2 2 0 0 1 2-2zM14 3.500v5h5M9 13h6M9 16.500h4"/></svg></span>
                <div>
                    <p class="bc"><a href="{{ route('home') }}">Home</a><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M9.500 6l6 6-6 6"/></svg><span>Requests</span></p>
                    <h1>Requests</h1>
                    <p>Where each of your requests is, from filed to voucher.</p>
                </div>
                <a class="btn" x-show="me?.file" x-cloak :href="me?.file"><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>File a request</a>
            </div>

            <div class="card">
                <div class="cap">
                    <div class="find">
                        <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 4a7 7 0 1 0 .01 0M16 16l5 5"/></svg>
                        <input type="search" x-model="q" @input="search()" aria-label="Search request, DR or order" placeholder="Search request, DR or order" autocomplete="off">
                    </div>
                </div>
                <ul class="rqs" aria-label="Your requests">
                    <template x-for="i in (items ? 0 : 4)" :key="i"><li class="sk" aria-hidden="true"><div class="rqw"><i></i><i class="s"></i></div><div class="rqp"><i class="s"></i></div></li></template>
                    <template x-for="r in items ?? []" :key="r.id">
                        <li :class="r.stage === 'returned' ? 'bad' : ['used', 'rejected', 'covered'].includes(r.stage) ? 'old' : ''">
                            <div class="rqw"><a :href="'/my-requests/' + r.id" x-text="r.pcs + (r.pcs === 1 ? ' pc, ' : ' pcs, ') + r.issue.toLowerCase()"></a><small x-text="r.ticket + ', filed ' + age(r.filed_at).toLowerCase()"></small></div>
                            <div class="rqp">
                                <div aria-hidden="true"><template x-for="n in [0, 1, 2, 3]" :key="n"><i :class="n < r.at ? 'on' : n === r.at ? 'now' : ''"></i></template></div>
                                <span x-text="r.line"></span>
                            </div>
                            <div class="rqf" x-show="r.remarks"><p x-text="r.remarks"></p></div>
                        </li>
                    </template>
                    <template x-if="items && !items.length">
                        <li class="none">
                            <span x-show="q.trim()">No requests match. Clear the search.</span>
                            <span x-show="!q.trim()">No requests yet. When you file one, you can follow it here.</span>
                        </li>
                    </template>
                </ul>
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
