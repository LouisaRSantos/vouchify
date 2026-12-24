@extends('layouts.guest')

@php
    $panel = $panel ?? 'login';
    $titles = ['login' => 'Sign in', 'forgot' => 'Forgot password', 'welcome' => 'Set up your account'];
@endphp
@section('title', $titles[$panel].' · Vouchify')

@section('content')
    {{-- The page and the form work on their own. The 3D egg is added by eggLoader; the flat egg is its fallback (docs/design.md).
         No data here. The card holds Sign in, Forgot password and Set up your account; /login, /forgot and /welcome open it
         on one of them, and the links slide between them without a reload (card in app.js). --}}
    <section id="login" aria-label="Sign in"
             x-data="eggLoader('{{ asset('vendor/three-r128/three.min.js') }}')" :class="{ ready, flat }">
        <canvas id="gl" x-ref="gl" aria-hidden="true"></canvas>
        <svg id="eggflat" viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>
        <div class="say">
            <b><svg viewBox="0 0 100 100" aria-hidden="true"><use href="#mark"/></svg>Vouchify</b>
            <span>Broken or missing eggs in your delivery? Turn them into a voucher.</span>
        </div>
        <div id="stub" class="slide" x-data="card('{{ $panel }}')" @password-changed="go('login', '{{ url('/login') }}')">
            <div class="track" x-ref="track">
                <form class="panel {{ $panel === 'login' ? 'on' : '' }}" :class="{ on: p === 'login' }" :inert="p !== 'login'" data-p="login" data-title="Sign in · Vouchify"
                      method="post" action="{{ url('/login') }}" novalidate x-data="signIn" @submit.prevent="submit($el)">
                    <h2 tabindex="-1">Sign in</h2>
                    @if (config('services.google.client_id'))
                        <a class="gbtn" href="{{ url('/auth/google') }}">
                            <svg viewBox="0 0 48 48" aria-hidden="true"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>
                            Continue with Google
                        </a>
                        <div class="or" aria-hidden="true"><span>or</span></div>
                    @endif
                    <label for="email">Email
                        <input id="email" name="email" type="email" autocomplete="username" required
                               :class="{ bad }" :aria-invalid="bad" @input="bad = false">
                    </label>
                    <label for="password">Password
                        <span class="pw">
                            <input id="password" name="password" :type="show ? 'text' : 'password'" autocomplete="current-password" required
                                   :class="{ bad }" :aria-invalid="bad" @input="bad = false">
                            @include('auth.partials.eye')
                        </span>
                    </label>
                    <div class="links">
                        <a class="lnk" href="{{ url('/welcome') }}" @click.prevent="go('welcome', $el.href)">New here? Set up your account</a>
                        <a class="lnk" href="{{ url('/forgot') }}" @click.prevent="go('forgot', $el.href)">Forgot password?</a>
                    </div>
                    <p :class="ok ? 'err ok' : 'err'" role="alert" :hidden="!note" x-text="note" hidden></p>
                    <button class="btn" :disabled="busy" x-text="busy ? 'Signing in…' : 'Sign in'">Sign in</button>
                </form>

                @foreach (['forgot', 'welcome'] as $p)
                    @php $welcome = $p === 'welcome'; @endphp
                    {{-- forgot (app.js) asks POST /api/forgot (or /api/welcome), then POST …/reset. --}}
                    <form class="panel {{ $panel === $p ? 'on' : '' }}" :class="{ on: p === '{{ $p }}' }" :inert="p !== '{{ $p }}'" data-p="{{ $p }}" data-title="{{ $titles[$p] }} · Vouchify"
                          novalidate x-data="{{ $welcome ? "forgot('/api/welcome')" : 'forgot' }}" @submit.prevent="step === 'email' ? send() : reset($el)">
                        <div class="head">
                            <a class="back" href="{{ url('/login') }}" @click.prevent="go('login', $el.href)">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>Sign in
                            </a>
                            <span class="step" x-text="step === 'email' ? 'Step 1 of 2' : 'Step 2 of 2'">Step 1 of 2</span>
                        </div>
                        <div class="ttl">
                            <span class="badge" aria-hidden="true">
                                @if ($welcome)
                                    <svg viewBox="0 0 100 100"><use href="#mark"/></svg>
                                @else
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="7.5" cy="15.5" r="4.5"/><path d="M10.7 12.3 21 2M16 7l3 3M18.5 4.5l2 2"/></svg>
                                @endif
                            </span>
                            <div>
                                <h2 tabindex="-1">{{ $titles[$p] }}</h2>
                                @if ($welcome)
                                    <small class="tag">For Shopify customers</small>
                                @endif
                            </div>
                        </div>
                        <template x-if="step === 'email'">
                            <div class="fgrid">
                                <p class="hint">{{ $welcome ? 'Enter the email on your Shopify account and we will send you a 6-digit code to set your password.' : 'Enter your email and we will send you a 6-digit code.' }}</p>
                                <label for="{{ $p }}-email">Email
                                    <input id="{{ $p }}-email" name="email" type="email" autocomplete="username" required x-model="email"
                                           :class="{ bad }" :aria-invalid="bad" @input="bad = false">
                                </label>
                                <p class="err" role="alert" :hidden="!note" x-text="note" hidden></p>
                                <button class="btn" :disabled="busy" x-text="busy ? 'Sending…' : 'Send code'">Send code</button>
                            </div>
                        </template>
                        <template x-if="step === 'code'">
                            <div class="fgrid">
                                <p class="sent">
                                    <span>{{ $welcome ? 'If that email is registered, we sent a code to' : 'If that email has an account, we sent a code to' }}
                                        <b x-text="masked"></b>. It expires in <span x-text="minutes"></span> minutes.</span>
                                    <button type="button" class="lnk" @click="other()">Change</button>
                                </p>
                                <label for="{{ $p }}-code">Code
                                    <span class="otp" :class="{ bad }">
                                        <input id="{{ $p }}-code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required
                                               x-model="code" @input="bad = false; code = code.replace(/\D/g, '')" :aria-invalid="bad">
                                        <template x-for="i in 6" :key="i"><i :class="{ at: code.length === i - 1 || (i === 6 && code.length === 6) }" x-text="code[i - 1] ?? ''"></i></template>
                                    </span>
                                </label>
                                <label for="{{ $p }}-password">New password
                                    <span class="pw">
                                        <input id="{{ $p }}-password" name="password" :type="show ? 'text' : 'password'" autocomplete="new-password" minlength="8" required
                                               x-model="pw" :class="{ bad }" :aria-invalid="bad" @input="bad = false">
                                        @include('auth.partials.eye')
                                    </span>
                                </label>
                                <label for="{{ $p }}-confirm">Confirm password
                                    <input id="{{ $p }}-confirm" name="confirm" :type="show ? 'text' : 'password'" autocomplete="new-password" required
                                           x-model="pw2" :class="{ bad }" :aria-invalid="bad" @input="bad = false">
                                </label>
                                <ul class="checks">
                                    <li :class="{ yes: pw.length >= 8 }">8+ characters</li>
                                    <li :class="{ yes: pw.length > 0 && pw === pw2 }">Passwords match</li>
                                </ul>
                                <p class="err" role="alert" :hidden="!note" x-text="note" hidden></p>
                                <button class="btn" :disabled="busy" x-text="busy ? 'Saving…' : 'Set new password'">Set new password</button>
                                <button type="button" class="lnk again" :disabled="busy || left > 0" @click="send(true)" x-text="left > 0 ? 'Send a new code in ' + left + 's' : 'Send a new code'">Send a new code</button>
                            </div>
                        </template>
                    </form>
                @endforeach
            </div>
            <div class="foot">
                <div class="tear"></div>
                <div class="links">
                    <p class="hint">Trouble signing in? Ask your admin.</p>
                    <a class="lnk" href="{{ route('privacy') }}">Privacy policy</a>
                </div>
            </div>
        </div>
    </section>
@endsection
