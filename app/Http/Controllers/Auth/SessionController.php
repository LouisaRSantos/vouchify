<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\QueryBudget;
use App\Models\ActivityLog;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Staff and customer sign-in and sign-out, one form for both (slice 30a). Staff are tried first; a customer is tried only when no
 * active staff member matched, and only once Shopify gave them an ID. Queries: staff sign-in 3 (find user, last_login_at, log),
 * customer sign-in 3 (find user, find customer, log; last_login_at is written after the response), wrong password 3,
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
            'email' => ['required', 'string', 'email', 'ascii', 'max:190'], // ascii: MySQL matches accented look-alikes (QA-29)
            'password' => ['required', 'string', 'max:255'],
        ], ['email.ascii' => 'Enter a valid email.']);

        $key = Str::lower($data['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::MAX_TRIES)) {
            $wait = RateLimiter::availableIn($key);

            return response()->json(['message' => "Too many tries. Wait {$wait} seconds."], 429);
        }

        // inactive staff get the same answer as a wrong password; so do customers with no Shopify ID or no password yet
        $credentials = [...$data, 'is_active' => true];
        $staff = Auth::guard('web')->attempt($credentials);
        $customer = ! $staff && Auth::guard('customer')->attempt([...$credentials, fn ($q) => $q->whereNotNull('shopify_customer_id')]);

        if (! $staff && ! $customer) {
            RateLimiter::hit($key, 60);
            ActivityLog::record('login.failed', 'guest', meta: ['email' => Str::lower($data['email'])], ip: $request->ip());

            return response()->json(['message' => 'Email or password is wrong.'], 422);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        if ($customer) {
            $who = Auth::guard('customer')->user();
            // after the response, so the request stays at 3 queries
            defer(fn () => DB::table('customers')->where('id', $who->id)->update(['last_login_at' => now()]));
            ActivityLog::record('login', 'customer', $who->id, $who, ip: $request->ip());

            return response()->json(['redirect' => route('home')]);
        }

        $user = $request->user();
        $user->forceFill(['last_login_at' => now()])->save();
        ActivityLog::record('login', 'user', $user->id, $user, ip: $request->ip());

        return response()->json(['redirect' => route('home')]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $who = $request->user();
        $guard = $who instanceof Customer ? 'customer' : 'web';
        ActivityLog::record('logout', $guard === 'customer' ? 'customer' : 'user', $who->id, $who, ip: $request->ip());

        // logoutCurrentDevice, not logout: logout() would spend a query cycling the remember token
        Auth::guard($guard)->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
