@extends('layouts.guest')

@section('title', 'Sign in · Vouchify')

@section('content')
    {{-- The page and the form work on their own. The 3D egg is added by eggLoader; the flat egg is its fallback (docs/design.md). --}}
    <section id="login" aria-label="Sign in"
             x-data="eggLoader('{{ asset('vendor/three-r128/three.min.js') }}')" :class="{ ready, flat }">
        <canvas id="gl" x-ref="gl" aria-hidden="true"></canvas>
        <svg id="eggflat" viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>
        <div class="say">
            <b><svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>Vouchify</b>
            <span>Broken or missing eggs in your delivery? Turn them into a voucher.</span>
        </div>
        <form id="stub" method="post" action="{{ url('/login') }}" novalidate x-data="signIn" @submit.prevent="submit($el)">
            <h2>Sign in</h2>
            <label for="email">Email
                <input id="email" name="email" type="email" autocomplete="username" required>
            </label>
            <label for="password">Password
                <input id="password" name="password" type="password" autocomplete="current-password" required>
            </label>
            <p class="err" role="alert" :hidden="!note" x-text="note" hidden></p>
            <button class="btn" :disabled="busy" x-text="busy ? 'Signing in…' : 'Sign in'">Sign in</button>
            <div class="tear"></div>
            <p class="hint">Trouble signing in? Ask your admin.</p>
        </form>
    </section>
@endsection
