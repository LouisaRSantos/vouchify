<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\QueryBudget;
use App\Mail\PasswordCodeMail;
use App\Support\SettingRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Forgot password (slice 21c-1; docs/rules.md, Users): an emailed 6-digit code. Public, staff only, nobody is created.
 * The code lives on the user row (`reset_code_hash`, an HMAC of email and code), so one guarded UPDATE checks and spends it.
 * The answer to "send a code" is the same for a known, an unknown and a turned-off email, and the limits count every email,
 * so nothing shows whether an account exists. The mail goes out after the response (`defer`), never inside the request.
 * Plain letters only (`ascii`): MySQL finds an account by an accented look-alike of its email, and the code goes to the address typed (QA-29).
 * Limits are settings: reset_code_minutes, reset_code_tries, reset_resend_seconds, reset_codes_per_hour. A reset does not sign anyone in.
 * Queries (each +1 when the settings cache is cold): send 2 (update, log; unknown email 1), reset 2 (guarded update, log), wrong code 2.
 * The reset hashes the new password even for a wrong code, so time does not tell right from wrong: 600 ms like sign-in (docs/optimization.md).
 */
class ForgotPasswordController extends Controller
{
    private const SLOW_MS = 600;

    private const MIN_PASSWORD = 8;

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email|ascii|max:190'], ['email.required' => 'Enter your email.', 'email.email' => 'Enter a valid email.', 'email.ascii' => 'Enter a valid email.']);
        $email = Str::lower(trim($data['email']));
        $s = SettingRules::all();
        $answer = response()->json(['ok' => true, 'wait' => (int) $s['reset_resend_seconds'], 'minutes' => (int) $s['reset_code_minutes']]);

        // per email, in the file cache (no query). An unknown email is counted too, and the answer is the same when a limit stops the mail.
        $key = sha1($email);
        $wait = (int) $s['reset_resend_seconds'];
        if (RateLimiter::tooManyAttempts("forgot-hour:{$key}", (int) $s['reset_codes_per_hour']) || ($wait > 0 && RateLimiter::tooManyAttempts("forgot-wait:{$key}", 1))) {
            return $answer;
        }
        RateLimiter::hit("forgot-hour:{$key}", 3600);
        if ($wait > 0) {
            RateLimiter::hit("forgot-wait:{$key}", $wait);
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        // the update says whether this is an active account: no read first
        $found = DB::table('users')->where('email', $email)->where('is_active', true)
            ->update(['reset_code_hash' => $this->hash($email, $code), 'reset_code_at' => now(), 'reset_attempts' => 0]);

        if ($found) {
            $this->log($email, 'password.code_requested', $request->ip());
            $minutes = (int) $s['reset_code_minutes'];
            defer(function () use ($email, $code, $minutes) {
                try {
                    Mail::to($email)->send(new PasswordCodeMail($code, $minutes));
                } catch (Throwable $e) {
                    // keep the cause, never the code or connection details
                    $this->log($email, 'password.code_failed', null, ['error' => class_basename($e).': '.mb_substr(preg_replace('/\s*\(Connection:.*$/s', '', $e->getMessage()), 0, 300)]);
                }
            }, 'forgot-mail');
        }

        return $answer;
    }

    public function reset(Request $request): JsonResponse
    {
        $request->attributes->set(QueryBudget::SLOW_MS_ATTRIBUTE, self::SLOW_MS);

        $data = $request->validate([
            'email' => 'required|email|ascii|max:190',
            'code' => 'required|digits:6',
            'password' => 'required|string|min:'.self::MIN_PASSWORD.'|max:255|confirmed',
        ], [
            'email.required' => 'Enter your email.', 'email.email' => 'Enter a valid email.', 'email.ascii' => 'Enter a valid email.',
            'code.required' => 'Enter the 6-digit code.', 'code.digits' => 'The code has 6 digits.',
            'password.required' => 'Enter a password.', 'password.min' => 'The password needs at least '.self::MIN_PASSWORD.' characters.',
            'password.confirmed' => 'The two passwords do not match.',
        ]);
        $email = Str::lower(trim($data['email']));
        $s = SettingRules::all();
        $tries = (int) $s['reset_code_tries'];

        $password = Hash::make($data['password']); // always, so a wrong code costs the same time as a right one
        $now = now();

        $done = DB::table('users')->where('email', $email)->where('is_active', true)
            ->where('reset_code_hash', $this->hash($email, $data['code']))
            ->where('reset_code_at', '>', $now->copy()->subMinutes((int) $s['reset_code_minutes']))
            ->where('reset_attempts', '<', $tries)
            ->update([
                'password' => $password, 'remember_token' => null, 'reset_code_hash' => null, 'reset_code_at' => null, 'reset_attempts' => 0,
                // a pending invite link is no longer needed
                'invite_token_hash' => null, 'invite_expires_at' => null, 'invite_requested_at' => null, 'invite_attempts' => 0,
                'updated_at' => $now,
            ]);

        if (! $done) {
            DB::table('users')->where('email', $email)->whereNotNull('reset_code_hash')->where('reset_attempts', '<', $tries)->increment('reset_attempts');

            return response()->json(['message' => 'That code is wrong or has expired. Check it, or ask for a new one.'], 422);
        }

        $this->log($email, 'password.reset', $request->ip());

        // not signed in: back to the sign-in page (app.js shows the message for ?e=password_changed)
        return response()->json(['redirect' => url('/login?e=password_changed')]);
    }

    private function hash(string $email, string $code): string
    {
        return hash_hmac('sha256', $email.'|'.$code, (string) config('app.key'));
    }

    /** One row from the user's own record (1 query, no read first); nothing is written when there is no such email. @param array<string, mixed>|null $meta never the code */
    private function log(string $email, string $action, ?string $ip, ?array $meta = null): void
    {
        DB::insert(
            "insert into activity_logs (actor_type, actor_id, action, subject_type, subject_id, meta, ip, created_at) select 'guest', null, ?, 'user', id, ?, ?, ? from users where email = ?",
            [$action, $meta ? json_encode($meta) : null, $ip, now(), $email],
        );
    }
}
