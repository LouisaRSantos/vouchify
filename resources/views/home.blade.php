@extends('layouts.guest')

@section('title', 'Home · Vouchify')

@section('content')
    {{-- Placeholder signed-in page. The real staff layout replaces it in slice 2c. --}}
    <main id="home">
        <div class="card">
            <svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>
            <h2>You're signed in</h2>
            <p class="hint">The staff screens arrive in the next slices.</p>
            <form method="post" action="{{ route('logout') }}">
                @csrf
                <button class="btn">Sign out</button>
            </form>
        </div>
    </main>
@endsection
