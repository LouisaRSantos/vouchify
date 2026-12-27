@extends('layouts.guest')

@section('title', 'Set your password · Vouchify')

@section('head')
    @include('partials.egg-preload')
@endsection

@section('content')
    {{-- No data here: setPassword (app.js) checks the link in the address with GET /api/invite/{token}. Same look as the sign-in page. --}}
    <section id="login" aria-label="Set your password"
             x-data="eggLoader('{{ asset('vendor/three-r128/three.min.js') }}')" :class="{ ready, flat }">
        <canvas id="gl" x-ref="gl" aria-hidden="true"></canvas>
        @include('partials.egg-still')
        <div class="say">
            <b><svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>Vouchify</b>
            <span>Broken or missing eggs in your delivery? Turn them into a voucher.</span>
        </div>
        <form id="stub" novalidate x-data="setPassword" @submit.prevent="submit($el)">
            <h2 x-text="state === 'gone' ? 'Link not valid' : 'Set your password'">Set your password</h2>
            <p class="err" role="alert" :hidden="!note" x-text="note" hidden></p>
            <template x-if="state === 'ready'">
                <div>
                    <label for="password">New password
                        <span class="pw">
                            <input id="password" name="password" :type="show ? 'text' : 'password'" autocomplete="new-password" minlength="8" required
                                   :class="{ bad }" :aria-invalid="bad" @input="bad = false">
                            <button type="button" class="eye" @click="show = !show" :aria-label="show ? 'Hide password' : 'Show password'" :aria-pressed="show">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>
                                    <path x-show="show" d="M3 3l18 18"/>
                                </svg>
                            </button>
                        </span>
                    </label>
                    <label for="confirm">Confirm password
                        <input id="confirm" name="confirm" :type="show ? 'text' : 'password'" autocomplete="new-password" required
                               :class="{ bad }" :aria-invalid="bad" @input="bad = false">
                    </label>
                    <p class="hint">At least 8 characters.</p>
                    <button class="btn" :disabled="busy" x-text="busy ? 'Saving…' : 'Set password and sign in'">Set password and sign in</button>
                </div>
            </template>
            <template x-if="state === 'gone'">
                <a class="btn" href="{{ url('/login') }}">Go to sign in</a>
            </template>
            <div class="tear"></div>
            <p class="hint">Trouble? Ask your admin.</p>
        </form>
    </section>
@endsection
