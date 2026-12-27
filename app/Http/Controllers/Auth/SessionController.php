<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\QueryBudget;
use App\Models\ActivityLog;
use App\Models\Customer;
use Illuminate\Auth\Events\Validated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Staff and customer sign-in and sign-out, one form for both (slice 30a). Staff are tried first; a customer is tried only when no
 * active staff member matched, and only once Shopify gave them an ID. Queries: staff sign-in 3 (find user, last_login_at, log),
 * customer sign-in 3 (find user, find customer, log; last_login_at is written after the response), wrong password 3,
 * throttled 0, sign-out 2 (auth, log). See docs/optimization.md.
 * "Keep me signed in" adds no query: a first remember token is written with the row's last_login_at update.
 */
class SessionController extends Controller
{
    private const MAX_TRIES = 5; // failed tries a minute for one email from one IP

    private const MAX_TRIES_IP = 20; // failed tries from one IP, whatever the emails, in IP_WINDOW seconds (user's decision, 2026-12-24)

    private const IP_WINDOW = 600;

    private const SLOW_MS = 600;

    public function store(Request $request): JsonResponse
    {
        // bcrypt (cost 12) alone takes ~300 ms: sign-in is allowed 600 ms (user's decision, 2026-12-21)
        $request->attributes->set(QueryBudget::SLOW_MS_ATTRIBUTE, self::SLOW_MS);

        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'ascii', 'max:190'], // ascii: MySQL matches accented look-alikes (QA-29)
            'password' => ['required', 'string', 'max:255'],
            'remember' => ['sometimes', 'boolean'],
        ], ['email.ascii' => 'Enter a valid email.']);
        $remember = $request->boolean('remember');
        unset($data['remember']);

        $key = Str::lower($data['email']).'|'.$request->ip();
        // ponytail: the whole address. Over IPv6 one person can switch addresses inside their /64: count the /64 if the site is ever served on IPv6
        $ipKey = 'login-ip:'.$request->ip();
        foreach ([$ipKey => self::MAX_TRIES_IP, $key => self::MAX_TRIES] as $k => $max) {
            if (RateLimiter::tooManyAttempts($k, $max)) {
                $wait = RateLimiter::availableIn($k);
                $wait = $wait > 60 ? ceil($wait / 60).' minutes' : "{$wait} seconds";

                return response()->json(['message' => "Too many tries. Wait {$wait}."], 429);
            }
        }
        // counted before the slow password check, so tries sent at the same moment cannot all slip under the limit; a sign-in takes it back
        RateLimiter::hit($key, 60);
        RateLimiter::hit($ipKey, self::IP_WINDOW);

        // inactive staff get the same answer as a wrong password; so do customers with no Shopify ID or no password yet
        $credentials = [...$data, 'is_active' => true];
        if ($remember) {
            // Without this, login() would save a first remember token in a query of its own (a 4th). Set in memory here, it is
            // saved below with last_login_at. Validated fires only for a right password, before login().
            Event::listen(Validated::class, fn (Validated $e) => $e->user->getRememberToken() || $e->user->setRememberToken(Str::random(60)));
        }
        $staff = Auth::guard('web')->attempt($credentials, $remember);
        $customer = ! $staff && Auth::guard('customer')->attempt([...$credentials, fn ($q) => $q->whereNotNull('shopify_customer_id')], $remember);

        if (! $staff && ! $customer) {
            // an email with no account or no password had nothing to check: spend the same time, or the answer shows who has one (QA-08)
            if (! Auth::guard('web')->getLastAttempted()?->getAuthPassword() && ! Auth::guard('customer')->getLastAttempted()?->getAuthPassword()) {
                Hash::make('x');
            }
            ActivityLog::record('login.failed', 'guest', meta: ['email' => Str::lower($data['email'])], ip: $request->ip());

            return response()->json(['message' => 'Email or password is wrong.'], 422);
        }

        RateLimiter::clear($key);
        RateLimiter::decrement($ipKey, self::IP_WINDOW); // only this try: clearing it would let anyone with one account start over
        $request->session()->regenerate();

        if ($customer) {
            $who = Auth::guard('customer')->user();
            // after the response, so the request stays at 3 queries; a new remember token goes with it
            $set = ['last_login_at' => now()] + ($who->isDirty('remember_token') ? ['remember_token' => $who->getRememberToken()] : []);
            defer(fn () => DB::table('customers')->where('id', $who->id)->update($set));
            ActivityLog::record('login', 'customer', $who->id, $who, ip: $request->ip());

            return response()->json(['redirect' => route('home')]);
        }

        $user = $request->user();
        $user->forceFill(['last_login_at' => now()])->save(); // also saves a new remember token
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
