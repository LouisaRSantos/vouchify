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
        <div class="mod" x-data="reqs" @rq-changed.window="load()">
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

            @include('partials.request-list')
        </div>
    </div>
    @include('partials.request-popup')
@endsection
