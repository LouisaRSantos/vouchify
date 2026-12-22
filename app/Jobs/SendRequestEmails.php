<?php

namespace App\Jobs;

use App\Mail\RequestMail;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Support\ApiLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails the customer about their request (docs/rules.md, Customer emails). Runs from the scheduler every minute,
 * inline, and is safe to run twice. It reads request_events, so no controller sends mail or spends a query on it:
 *   filed -> received, returned -> returned, rejected -> rejected, code_created -> voucher (code and amount),
 *   email_resent -> voucher again (a person asked for it; allowed for imported requests too, only while the voucher is active).
 * One request_emails row per event (unique event_id) means an event is mailed once. A failure keeps the error and is
 * tried again after RETRY_MINUTES, up to MAX_ATTEMPTS. Events older than WINDOW_DAYS are never mailed (old data).
 *
 * Queries, per run: 1 to find the work (none = nothing else); then per mail 1 request_emails write, 1 `emailed` event,
 * and for the voucher mail 1 vouchers update.
 */
class SendRequestEmails
{
    public const PER_RUN = 10;

    public const MAX_ATTEMPTS = 5;

    public const RETRY_MINUTES = 15;

    public const WINDOW_DAYS = 2;

    /** event action => email kind */
    private const KINDS = ['filed' => 'received', 'returned' => 'returned', 'rejected' => 'rejected', 'code_created' => 'voucher', 'email_resent' => 'voucher'];

    public function handle(): void
    {
        $now = now();

        $work = DB::table('request_events as e')
            ->join('voucher_requests as r', 'r.id', '=', 'e.request_id')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('vouchers as v', 'v.request_id', '=', 'r.id')
            ->leftJoin('request_emails as m', 'm.event_id', '=', 'e.id')
            ->whereIn('e.action', array_keys(self::KINDS))
            ->where('e.created_at', '>=', $now->copy()->subDays(self::WINDOW_DAYS))
            ->whereNull('r.deleted_at')
            ->where(fn ($q) => $q->where('r.source', '!=', 'import')->orWhere('e.action', 'email_resent')) // the sheet import must never mail anyone, but a person's Resend is asked for
            ->where(fn ($q) => $q->where('e.action', '!=', 'email_resent')->orWhere('v.status', 'active')) // a used code is not sent again
            ->where(fn ($q) => $q->where('e.action', '!=', 'filed')->orWhere('r.source', 'customer')) // an RA request was not filed by the customer
            ->where(fn ($q) => $q->whereNull('m.id')
                ->orWhere(fn ($q) => $q->whereNull('m.sent_at')
                    ->where('m.attempts', '<', self::MAX_ATTEMPTS)
                    ->where('m.updated_at', '<=', $now->copy()->subMinutes(self::RETRY_MINUTES))))
            ->orderBy('e.id')
            ->limit(self::PER_RUN)
            ->get(['e.id as event_id', 'e.request_id', 'e.action', 'e.note', 'r.ticket_no', 'r.dr_no', 'r.pcs_claimed', 'r.issue_type_id',
                'c.email', 'c.name', 'v.id as voucher_id', 'v.code', 'v.amount', 'm.id as mail_id']);

        foreach ($work as $row) {
            $kind = self::KINDS[$row->action];
            try {
                if ($kind === 'voucher' && ($row->code === null || $row->amount === null)) {
                    throw new \RuntimeException('The voucher has no code yet.');
                }
                ApiLog::run('email', "Send {$kind} email", "SMTP · {$kind}", ['to' => $row->email, 'kind' => $kind], fn () => Mail::to($row->email)->send(new RequestMail($kind, $this->data($row))), fn () => ['accepted' => true], $row->request_id);
            } catch (Throwable $e) {
                $this->failed($row, $e, $now);

                continue;
            }

            // ponytail: mail sent, then the stamp. If the stamp fails the next run mails again; accepted, a duplicate beats a lost mail.
            $this->sent($row, $kind, $now);
        }
    }

    /** @return array<string, mixed> */
    private function data(object $row): array
    {
        $issue = collect(IssueType::cached())->firstWhere('id', $row->issue_type_id)['name'] ?? '';

        return ['name' => $row->name, 'ticket' => $row->ticket_no, 'dr' => trim($row->dr_no), 'pcs' => $row->pcs_claimed,
            'issue' => $issue, 'note' => (string) $row->note, 'code' => $row->code, 'amount' => $row->amount];
    }

    private function sent(object $row, string $kind, $now): void
    {
        $row->mail_id
            ? DB::table('request_emails')->where('id', $row->mail_id)->update(['sent_at' => $now, 'error' => null, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => $now])
            : DB::table('request_emails')->insert(['event_id' => $row->event_id, 'attempts' => 1, 'sent_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

        if ($kind === 'voucher') {
            DB::table('vouchers')->where('id', $row->voucher_id)->update(['emailed_at' => $now, 'updated_at' => $now]);
        }
        RequestEvent::record($row->request_id, 'emailed', 'system', null, null, null, "Emailed the {$kind} message to {$row->email}.",
            ['event_id' => $row->event_id, 'kind' => $kind]);
    }

    private function failed(object $row, Throwable $e, $now): void
    {
        // Keep the cause, never connection details or credentials.
        $error = class_basename($e).': '.mb_substr(preg_replace('/\s*\(Connection:.*$/s', '', $e->getMessage()), 0, 300);

        $row->mail_id
            ? DB::table('request_emails')->where('id', $row->mail_id)->update(['error' => $error, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => $now])
            : DB::table('request_emails')->insert(['event_id' => $row->event_id, 'attempts' => 1, 'error' => $error, 'created_at' => $now, 'updated_at' => $now]);
    }
}
