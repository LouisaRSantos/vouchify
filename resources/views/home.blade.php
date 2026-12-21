@extends('layouts.app')

@section('title', 'Home · Vouchify')
@section('page', 'home')

@section('content')
    {{-- Placeholder until the real home and dashboard are built. The title comes from the nav (Home or Dashboard). --}}
    <div class="band">
        <h1 x-text="title"></h1>
        <div class="card placeholder">
            <svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>
            <h2>You're signed in</h2>
            <p class="hint">The staff screens arrive in the next slices.</p>
        </div>
    </div>
@endsection
