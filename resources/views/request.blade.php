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
        @include('partials.request-body', ['page' => true])
    </div>
@endsection
