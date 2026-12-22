<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\QueryBudget;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * The emailed set-password link (slice 21b-1; docs/rules.md, Users). Public, no session needed. The page is a shell; the link
 * is checked by `check` and used by `store`. Only the SHA-256 of the token is stored; a link works once and until
 * `invite_expires_at`. A used, expired, unknown or turned-off link all get the same answer, so nothing about an account leaks.
 * Queries: check 1, set password 3 (find, one guarded update, log), shell 0.
 * Setting a password hashes it (bcrypt, about 300 ms), so `store` may take 600 ms like sign-in (docs/optimization.md).
 */
class InviteController extends Controller
{
    private const SLOW_MS = 600;

    private const MIN_PASSWORD = 8;

    public function check(string $token): JsonResponse
    {
        $found = DB::table('users')->where('invite_token_hash', hash('sha256', $token))
            ->where('invite_expires_at', '>', now())->where('is_active', true)->exists();

        return $found ? response()->json(['ok' => true]) : $this->gone();
    }

    public function store(Request $request, string $token): JsonResponse
    {
        $request->attributes->set(QueryBudget::SLOW_MS_ATTRIBUTE, self::SLOW_MS);

        $data = $request->validate([
            'password' => 'required|string|min:'.self::MIN_PASSWORD.'|max:255|confirmed',
        ], [
            'password.required' => 'Enter a password.',
            'password.min' => 'The password needs at least '.self::MIN_PASSWORD.' characters.',
            'password.confirmed' => 'The two passwords do not match.',
        ]);

        $hash = hash('sha256', $token);
        $user = User::where('invite_token_hash', $hash)->where('invite_expires_at', '>', now())->where('is_active', true)->first();
        if (! $user) {
            return $this->gone();
        }

        $had = $user->password !== null;
        $now = now();

        // the token is part of the update's condition: of two clicks at once, one wins
        $changed = DB::table('users')->where('id', $user->id)->where('invite_token_hash', $hash)->update([
            'password' => Hash::make($data['password']), 'invite_token_hash' => null, 'invite_expires_at' => null,
            'invite_requested_at' => null, 'invite_attempts' => 0, 'last_login_at' => $now, 'updated_at' => $now,
        ]);
        if (! $changed) {
            return $this->gone();
        }

        ActivityLog::record('user.password_set', 'user', $user->id, $user, ['had_password' => $had], $request->ip());

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['redirect' => route('home')]);
    }

    private function gone(): JsonResponse
    {
        return response()->json(['message' => 'This link has expired or was already used. Ask an admin for a new one.'], 410);
    }
}
