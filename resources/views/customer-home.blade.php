@extends('layouts.app')

@section('title', 'Home · Vouchify')
@section('page', 'home')

@section('content')
    {{-- The customer Home (slice 30a): a placeholder until the nav and the egg wallet (slices 30b, 32). No data here: `me` comes from GET /api/me. --}}
    <div class="band">
        <h1 x-text="me ? 'Hi, ' + me.name : ''"></h1>
        <p class="mute">You are signed in. Your requests and vouchers will show up here soon.</p>
    </div>
@endsection
