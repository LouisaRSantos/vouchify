<?php

namespace App\Jobs;

use App\Mail\RequestMail;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Support\ApiLog;
use App\Support\SheetWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails the customer about their request (docs/rules.md, Customer emails). Runs from the scheduler every minute,
 * inline, and is safe to run twice. It reads request_events, so no controller sends mail or spends a query on it:
 *   filed -> received, returned -> returned, rejected -> rejected, code_created -> voucher (code and amount),
 *   email_resent -> voucher again (a person asked for it; allowed for imported requests too, only while the voucher is active),
 *   photo_asked -> photo (the account specialist asked for one; only while the request is still filed).
 * A request from the old sheet is mailed only for what Vouchify did to it (docs/pilot.md): a return (file it again through the
 * form, or that it was a duplicate), a disapproval, the voucher made here, and a resend. The sheet copy writes none of those events.
 * One request_emails row per event (unique event_id) means an event is mailed once. A failure keeps the error and is
 * tried again after RETRY_MINUTES, and after MAX_ATTEMPTS every LATER_MINUTES until the event is RETRY_DAYS old, so an outage
 * loses no mail (QA-17). An event never tried is not mailed once it is WINDOW_DAYS old (old data).
 * Voucher mails go first, then what was never tried, then the oldest. A mail that came too late to be true is not sent: a returned
 * or rejected request that has moved on, a voucher already used.
 * At most PER_HOUR an hour: the hosting refuses mail above 250 (docs/rules.md), and password codes and invites need room too.
 *
 * Queries, per run: 1 to find the work (none = nothing else), 1 to count the last hour; then per mail 1 request_emails write,
 * 1 `emailed` event, and for the voucher mail 1 vouchers update.
 */
class SendRequestEmails
{
    public const PER_RUN = 10;

    public const PER_HOUR = 200;

    public const MAX_ATTEMPTS = 5;

    public const RETRY_MINUTES = 15;

    public const LATER_MINUTES = 60;

    public const WINDOW_DAYS = 2;

    public const RETRY_DAYS = 7;

    /** event action => email kind */
    private const KINDS = ['filed' => 'received', 'returned' => 'returned', 'rejected' => 'rejected', 'code_created' => 'voucher', 'email_resent' => 'voucher', 'photo_asked' => 'photo'];

    public function handle(): void
    {
        $now = now();

        $work = DB::table('request_events as e')
            ->join('voucher_requests as r', 'r.id', '=', 'e.request_id')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('vouchers as v', 'v.request_id', '=', 'r.id')
            ->leftJoin('request_emails as m', 'm.event_id', '=', 'e.id')
            ->whereIn('e.action', array_keys(self::KINDS))
            ->where('e.created_at', '>=', $now->copy()->subDays(self::RETRY_DAYS))
            ->whereNull('r.deleted_at')
            ->where(fn ($q) => $q->where('r.source', '!=', 'import')->orWhereIn('e.action', ['email_resent', 'returned', 'rejected']) // the sheet copy must never mail anyone,
                ->orWhere(fn ($q) => $q->where('e.action', 'code_created')->whereNotNull('r.sheet_state'))) // so a voucher only for one approved here
            ->where(fn ($q) => $q->where('e.action', '!=', 'email_resent')->orWhere('v.status', 'active')) // a used code is not sent again
            ->where(fn ($q) => $q->where('e.action', '!=', 'code_created')->orWhereNull('v.status')->orWhere('v.status', '!=', 'used'))
            ->where(fn ($q) => $q->whereNotIn('e.action', ['returned', 'rejected'])->orWhereColumn('r.stage', 'e.action')) // the action and the stage have the same name
            ->where(fn ($q) => $q->where('e.action', '!=', 'photo_asked')->orWhere('r.stage', 'filed'))
            ->where(fn ($q) => $q->where('e.action', '!=', 'filed')->orWhere(fn ($q) => $q->where('r.source', 'customer')->whereNull('r.ra_no'))) // the RA app started it, not the customer
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereNull('m.id')->where('e.created_at', '>=', $now->copy()->subDays(self::WINDOW_DAYS)))
                ->orWhere(fn ($q) => $q->whereNull('m.sent_at')->where('m.updated_at', '<=', $now->copy()->subMinutes(self::RETRY_MINUTES))
                    ->where(fn ($q) => $q->where('m.attempts', '<', self::MAX_ATTEMPTS)->orWhere('m.updated_at', '<=', $now->copy()->subMinutes(self::LATER_MINUTES)))))
            ->orderByRaw("case when e.action in ('code_created', 'email_resent') then 0 else 1 end")
            ->orderByRaw('case when m.id is null then 0 else 1 end')
            ->orderBy('e.id')
            ->limit(self::PER_RUN)
            ->get(['e.id as event_id', 'e.request_id', 'e.action', 'e.note', 'r.source', 'r.ticket_no', 'r.dr_no', 'r.pcs_claimed', 'r.issue_type_id',
                'c.email', 'c.name', 'v.id as voucher_id', 'v.code', 'v.amount', 'm.id as mail_id']);

        if ($work->isEmpty()) {
            return;
        }
        $left = self::PER_HOUR - DB::table('request_emails')->where('sent_at', '>', $now->copy()->subHour())->count();

        foreach ($work->take(max(0, $left)) as $row) {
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

        return ['id' => $row->request_id, 'name' => $row->name, 'ticket' => $row->ticket_no, 'dr' => trim($row->dr_no), 'pcs' => $row->pcs_claimed,
            'issue' => $issue, 'note' => (string) $row->note, 'code' => $row->code, 'amount' => $row->amount,
            'old' => $row->source === 'import', 'dup' => $row->source === 'import' && str_starts_with((string) $row->note, SheetWriter::DUPLICATE), 'form' => config('sheets.form_url')];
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
