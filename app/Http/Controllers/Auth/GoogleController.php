<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\QueryBudget;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

/**
 * Continue with Google, for staff and customers. Google proves who the person is; it never creates an account. Staff first; a customer
 * only when no active staff member matched, and only once Shopify gave them an ID (slice 30a).
 * Queries: redirect 0, callback 3 (find user, last_login_at, log; a customer: find user, find customer, log), refused 3, cancelled 0. See docs/optimization.md.
 * Errors go back to /login?e=<code>; app.js turns the code into text, so the Blade page carries no data.
 * "Keep me signed in" comes as /auth/google?remember=1 and waits in the session until the callback; it adds no query.
 */
class GoogleController extends Controller
{
    /** The callback makes two calls to Google, which is outside our control (user's OK, 2026-12-21). */
    private const SLOW_MS = 1500;

    public function redirect(Request $request): RedirectResponse
    {
        if (! config('services.google.client_id')) {
            return redirect()->route('login', ['e' => 'google_off']);
        }
        $request->session()->put('google_remember', $request->boolean('remember'));

        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        $request->attributes->set(QueryBudget::SLOW_MS_ATTRIBUTE, self::SLOW_MS);
        $remember = (bool) $request->session()->pull('google_remember', false);

        if ($request->filled('error')) {
            return redirect()->route('login', ['e' => 'google_cancelled']);
        }

        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable) {
            return redirect()->route('login', ['e' => 'google_failed']);
        }

        $email = Str::lower((string) $google->getEmail());
        // plain letters only: MySQL would match an accented look-alike to somebody else's account (QA-29)
        $verified = filter_var($google->user['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN) && Str::isAscii($email);

        // Only an existing, active staff member whose email Google has verified. Nobody is created here.
        $user = $verified && $email !== ''
            ? User::where('email', $email)->where('is_active', true)->first()
            : null;

        if (! $user && $verified && $email !== '') {
            $customer = Customer::where('email', $email)->where('is_active', true)->whereNotNull('shopify_customer_id')->first();
            if ($customer) {
                $set = ['last_login_at' => now()];
                if ($remember && ! $customer->getRememberToken()) {
                    // set here, so login() does not save it in a query of its own; it is saved with last_login_at
                    $set['remember_token'] = Str::random(60);
                    $customer->setRememberToken($set['remember_token']);
                }
                Auth::guard('customer')->login($customer, $remember);
                $request->session()->regenerate();
                defer(fn () => DB::table('customers')->where('id', $customer->id)->update($set)); // after the response
                ActivityLog::record('login', 'customer', $customer->id, $customer, ['provider' => 'google'], $request->ip());

                return redirect(route('home').'#in');
            }
        }

        if (! $user) {
            ActivityLog::record('login.failed', 'guest', meta: ['provider' => 'google', 'email' => $email], ip: $request->ip());

            return redirect()->route('login', ['e' => 'google_denied']);
        }

        if ($remember && ! $user->getRememberToken()) {
            $user->setRememberToken(Str::random(60)); // saved with last_login_at below, not in a query of its own
        }
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now()])->save();
        ActivityLog::record('login', 'user', $user->id, $user, ['provider' => 'google'], $request->ip());

        // #in makes the orange flood slide away, as after a password sign-in (layouts/guest)
        return redirect(route('home').'#in');
    }
}
