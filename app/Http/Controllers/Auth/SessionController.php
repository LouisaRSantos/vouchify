<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\QueryBudget;
use App\Models\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Staff sign-in and sign-out. Queries: sign-in 3 (find user, last_login_at, log), wrong password 2,
 * throttled 0, sign-out 2 (auth, log). See docs/optimization.md.
 */
class SessionController extends Controller
{
    private const MAX_TRIES = 5;

    private const SLOW_MS = 600;

    public function store(Request $request): JsonResponse
    {
        // bcrypt (cost 12) alone takes ~300 ms: sign-in is allowed 600 ms (user's decision, 2026-12-21)
        $request->attributes->set(QueryBudget::SLOW_MS_ATTRIBUTE, self::SLOW_MS);

        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:190'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $key = Str::lower($data['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::MAX_TRIES)) {
            $wait = RateLimiter::availableIn($key);

            return response()->json(['message' => "Too many tries. Wait {$wait} seconds."], 429);
        }

        // inactive staff get the same answer as a wrong password
        if (! Auth::attempt([...$data, 'is_active' => true])) {
            RateLimiter::hit($key, 60);
            ActivityLog::record('login.failed', 'guest', meta: ['email' => Str::lower($data['email'])], ip: $request->ip());

            return response()->json(['message' => 'Email or password is wrong.'], 422);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        $user = $request->user();
        $user->forceFill(['last_login_at' => now()])->save();
        ActivityLog::record('login', 'user', $user->id, $user, ip: $request->ip());

        return response()->json(['redirect' => route('home')]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        ActivityLog::record('logout', 'user', $request->user()->id, $request->user(), ip: $request->ip());

        // logoutCurrentDevice, not logout: logout() would spend a query cycling the remember token
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
