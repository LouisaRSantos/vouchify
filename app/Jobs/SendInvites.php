<?php

namespace App\Jobs;

use App\Mail\InviteMail;
use App\Support\ApiLog;
use App\Support\SettingRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Mails the set-password link to people an admin invited or sent a reset link (slice 21b; docs/rules.md, Users).
 * Runs from the scheduler every minute, inline, and is safe to run twice. The request only sets `invite_requested_at`, so no
 * controller sends mail. Per person: a random token is made now, only its SHA-256 is stored, the link lasts `invite_valid_days`
 * from this moment. A failure moves `invite_requested_at` forward RETRY_MINUTES (a retry makes a new token), and after
 * MAX_ATTEMPTS the request is dropped and `user.invite_failed` is logged. The old password keeps working until a new one is set.
 *
 * Queries, per run: 1 to find the work (none = nothing else; the setting is cached); then per mail 1 update and 1 log.
 */
class SendInvites
{
    public const PER_RUN = 10;

    public const MAX_ATTEMPTS = 5;

    public const RETRY_MINUTES = 15;

    public function handle(): void
    {
        $now = now();

        $work = DB::table('users')
            ->join('roles', 'roles.id', '=', 'users.role_id')
            ->whereNotNull('users.invite_requested_at')
            ->where('users.invite_requested_at', '<=', $now)
            ->where('users.is_active', true)
            ->orderBy('users.invite_requested_at')
            ->limit(self::PER_RUN)
            ->get(['users.id', 'users.name', 'users.email', 'users.invite_attempts', 'roles.name as role', DB::raw('(users.password is not null) as has_password')]);

        if ($work->isEmpty()) {
            return;
        }

        $days = (int) SettingRules::all()['invite_valid_days'];
        $google = (bool) config('services.google.client_id');

        foreach ($work as $u) {
            $token = bin2hex(random_bytes(32));
            $expires = $now->copy()->addDays($days);

            try {
                ApiLog::run('email', 'Send invite email', 'SMTP · invite', ['to' => $u->email, 'kind' => 'invite'], fn () => Mail::to($u->email)->send(new InviteMail($u->name, $u->role, $this->link($token), $expires->format('F j, Y, g:i A'), (bool) $u->has_password, $google)), fn () => ['accepted' => true]);
            } catch (Throwable $e) {
                $this->failed($u, $e, $now);

                continue;
            }

            // ponytail: mail sent, then the stamp. If the stamp fails the next run mails again with a new token; the old link then stops working.
            DB::table('users')->where('id', $u->id)->update([
                'invite_token_hash' => hash('sha256', $token), 'invite_expires_at' => $expires,
                'invite_requested_at' => null, 'invite_attempts' => 0, 'updated_at' => $now,
            ]);
            $this->log($u->id, 'user.invite_sent', ['expires_at' => $expires->toDateTimeString(), 'days' => $days], $now);
        }
    }

    private function link(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/invite/'.$token;
    }

    private function failed(object $u, Throwable $e, Carbon $now): void
    {
        $attempts = $u->invite_attempts + 1;
        // keep the cause, never connection details or credentials
        $error = class_basename($e).': '.mb_substr(preg_replace('/\s*\(Connection:.*$/s', '', $e->getMessage()), 0, 300);
        $giveUp = $attempts >= self::MAX_ATTEMPTS;

        DB::table('users')->where('id', $u->id)->update([
            'invite_requested_at' => $giveUp ? null : $now->copy()->addMinutes(self::RETRY_MINUTES),
            'invite_attempts' => $giveUp ? 0 : $attempts, 'updated_at' => $now,
        ]);
        if ($giveUp) {
            $this->log($u->id, 'user.invite_failed', ['error' => $error, 'attempts' => $attempts], $now);
        }
    }

    /** @param array<string, mixed> $meta never the token or the link */
    private function log(int $id, string $action, array $meta, Carbon $now): void
    {
        DB::table('activity_logs')->insert([
            'actor_type' => 'system', 'actor_id' => null, 'action' => $action, 'subject_type' => 'user', 'subject_id' => $id,
            'meta' => json_encode($meta), 'ip' => null, 'created_at' => $now,
        ]);
    }
}
