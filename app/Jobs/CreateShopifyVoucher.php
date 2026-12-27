<?php

namespace App\Jobs;

use App\Models\RequestEvent;
use App\Models\SyncRun;
use App\Models\Voucher;
use App\Support\Peso;
use App\Support\SettingRules;
use App\Support\Shopify;
use App\Support\ShopifyException;
use App\Support\VoucherCode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Makes the Shopify code of every approved request (docs/rules.md, Vouchers; docs/shopify.md). Runs from the
 * scheduler every minute, inline (no queue worker), and is safe to run twice. For each approved request it:
 *  1. builds the code from the DR and inserts the voucher as pending (the unique dr_no stops a second one);
 *  2. finds the customer's Shopify ID by email when the customer has none yet (a read, then saved on the customer);
 *  3. asks Shopify for the code first: one that exists is adopted when it is this customer's, for this amount and unused (QA-19),
 *     otherwise it is a failure; one that does not exist is created;
 *  4. sets the voucher active and the request issued, and writes a code_created event.
 * Any failure marks the voucher failed with the error and writes code_failed (once per reason); the request stays approved. A failed
 * voucher is tried again after RETRY_MINUTES, and after MAX_ATTEMPTS tries every LATER_MINUTES until it works (QA-18), new requests first.
 * An admin may reject the request while its voucher is failed; it is pending while this job works on it, so only one of the two wins.
 * A request whose DR or code already belongs to another request's voucher is covered by that request (QA-01, QA-05; the user's
 * OK, 2026-12-24): one delivery, one voucher, and it never holds up the requests behind it. Two approvals of one delivery in the
 * same minute end here: the earlier approval gets the voucher, the other is covered.
 * A run is failed only when nothing in it succeeded (the user's choice, 2026-12-24): one customer's problem stays on its request.
 *
 * A Google Form request gets one only when it was approved here (`sheet_state = due`) while the sheet switches are on, with the
 * code already in its sheet row (docs/pilot.md). One the old app approved is that app's to make.
 * Shopify writes are looped here, so a run makes at most PER_RUN of them (the user's OK, 2026-12-21).
 * Queries, per run: 1 to find the work (none = nothing else, no sync_runs row); then per request about 4 writes, 6 for a retry.
 */
class CreateShopifyVoucher
{
    public const PER_RUN = 10;

    public const MAX_ATTEMPTS = 5;

    public const RETRY_MINUTES = 15;

    public const LATER_MINUTES = 60;

    public function handle(Shopify $shopify): void
    {
        $now = now();

        $work = DB::table('voucher_requests as r')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('vouchers as v', 'v.request_id', '=', 'r.id')
            ->where('r.stage', 'approved')
            ->where(fn ($q) => $q->where('r.source', '!=', 'import') // the old sheet's own approvals never get a new code (slice 12b)
                ->when(SettingRules::sheetOpen(), fn ($q) => $q->orWhere(fn ($q) => $q->where('r.sheet_state', 'due')->where('r.dr_no', '!=', ''))))
            ->whereNull('r.deleted_at')
            ->where(fn ($q) => $q->whereNull('v.id')
                ->orWhere(fn ($q) => $q->whereIn('v.status', ['pending', 'failed'])
                    ->whereNotNull('v.code') // a DR with no number never gets one: an admin rejects the request
                    ->where('v.updated_at', '<=', $now->copy()->subMinutes(self::RETRY_MINUTES))
                    ->where(fn ($q) => $q->where('v.attempts', '<', self::MAX_ATTEMPTS)->orWhere('v.updated_at', '<=', $now->copy()->subMinutes(self::LATER_MINUTES)))))
            ->orderByRaw('case when v.id is null then 0 else 1 end')->orderBy('r.approved_at')->orderBy('r.id')
            ->limit(self::PER_RUN)
            ->get(['r.id as request_id', 'r.source', 'r.sheet_code', 'r.dr_no', 'r.amount_approved', 'r.customer_id', 'c.email', 'c.shopify_customer_id', 'v.id as voucher_id', 'v.error']);

        if ($work->isEmpty()) {
            return;
        }

        $run = SyncRun::create(['type' => 'shopify_voucher', 'status' => 'running', 'started_at' => $now]);
        $counts = ['created' => 0, 'adopted' => 0, 'covered' => 0, 'failed' => 0];

        foreach ($work as $row) {
            $voucherId = $row->voucher_id;
            $shopify->about($row->request_id); // the API log names the request
            try {
                $code = $row->source === 'import' && $row->sheet_code !== null ? $row->sheet_code : VoucherCode::forDr($row->dr_no);
                $amount = bcadd((string) $row->amount_approved, '0', 2);

                if ($voucherId !== null && ! $this->take($row, $amount)) {
                    continue; // an admin rejected it since the read
                }

                try {
                    $voucherId ??= Voucher::create([
                        'request_id' => $row->request_id, 'customer_id' => $row->customer_id, 'dr_no' => $row->dr_no,
                        'code' => $code, 'amount' => $amount, 'status' => 'pending',
                    ])->id;
                } catch (UniqueConstraintViolationException) {
                    // another request's DR or code: covered by it; else a run at the same moment saved this one's: nothing to do
                    $counts['covered'] += $this->coverIfTaken($row, $code) ? 1 : 0;

                    continue;
                }

                if ($code === null) {
                    throw new ShopifyException('The DR has no usable number, so no code can be made.');
                }
                if (bccomp($amount, '0', 2) <= 0) {
                    throw new ShopifyException('The approved amount is not above 0.');
                }

                $found = $shopify->findCode($code);
                $customer = $row->shopify_customer_id ?? $this->findCustomer($shopify, $row);
                if ($found !== null && $why = $this->notTheirs($found, $customer, $amount)) {
                    throw new ShopifyException("The code {$code} is already in Shopify, but {$why}");
                }
                $node = $found['id'] ?? $shopify->createCode($code, $amount, $customer);

                $this->issued($row, $voucherId, $code, $node, $amount, adopted: $found !== null);
                $counts[$found ? 'adopted' : 'created']++;
            } catch (Throwable $e) {
                $this->failed($row, $voucherId, $e);
                $counts['failed']++;
            }
        }

        $failed = $counts['failed'] > 0 && $counts['created'] + $counts['adopted'] === 0;
        $run->update(['status' => $failed ? 'failed' : 'done', 'finished_at' => now(), 'counts' => $counts,
            ...($failed ? ['error' => 'No code was made; each request\'s history says why.'] : [])]);
    }

    /**
     * A retry takes its voucher first: pending, with the amount approved now. False when the request is no longer approved.
     * The request's row is locked before the voucher's, as a reject does, so the two cannot deadlock.
     */
    private function take(object $row, string $amount): bool
    {
        return DB::transaction(fn () => DB::table('voucher_requests')->where('id', $row->request_id)->where('stage', 'approved')->lockForUpdate()->value('id') !== null
            && DB::table('vouchers')->where('id', $row->voucher_id)->whereIn('status', ['pending', 'failed'])
                ->update(['status' => 'pending', 'amount' => $amount, 'updated_at' => now()]) > 0);
    }

    /**
     * Why an existing code may not be given to this customer, null when it may: someone could have made it by hand for another person or
     * another amount, or it was spent already (QA-19). What Shopify does not say counts as a no.
     *
     * @param  array{id: string, status: ?string, used: ?int, amount: ?string, customers: ?list<string>}  $found
     */
    private function notTheirs(array $found, string $customer, string $amount): ?string
    {
        return match (true) {
            $found['customers'] === null || $found['amount'] === null || $found['used'] === null => 'not as a peso amount for one customer. Check it in Shopify.',
            $found['customers'] !== [$customer] => 'for another customer. Check it in Shopify.',
            $found['used'] > 0 => 'it was already used. Check it in Shopify.',
            bccomp($found['amount'], $amount, 2) !== 0 => 'for '.Peso::show($found['amount']).', not '.Peso::show($amount).'. Check it in Shopify.',
            $found['status'] !== 'ACTIVE' => 'it is switched off there. Check it in Shopify.',
            default => null,
        };
    }

    /** The DR or code is another request's voucher: this request is covered by that one. False when the voucher is this request's own. */
    private function coverIfTaken(object $row, ?string $code): bool
    {
        $other = DB::table('vouchers as v')->join('voucher_requests as r', 'r.id', '=', 'v.request_id')
            ->where('v.request_id', '!=', $row->request_id)
            ->where(fn ($q) => $q->where('v.dr_no', $row->dr_no)->when($code !== null, fn ($q) => $q->orWhere('v.code', $code)))
            ->first(['r.id', 'r.ticket_no']);
        if ($other === null) {
            return false;
        }

        DB::transaction(function () use ($row, $other) {
            $done = DB::table('voucher_requests')->where('id', $row->request_id)->where('stage', 'approved')
                ->update(['stage' => 'covered', 'covered_by_id' => $other->id, 'remarks' => null, 'updated_at' => now()]);
            if ($done) {
                RequestEvent::record($row->request_id, 'covered', 'system', null, 'approved', 'covered',
                    "Covered by {$other->ticket_no}: this delivery already has its voucher.", ['covered_by' => $other->id]);
            }
        });

        return true;
    }

    /** The customer has no Shopify ID yet: match by email, save it on the customer (docs/rules.md, Customers). */
    private function findCustomer(Shopify $shopify, object $row): string
    {
        $id = $shopify->customerIdByEmail($row->email)
            ?? throw new ShopifyException('The customer was not found in Shopify by email. Add them there.');

        DB::table('customers')->where('id', $row->customer_id)->update(['shopify_customer_id' => $id, 'updated_at' => now()]);

        return $id;
    }

    private function issued(object $row, int $voucherId, string $code, string $node, string $amount, bool $adopted): void
    {
        DB::transaction(function () use ($row, $voucherId, $code, $node, $amount, $adopted) {
            $moved = DB::table('voucher_requests')->where('id', $row->request_id)->where('stage', 'approved')
                ->update(['stage' => 'issued', 'updated_at' => now()]);

            DB::table('vouchers')->where('id', $voucherId)->update([
                'status' => 'active', 'shopify_discount_id' => $node, 'issued_at' => now(), 'error' => null, 'updated_at' => now(),
            ]);

            if ($moved) {
                RequestEvent::record($row->request_id, 'code_created', 'system', null, 'approved', 'issued',
                    $adopted ? "The code {$code} already existed in Shopify and was linked." : "The code {$code} was created in Shopify.",
                    ['code' => $code, 'amount' => $amount, 'shopify_discount_id' => $node, 'adopted' => $adopted]);
            }
        });
    }

    private function failed(object $row, ?int $voucherId, Throwable $e): void
    {
        // Keep the cause, never connection details that a query error appends.
        $error = $e instanceof ShopifyException ? $e->getMessage()
            : class_basename($e).': '.mb_substr(preg_replace('/\s*\(Connection:.*$/s', '', $e->getMessage()), 0, 300);

        if ($voucherId === null) {
            return; // not even the voucher row could be saved: the run's next pass tries again
        }

        DB::table('vouchers')->where('id', $voucherId)->update([
            'status' => 'failed', 'attempts' => DB::raw('case when attempts < 250 then attempts + 1 else attempts end'), 'error' => $error, 'updated_at' => now(), // a tinyint
        ]);
        if ($error !== $row->error) { // an hourly retry with the same reason is not news
            RequestEvent::record($row->request_id, 'code_failed', 'system', null, null, null, $error);
        }
    }
}
