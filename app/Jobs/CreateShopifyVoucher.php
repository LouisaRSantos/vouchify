<?php

namespace App\Jobs;

use App\Models\RequestEvent;
use App\Models\SyncRun;
use App\Models\Voucher;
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
 *  3. asks Shopify for the code first and adopts it if it exists, otherwise creates it;
 *  4. sets the voucher active and the request issued, and writes a code_created event.
 * Any failure marks the voucher failed with the error and writes code_failed; the request stays approved. A failed
 * voucher is tried again after RETRY_MINUTES, up to MAX_ATTEMPTS times; after that it waits for staff.
 * A request whose DR or code already belongs to another request's voucher is covered by that request (QA-01, QA-05; the user's
 * OK, 2026-12-24): one delivery, one voucher, and it never holds up the requests behind it. Two approvals of one delivery in the
 * same minute end here: the earlier approval gets the voucher, the other is covered.
 * A run is failed only when nothing in it succeeded (the user's choice, 2026-12-24): one customer's problem stays on its request.
 *
 * Shopify writes are looped here, so a run makes at most PER_RUN of them (the user's OK, 2026-12-21).
 * Queries, per run: 1 to find the work (none = nothing else, no sync_runs row); then per request about 4 writes.
 */
class CreateShopifyVoucher
{
    public const PER_RUN = 10;

    public const MAX_ATTEMPTS = 5;

    public const RETRY_MINUTES = 15;

    public function handle(Shopify $shopify): void
    {
        $now = now();

        $work = DB::table('voucher_requests as r')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('vouchers as v', 'v.request_id', '=', 'r.id')
            ->where('r.stage', 'approved')
            ->where('r.source', '!=', 'import') // imported requests never get a new code (slice 12b)
            ->whereNull('r.deleted_at')
            ->where(fn ($q) => $q->whereNull('v.id')
                ->orWhere(fn ($q) => $q->whereIn('v.status', ['pending', 'failed'])
                    ->where('v.attempts', '<', self::MAX_ATTEMPTS)
                    ->where('v.updated_at', '<=', $now->copy()->subMinutes(self::RETRY_MINUTES))))
            ->orderBy('r.approved_at')->orderBy('r.id')
            ->limit(self::PER_RUN)
            ->get(['r.id as request_id', 'r.dr_no', 'r.amount_approved', 'r.customer_id', 'c.email', 'c.shopify_customer_id', 'v.id as voucher_id']);

        if ($work->isEmpty()) {
            return;
        }

        $run = SyncRun::create(['type' => 'shopify_voucher', 'status' => 'running', 'started_at' => $now]);
        $counts = ['created' => 0, 'adopted' => 0, 'covered' => 0, 'failed' => 0];

        foreach ($work as $row) {
            $voucherId = $row->voucher_id;
            $shopify->about($row->request_id); // the API log names the request
            try {
                $code = VoucherCode::forDr($row->dr_no);
                $amount = bcadd((string) $row->amount_approved, '0', 2);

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
                $node = $found ?? $shopify->createCode($code, $amount, $row->shopify_customer_id ?? $this->findCustomer($shopify, $row));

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
            ?? throw new ShopifyException('The customer was not found in Shopify by email. Add them in Shopify, then it retries.');

        DB::table('customers')->where('id', $row->customer_id)->update(['shopify_customer_id' => $id, 'updated_at' => now()]);

        return $id;
    }

    private function issued(object $row, int $voucherId, string $code, string $node, string $amount, bool $adopted): void
    {
        DB::transaction(function () use ($row, $voucherId, $code, $node, $amount, $adopted) {
            DB::table('vouchers')->where('id', $voucherId)->update([
                'status' => 'active', 'shopify_discount_id' => $node, 'issued_at' => now(), 'error' => null, 'updated_at' => now(),
            ]);

            $moved = DB::table('voucher_requests')->where('id', $row->request_id)->where('stage', 'approved')
                ->update(['stage' => 'issued', 'updated_at' => now()]);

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

        $noCode = VoucherCode::forDr($row->dr_no) === null; // no number, no point retrying
        DB::table('vouchers')->where('id', $voucherId)->update([
            'status' => 'failed', 'attempts' => $noCode ? self::MAX_ATTEMPTS : DB::raw('attempts + 1'), 'error' => $error, 'updated_at' => now(),
        ]);
        RequestEvent::record($row->request_id, 'code_failed', 'system', null, null, null, $error);
    }
}
