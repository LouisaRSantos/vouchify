@extends('layouts.app')

@section('title', 'Request · Vouchify')
@section('page', 'requests')

@push('assets')
    {{-- before shell.js: the "request" component must exist when Alpine starts. requests.css has the status chips. --}}
    @vite(['resources/js/request.js', 'resources/css/requests.css', 'resources/css/request.css'])
@endpush

@section('content')
    {{-- The customer's request screen (slice 31b): the staff screen's body, reading /api/my/requests/{id}. No data here. --}}
    <div x-data="request({ mine: true })">
        @include('partials.request-body', ['page' => true, 'mine' => true])
    </div>
@endsection
