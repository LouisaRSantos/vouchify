@extends('layouts.guest')

@php $welcome = $welcome ?? false; @endphp
@section('title', ($welcome ? 'Set up your account' : 'Forgot password').' · Vouchify')

@section('content')
    {{-- No data here: forgot (app.js) asks POST /api/forgot, then POST /api/forgot/reset. Same look as the sign-in page. --}}
    <section id="login" aria-label="{{ $welcome ? 'Set up your account' : 'Forgot password' }}"
             x-data="eggLoader('{{ asset('vendor/three-r128/three.min.js') }}')" :class="{ ready, flat }">
        <canvas id="gl" x-ref="gl" aria-hidden="true"></canvas>
        <svg id="eggflat" viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>
        <div class="say">
            <b><svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>Vouchify</b>
            <span>Broken or missing eggs in your delivery? Turn them into a voucher.</span>
        </div>
        <form id="stub" novalidate x-data="{{ $welcome ? "forgot('/api/welcome')" : 'forgot' }}" @submit.prevent="step === 'email' ? send() : reset($el)">
            <h2>{{ $welcome ? 'Set up your account' : 'Forgot password' }}</h2>
            <template x-if="step === 'email'">
                <div class="fgrid">
                    <p class="hint">{{ $welcome ? 'Enter the email on your Shopify account and we will send you a 6-digit code to set your password.' : 'Enter your email and we will send you a 6-digit code.' }}</p>
                    <label for="email">Email
                        <input id="email" name="email" type="email" autocomplete="username" required x-model="email"
                               :class="{ bad }" :aria-invalid="bad" @input="bad = false">
                    </label>
                    <p class="err" role="alert" :hidden="!note" x-text="note" hidden></p>
                    <button class="btn" :disabled="busy" x-text="busy ? 'Sending…' : 'Send code'">Send code</button>
                </div>
            </template>
            <template x-if="step === 'code'">
                <div class="fgrid">
                    <p class="hint">{{ $welcome ? 'If that email is registered, we sent a code.' : 'If that email has an account, we sent a code.' }} It expires in <span x-text="minutes"></span> minutes.</p>
                    <label for="code">Code
                        <input id="code" name="code" class="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]*" required
                               :class="{ bad }" :aria-invalid="bad" @input="bad = false">
                    </label>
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
                    <p class="err" role="alert" :hidden="!note" x-text="note" hidden></p>
                    <button class="btn" :disabled="busy" x-text="busy ? 'Saving…' : 'Set new password'">Set new password</button>
                    <div class="links">
                        <button type="button" class="lnk" :disabled="busy || left > 0" @click="send(true)" x-text="left > 0 ? 'Send a new code in ' + left + 's' : 'Send a new code'">Send a new code</button>
                        <button type="button" class="lnk" @click="other()">Use a different email</button>
                    </div>
                </div>
            </template>
            <div class="tear"></div>
            <p class="hint"><a class="lnk" href="{{ url('/login') }}">Back to sign in</a></p>
        </form>
    </section>
@endsection
