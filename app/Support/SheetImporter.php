<?php

namespace App\Support;

use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\SyncRun;
use App\Models\VoucherRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

/**
 * Copies the rows of the old Google Sheet into Vouchify as requests with source = import (docs/rules.md, Old data import).
 * Re-runnable: upsert on ticket_no, a row whose hash has not changed is skipped. Reads only from Shopify's side: no
 * Shopify call, no email. Imported requests are never BOS-checked or given a new code (CheckDrInErp and
 * CreateShopifyVoucher skip source = import). The sheet wins over imported requests; Vouchify's own are never touched.
 */
class SheetImporter
{
    /** Columns the old Apps Script rewrites all the time: not part of the change hash. */
    private const VOLATILE = ['sync_status', 'last_sync_check'];

    private const CHUNK = 200;

    /** @var array<string, object> ticket_no => id, row_hash, source, stage, erp_status, sheet_code, sheet_state */
    private array $existing;

    /** @var array<string, int> */
    private array $customers = [];

    /** @var array<string, int> shopify ids already on a customer => customer id */
    private array $shopifyIds = [];

    /** @var array<string, int> */
    private array $staff = [];

    /** @var array<string, int> issue type key => id */
    private array $types = [];

    private int $othersId;

    /** @var array<string, int> request id by code / dr / discount id of existing vouchers: who owns them */
    private array $voucherCodes = [];

    private array $voucherDrs = [];

    private array $voucherDiscounts = [];

    private array $voucherByRequest = [];

    /** @var array<int, true> requests whose voucher here has no Shopify code yet (approved here, pilot) */
    private array $unmade = [];

    private ?array $roles = null;

    private array $counts = [];

    /** @param list<array<string, string>> $rows @return array<string, int> */
    public function import(array $rows): array
    {
        $started = now();

        try {
            $this->load();
            $seen = [];
            foreach (array_chunk($rows, self::CHUNK) as $chunk) {
                DB::transaction(function () use ($chunk, &$seen) {
                    foreach ($chunk as $row) {
                        $this->row($row, $seen);
                    }
                });
            }
        } catch (Throwable $e) {
            SyncRun::create(['type' => 'sheet_import', 'status' => 'failed', 'started_at' => $started, 'finished_at' => now(), 'counts' => $this->counts,
                'error' => class_basename($e).': '.mb_substr($e->getMessage(), 0, 400)]);
            throw $e;
        }

        // A run that changed nothing writes no row: the scheduler comes every 15 minutes.
        if (($this->counts['created'] ?? 0) + ($this->counts['updated'] ?? 0) + ($this->counts['errors'] ?? 0) > 0) {
            SyncRun::create(['type' => 'sheet_import', 'status' => 'done', 'started_at' => $started, 'finished_at' => now(), 'counts' => $this->counts]);
        }

        return $this->counts;
    }

    private function load(): void
    {
        $this->counts = [];
        $this->existing = DB::table('voucher_requests')->get(['id', 'ticket_no', 'row_hash', 'source', 'stage', 'erp_status', 'sheet_code', 'sheet_state', 'sheet_edited'])->keyBy('ticket_no')->all();
        foreach (DB::table('customers')->get(['id', 'email', 'shopify_customer_id']) as $c) {
            $this->customers[strtolower($c->email)] = $c->id;
            if ($c->shopify_customer_id) {
                $this->shopifyIds[$c->shopify_customer_id] = $c->id;
            }
        }
        $this->staff = DB::table('users')->pluck('id', 'email')->mapWithKeys(fn ($id, $e) => [strtolower($e) => $id])->all();
        foreach (IssueType::cached() as $t) {
            $this->types[GoogleSheet::key($t['code'])] = $t['id'];
            $this->types[GoogleSheet::key($t['name'])] = $t['id'];
        }
        $this->othersId = $this->types['others'] ?? array_values($this->types)[0];
        foreach (DB::table('vouchers')->get(['id', 'request_id', 'code', 'dr_no', 'shopify_discount_id']) as $v) {
            $this->voucherCodes[$v->code] = $v->request_id;
            $this->voucherDrs[$v->dr_no] = $v->request_id;
            $v->shopify_discount_id && $this->voucherDiscounts[$v->shopify_discount_id] = $v->request_id;
            $this->voucherByRequest[$v->request_id] = $v->id;
            $v->shopify_discount_id || $this->unmade[$v->request_id] = true;
        }
    }

    private function row(array $r, array &$seen): void
    {
        $ticket = $r['ticket_number'] ?? '';
        $email = strtolower($r['email'] ?? '');
        if ($ticket === '' || strlen($ticket) > 30 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->count('skipped: no ticket or bad email');

            return;
        }
        if (isset($seen[$ticket])) {
            $this->count('skipped: ticket twice in the sheet');

            return;
        }
        $seen[$ticket] = true;

        $old = $this->existing[$ticket] ?? null;
        if ($old && $old->source !== 'import') {
            $this->count('skipped: ticket belongs to a Vouchify request');

            return;
        }
        $hash = self::hash($r);
        if ($old && $old->row_hash === $hash) {
            // ponytail: one update a row, once, for the requests copied before the code was kept. No history: nothing changed.
            if ($old->sheet_code === null && $code = self::code($r)) {
                DB::table('voucher_requests')->where('id', $old->id)->update(['sheet_code' => $code]);
                $this->count('codes kept');
            }
            $this->count('unchanged');

            return;
        }

        try {
            $this->save($r, $ticket, $email, $hash, $old);
        } catch (Throwable $e) {
            $this->count('errors');
            $this->counts['first error'] ??= $ticket.': '.mb_substr($e->getMessage(), 0, 160);
        }
    }

    private function save(array $r, string $ticket, string $email, string $hash, ?object $old): void
    {
        $flags = [];
        $now = now();
        $customerId = $this->customer($email, $r, $flags);
        $as = $this->user($r['account_specialist'] ?? '', 'account_specialist');
        $approver = $this->user($r['approver_email'] ?? '', 'logistics');

        $dr = substr(trim($r['si_number'] ?? ''), 0, 50);
        if (! preg_match('/^[A-Za-z]*DR\d+$/', $dr)) {
            $flags[] = 'no_dr';
        }
        $created = $this->time($r['submission_date'] ?? '', 'UTC') ?? $now; // the form's own clock is GMT; every other time in the sheet is Manila's
        $drDate = $this->date($r['si_date'] ?? '') ?? $created->copy()->startOfDay();
        $amount = $this->money($r['approved_amount'] ?? '');
        $hasCode = ($r['discount_codeid'] ?? '') !== '' && ($r['voucher_code'] ?? '') !== '' && strlen($r['voucher_code']) <= 20;
        $approved = self::approved($r['approval_status'] ?? '');

        $stage = $this->stage($r, $approved);
        // The sheet never takes a request backwards (docs/rules.md, Old data import): a voucher and an approval stay, and
        // only Logistics sending it back puts it at To verify again.
        $vouchered = $old && in_array($old->stage, ['issued', 'used'], true);
        $held = $old && match (true) {
            $vouchered, in_array($old->stage, ['approved', 'covered'], true) => ! $approved,
            $stage === 'filed' => $old->stage !== 'filed' && ! str_contains(strtolower($r['approval_status'] ?? ''), 'return'),
            default => false,
        };
        // Vouchify moved it too and has not written it yet: Vouchify wins, unless the sheet brings an approval Vouchify lacks
        $mine = $old?->sheet_state;
        $sheetWins = $approved && ! $vouchered && ($old?->stage !== 'approved' || $hasCode);
        $held = $held || ($mine === 'due' && ! $sheetWins);
        $said = $stage;
        if ($held || $vouchered) {
            $stage = $old->stage;
        }
        $issue = $this->types[GoogleSheet::key($r['type_of_concern'] ?? '')] ?? null;
        $issue ?? $flags[] = 'issue_type';

        $data = [
            'customer_id' => $customerId,
            'dr_no' => $dr,
            'shopify_order_name' => substr($r['order_reference'] ?? '', 0, 20) ?: null,
            'dr_date' => $drDate->toDateString(),
            'issue_type_id' => $issue ?? $this->othersId,
            'pcs_claimed' => (int) preg_replace('/\D/', '', $r['total_egg_in_pcs'] ?? '') ?: (int) preg_replace('/\D/', '', $r['qty'] ?? ''),
            'amount_computed' => $approved && $amount ? $amount : '0.00',
            'amount_approved' => $approved ? $amount : null,
            'stage' => $stage,
            'account_specialist_id' => $as,
            'endorsed_by' => strtolower($r['checker_status'] ?? '') === 'endorse' ? $as : null,
            'endorsed_at' => strtolower($r['checker_status'] ?? '') === 'endorse' ? $this->time($r['endorsement_date'] ?? '') : null,
            'approved_by' => $approved ? $approver : null,
            'approved_at' => $approved ? $this->time($r['approval_date'] ?? '') : null,
            'remarks' => ($r['rtm_remarks'] ?? '') !== '' ? $r['rtm_remarks'] : (($r['remarks'] ?? '') ?: null),
            'notes' => ($r['concern_details'] ?? '') ?: null,
            'legacy_form_id' => substr($r['google_forms_id'] ?? '', 0, 100) ?: null,
            'row_hash' => $hash,
            'sheet_code' => self::code($r),
            'updated_at' => $now,
        ];

        if ($old) {
            $id = $old->id;
            if ($held) { // the sheet's move is refused, so what came with it is too
                unset($data['stage'], $data['endorsed_by'], $data['endorsed_at'], $data['approved_by'], $data['approved_at'], $data['amount_approved'], $data['remarks']);
            }
            if ($old->sheet_edited) { // the account specialist's edit, not written to the sheet yet
                if ($held) {
                    unset($data['issue_type_id'], $data['shopify_order_name'], $data['dr_date'], $data['pcs_claimed']);
                } else {
                    $data['sheet_edited'] = false;
                }
            }
            if ($vouchered) {
                unset($data['stage']); // the usage sync may move it between the read and this write
            }
            if (in_array($old->stage, ['approved', 'issued', 'used'], true) && ($data['amount_approved'] ?? null) === null) {
                unset($data['amount_approved']); // a blank cell never empties an approved amount
            }
            if ($mine !== null && $held) {
                $data['sheet_state'] = 'due'; // write Vouchify's over it again
            } elseif ($mine !== null && ($sheetWins || $stage !== $old->stage)) {
                $data['sheet_state'] = null; // the old app moved it
            }
            // BOS's figure stays once BOS was asked; the sheet's approved amount only stands in before that
            if ($old->erp_status !== 'pending' || ! ($approved && $amount)) {
                unset($data['amount_computed']);
            }
            DB::table('voucher_requests')->where('id', $id)->update($data);
        } else {
            $id = DB::table('voucher_requests')->insertGetId($data + [
                'ticket_no' => $ticket, 'source' => 'import', 'erp_status' => 'pending', 'created_at' => $created,
            ]);
            $this->existing[$ticket] = (object) ['id' => $id, 'ticket_no' => $ticket, 'row_hash' => $hash, 'source' => 'import', 'stage' => $stage];
        }

        // A voucher only when the old system really made a Shopify code, and only one per code, per DR, per request.
        if ($approved && $hasCode) {
            $this->voucher($id, $customerId, $dr, $r, $amount, $now, $flags);
            if (isset($this->voucherByRequest[$id]) && ! isset($this->unmade[$id]) && $stage === 'approved') {
                $stage = 'issued';
                DB::table('voucher_requests')->where('id', $id)->update(['stage' => 'issued']);
            }
        } elseif ($approved) {
            $flags[] = 'approved_without_code';
        }

        $refused = $held && $said !== $stage;
        if ($refused) {
            $this->count('kept: the sheet disagreed');
        }
        $note = $old ? 'Updated from the old sheet'.($refused ? ' (it says '.VoucherRequest::STAGE_LABELS[$said].'; kept as '.VoucherRequest::STAGE_LABELS[$stage].')' : '') : 'Imported from the old sheet'.($flags ? ' ('.implode(', ', $flags).')' : '');
        RequestEvent::record($id, $old ? 'sheet_updated' : 'imported', 'system', null, $old?->stage, $stage, $note,
            $old ? ['flags' => $flags] : ['flags' => $flags, 'sheet' => $this->leftovers($r)]);

        if (! $old && $photos = self::driveRows($id, $r['images'] ?? '')) {
            DB::table('request_photos')->insert($photos); // slice 12c: the form's photo stays in Drive, linked by its file id
        }

        $this->count($old ? 'updated' : 'created');
        foreach ($flags as $f) {
            $this->count("flag: {$f}");
        }
    }

    /** A row's fingerprint: every cell but the ones the old script rewrites all the time. */
    public static function hash(array $r): string
    {
        return md5(json_encode(array_diff_key($r, array_flip(self::VOLATILE))));
    }

    /** The code the old app put in the row when it was filed; null when blank or too long to be one. */
    private static function code(array $r): ?string
    {
        $code = $r['voucher_code'] ?? '';

        return $code !== '' && strlen($code) <= 20 ? $code : null;
    }

    /** The cell must start with it: "Disapproved" holds the word too. */
    public static function approved(string $status): bool
    {
        return str_starts_with(strtolower(trim($status)), 'approved');
    }

    private function stage(array $r, bool $approved): string
    {
        $checker = strtolower($r['checker_status'] ?? '');
        $approval = strtolower($r['approval_status'] ?? '');
        if ($approved) {
            return 'approved'; // becomes issued below when the old Shopify code is linked
        }

        return match (true) {
            str_contains($approval, 'disapprov') => 'rejected', // Logistics said no in the old app
            str_contains($checker, 'return') => 'returned',
            str_contains($approval, 'return') => 'filed', // sent back by Logistics: it is at the AS again
            $checker === 'endorse' => 'endorsed',
            default => 'filed',
        };
    }

    private function voucher(int $requestId, int $customerId, string $dr, array $r, ?string $amount, Carbon $now, array &$flags): void
    {
        $code = $r['voucher_code'];
        $gid = $r['discount_codeid'];
        $issued = $this->time($r['discount_created_at'] ?? '') ?? $this->time($r['approval_date'] ?? '') ?? $now;

        if ($vid = $this->voucherByRequest[$requestId] ?? null) {
            $set = $amount !== null ? ['amount' => $amount] : []; // never its status, unless it has no code yet:
            if (isset($this->unmade[$requestId]) && ($this->voucherCodes[$code] ?? $requestId) === $requestId && ($this->voucherDiscounts[$gid] ?? $requestId) === $requestId) {
                $set += ['code' => $code, 'shopify_discount_id' => substr($gid, 0, 64), 'status' => 'active', 'issued_at' => $issued, 'error' => null]; // then the old app's is it
                unset($this->unmade[$requestId]);
            }
            if ($set) {
                DB::table('vouchers')->where('id', $vid)->update($set + ['updated_at' => $now]);
            }

            return;
        }
        $taken = ($this->voucherCodes[$code] ?? $requestId) !== $requestId || ($this->voucherDrs[$dr] ?? $requestId) !== $requestId
            || ($this->voucherDiscounts[$gid] ?? $requestId) !== $requestId;
        if ($taken || $dr === '' || $amount === null) {
            $flags[] = 'voucher_not_created';

            return;
        }
        $vid = DB::table('vouchers')->insertGetId([
            'request_id' => $requestId, 'customer_id' => $customerId, 'dr_no' => $dr, 'code' => $code, 'amount' => $amount,
            'shopify_discount_id' => substr($gid, 0, 64), 'status' => 'active', 'issued_at' => $issued, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->voucherCodes[$code] = $this->voucherDrs[$dr] = $this->voucherDiscounts[$gid] = $requestId;
        $this->voucherByRequest[$requestId] = $vid;
        $this->count('vouchers created');
    }

    private function customer(string $email, array $r, array &$flags): int
    {
        if ($id = $this->customers[$email] ?? null) {
            return $id;
        }
        $sid = preg_replace('/\D/', '', $r['customer_id'] ?? '');
        if ($sid !== '' && isset($this->shopifyIds[$sid])) {
            $flags[] = 'shopify_id_taken';
            $sid = '';
        }
        $id = DB::table('customers')->insertGetId([
            'email' => substr($email, 0, 190), 'name' => mb_substr(mb_strtoupper(trim($r['name'] ?? '') ?: $email), 0, 150),
            'shopify_customer_id' => $sid !== '' ? substr($sid, 0, 32) : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->customers[$email] = $id;
        $sid !== '' && $this->shopifyIds[$sid] = $id;
        $this->count('customers created');

        return $id;
    }

    /** The user with this email, created inactive when unknown (activated later in People and roles). */
    private function user(string $email, string $role): ?int
    {
        $email = strtolower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        if ($id = $this->staff[$email] ?? null) {
            return $id;
        }
        $this->roles ??= DB::table('roles')->pluck('id', 'code')->all();
        $id = DB::table('users')->insertGetId([
            'name' => Str::of($email)->before('@')->replace(['.', '_'], ' ')->title()->limit(120, '')->toString(), 'email' => substr($email, 0, 190),
            'password' => Hash::make(Str::random(40)), 'role_id' => $this->roles[$role] ?? null, 'is_active' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->staff[$email] = $id;
        $this->count('users created (inactive)');

        return $id;
    }

    /**
     * Slice 12c: the old form's photos stay in Google Drive. One `request_photos` row per `DocId=<file id>` in the sheet's
     * `images` (path = the Drive file id); the older AppSheet paths have no Drive file and get none.
     *
     * @return list<array<string, mixed>>
     */
    public static function driveRows(int $requestId, string $images): array
    {
        preg_match_all('/DocId=([\w-]+)/', $images, $m);

        return array_map(fn ($file) => [
            'request_id' => $requestId, 'source' => 'drive', 'path' => $file, 'name' => 'Old form photo', 'mime' => 'image/jpeg',
            'uploaded_by' => null, 'created_at' => now(),
        ], array_values(array_unique($m[1])));
    }

    /** The old fields nothing else keeps, so the history loses nothing. */
    private function leftovers(array $r): array
    {
        $keys = ['account_details', 'activation_date', 'priceruleid', 'auto_voucher_apply', 'auto_approved', 'auto_approved_at', 'sync_status',
            'last_sync_check', 'checker_status', 'approval_status', 'approver_email', 'voucher_code', 'rtm_remarks', 'remarks', 'concern_details', 'images', 'unit', 'qty'];

        return array_filter(array_intersect_key($r, array_flip($keys)), fn ($v) => $v !== '');
    }

    private function money(string $v): ?string
    {
        $n = preg_replace('/[^0-9.]/', '', $v);

        return is_numeric($n) ? bcadd($n, '0', 2) : null;
    }

    private function time(string $v, ?string $zone = null): ?Carbon
    {
        try {
            return $v === '' ? null : Carbon::parse($v, $zone)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }

    private function date(string $v): ?Carbon
    {
        try {
            return $v === '' ? null : (Carbon::createFromFormat('n/j/Y', $v) ?: Carbon::parse($v));
        } catch (Throwable) {
            return $this->time($v);
        }
    }

    private function count(string $key): void
    {
        $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
    }
}
