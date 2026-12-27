<?php

namespace App\Jobs;

use App\Http\Controllers\MyFileController;
use App\Models\CustomerBosCode;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\RequestLine;
use App\Models\Setting;
use App\Models\SyncRun;
use App\Models\VoucherRequest;
use App\Support\ApiLog;
use App\Support\DrCheck;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Checks filed claims against BOS (the company ERP, read-only) and auto-validates the ones that match
 * (docs/rules.md, BOS). A claim that matches BOS is approved by the system (docs/rules.md, Requests); nothing else moves a stage here.
 * Google Form requests are checked too while the sheet switches are on, and never approved by the system (docs/pilot.md).
 *
 * Runs from the scheduler every minute, inline (no queue worker). Each run does:
 *  - new claims (erp_status pending): always;
 *  - waiting claims (no_data, no_match, still filed, younger than bos_recheck_days): only when a bos_recheck_times
 *    time has passed since the last recheck run, so a missed cron tick never skips a check.
 * Safe to run twice: a claim whose result did not change is only touched (one update, no event).
 *
 * Queries, per run: settings 1, last recheck 1, claims 1 per 200, then per 200 claims 1 BOS read (all their DRs at
 * once), 1 read of their customers' BOS codes, 1 item-name read, and per claim 3 writes (lines, request, event) or 1 when nothing changed.
 * A run with nothing to do ends after 2 to 3 queries and writes no sync_runs row.
 */
class CheckDrInErp
{
    private const CHUNK = 200;

    public function handle(): void
    {
        $s = [...Setting::DEFAULTS, ...Setting::pluck('value', 'key')->all()];
        $now = now();
        $recheck = $this->recheckDue((array) $s['bos_recheck_times'], $now);
        $cutoff = $now->copy()->subDays((int) $s['bos_recheck_days']);
        $cap = $s['bos_price_check_on'] ? bcadd((string) $s['bos_max_price_per_pc'], '0', 2) : null;
        // the most the system approves alone: the cap on auto-approval (0.00 = none), and never above the highest voucher amount (QA-13)
        $limit = bcadd((string) $s['auto_approve_limit'], '0', 2);
        $most = bcadd((string) $s['max_voucher_amount'], '0', 2);
        $limit = bccomp($limit, '0', 2) === 0 || bccomp($limit, $most, 2) > 0 ? $most : $limit;

        $sheet = $s['sheet_sync_on'] && $s['sheet_two_way_on'];
        $on = (bool) $s['auto_approve_on'];

        $run = null;
        $counts = ['checked' => 0, 'ok' => 0, 'no_match' => 0, 'no_data' => 0, 'price_check' => 0, 'unchanged' => 0, 'approved' => 0, 'changed' => 0];

        try {
            VoucherRequest::query()
                // and one edited, then endorsed before BOS answered: Logistics still gets the answer
                ->where(fn ($q) => $q->where('stage', 'filed')->orWhere(fn ($q) => $q->where('stage', 'endorsed')->where('erp_status', 'pending')
                    ->whereExists(fn ($e) => $e->select(DB::raw(1))->from('request_events as x')->whereColumn('x.request_id', 'voucher_requests.id')->where('x.action', 'edited'))))
                ->when(! $sheet, fn ($q) => $q->where('source', '!=', 'import')) // view only, so never BOS-checked (slice 12b)
                ->where(fn ($q) => $q->where('erp_status', 'pending')
                    ->when($recheck, fn ($q) => $q->orWhere(fn ($q) => $q
                        ->whereIn('erp_status', ['no_data', 'no_match'])
                        ->where('created_at', '>=', $cutoff)))
                    // matched, but held for the customer's code, which an admin has confirmed since (slice 15c): check again to approve it
                    ->orWhere(fn ($q) => $q->where('erp_status', 'ok')->whereNull('endorsed_by')
                        ->where(fn ($q) => $q->whereNull('bos_code_status')->orWhereIn('bos_code_status', ['unconfirmed', 'unmapped', 'mismatch']))
                        ->whereExists(fn ($e) => $e->select(DB::raw(1))->from('customer_bos_codes as b')
                            ->whereColumn('b.customer_id', 'voucher_requests.customer_id')->whereColumn('b.bos_cust_no', 'voucher_requests.bos_cust_no')
                            ->whereNotNull('b.confirmed_at'))))
                ->select('id', 'customer_id', 'dr_no', 'dr_date', 'pcs_claimed', 'erp_status', 'bos_code_status', 'erp_checked_at', 'pcs_erp', 'amount_computed', 'endorsed_by', 'source', 'stage', 'created_at', 'updated_at', 'ra_confirmed_at', 'issue_type_id')
                ->selectRaw("exists(select 1 from request_events x where x.request_id = voucher_requests.id and x.action = 'edited') as edited")
                ->chunkById(self::CHUNK, function (Collection $chunk) use (&$run, &$counts, $recheck, $cap, $limit, $on, $now) {
                    $run ??= SyncRun::create(['type' => $recheck ? 'erp_recheck' : 'erp_check', 'status' => 'running', 'started_at' => $now]);
                    $this->check($chunk, $cap, $limit, $on, $now, $counts);
                });
        } catch (Throwable $e) {
            // Keep the cause, never the connection details that a query error appends.
            $run?->update(['status' => 'failed', 'finished_at' => now(), 'counts' => $counts,
                'error' => class_basename($e).': '.mb_substr(preg_replace('/\s*\(Connection:.*$/s', '', $e->getMessage()), 0, 500)]);

            return;
        }

        $run?->update(['status' => 'done', 'finished_at' => now(), 'counts' => $counts]);
    }

    /** True when a configured time has passed today since the last recheck run. */
    private function recheckDue(array $times, Carbon $now): bool
    {
        $due = collect($times)
            ->map(fn ($t) => $now->copy()->setTimeFromTimeString($t))
            ->filter(fn ($t) => $t->lte($now))
            ->max();
        if ($due === null) {
            return false;
        }

        $last = SyncRun::where('type', 'erp_recheck')->max('started_at');

        return $last === null || Carbon::parse($last)->lt($due);
    }

    /** @param Collection<int, VoucherRequest> $chunk */
    private function check(Collection $chunk, ?string $cap, string $limit, bool $on, Carbon $now, array &$counts): void
    {
        // One BOS read for every DR of the chunk (dr_no is indexed). Select only the columns the check uses.
        $drs = $chunk->pluck('dr_no')->unique()->all();
        $bos = ApiLog::run('erp', 'Check DR', 'SELECT net_delivered WHERE dr_no IN (…)', ['dr_count' => count($drs), 'first' => array_slice($drs, 0, 5)], fn () => DB::connection('erp')->table('net_delivered')
            ->whereIn('dr_no', $drs)
            ->get(['dr_no', 'dr_cust_no', 'dr_item_code', 'dr_ret_pcs', 'dr_ret_amount', 'dr_received_date']), fn ($rows) => ['rows' => $rows->count()])
            ->groupBy(fn ($row) => strtoupper($row->dr_no));

        // The customers' known codes, one read for the chunk: customer => [code => confirmed?].
        $known = CustomerBosCode::whereIn('customer_id', $chunk->pluck('customer_id')->unique()->all())
            ->get(['customer_id', 'bos_cust_no', 'confirmed_at'])
            ->groupBy('customer_id')->map(fn ($g) => $g->mapWithKeys(fn ($c) => [$c->bos_cust_no => $c->confirmed_at !== null])->all());

        $results = $chunk->mapWithKeys(fn ($req) => [
            $req->id => DrCheck::evaluate($req->pcs_claimed, $bos->get(strtoupper($req->dr_no), collect())->all(), $cap),
        ]);

        // Item names come from the BVAP item view. They are cosmetic: if it is down, the lines keep the code only.
        $codes = $results->flatMap(fn ($r) => array_column($r['lines'], 'item_code'))->unique()->all();
        try {
            $names = $codes ? DB::connection('bvap')->table('vw_items_dbase')
                ->whereIn('i_bositemcode', $codes)->pluck('i_ebtitemdesc', 'i_bositemcode')->all() : [];
        } catch (Throwable) {
            $names = [];
        }

        foreach ($chunk as $req) {
            $r = $results[$req->id];
            $counts['checked']++;

            $codeStatus = $this->codeStatus($bos->get(strtoupper($req->dr_no), collect())->first()?->dr_cust_no, $known->get($req->customer_id, []));

            if ($req->erp_status === $r['status'] && $req->pcs_erp === $r['pcs_erp'] && $req->amount_computed === $r['amount'] && $req->bos_code_status === $codeStatus) {
                VoucherRequest::whereKey($req->id)->update(['erp_checked_at' => $now]);
                $counts['unchanged']++;

                continue;
            }

            $rows = $bos->get(strtoupper($req->dr_no), collect());

            // an RA request only once its customer confirmed it unchanged (a changed one is their claim by then), and never "Others"
            $byAs = $req->source === 'ra' && ($req->ra_confirmed_at === null
                || (int) $req->issue_type_id === (collect(IssueType::cached())->firstWhere('code', 'others')['id'] ?? 0));
            // Matches BOS (a Google Form one never: a person approves each; an edited one never, docs/rules.md), nobody has endorsed it yet, and it is within the limit: the system approves it.
            $match = $r['status'] === 'ok' && $codeStatus === 'confirmed' && $req->source !== 'import' && ! $byAs && $req->endorsed_by === null && bccomp($r['amount'], '0', 2) > 0
                && bccomp($r['amount'], $limit, 2) <= 0;
            // The customer types the date, so the 180 days (QA-24) are held against BOS's here, as they were on the day it was filed: a person looks at an older one.
            $received = $rows->first()?->dr_received_date;
            $old = $received !== null && $received < $req->created_at->copy()->subDays(MyFileController::MAX_DAYS)->toDateString();
            $auto = $match && $on && ! $old && ! $req->edited;
            $held = match (true) {
                $match && ! $on => ' Not approved: auto-approval is off. Held for the AS.',
                $match && (bool) $req->edited => ' Not approved: the claim was edited. Held for the AS.',
                $match && $old => ' Not approved: by BOS this delivery was over '.MyFileController::MAX_DAYS.' days old when it was filed. Held for the AS.',
                default => '',
            };

            $write = function (bool $auto, string $held = '') use ($req, $r, $rows, $names, $now, $cap, $codeStatus, &$counts): void {
                DB::transaction(function () use ($req, $r, $rows, $names, $now, $cap, $auto, $held, $codeStatus, &$counts) {
                    // Written only if nobody changed the request since it was read (QA-02): a reject, return or endorse made
                    // during the BOS read wins, and a claim still waiting is read again on the next run.
                    $written = VoucherRequest::whereKey($req->id)->where('stage', $req->stage)->where('updated_at', $req->updated_at)->update([
                        'erp_status' => $r['status'],
                        'erp_checked_at' => $now,
                        'pcs_erp' => $r['pcs_erp'],
                        'amount_computed' => $r['amount'],
                        'auto_validated' => $r['status'] === 'ok',
                        'bos_received_date' => $rows->first()?->dr_received_date,
                        'bos_cust_no' => $rows->first()?->dr_cust_no,
                        'bos_code_status' => $codeStatus,
                        // BOS has the delivery under the customer's own confirmed code: the claim holds it (QA-07)
                        ...($auto ? ['stage' => 'approved', 'approved_at' => $now, 'amount_approved' => $r['amount'], 'customer_dr' => DB::raw('coalesce(customer_dr, dr_key)')] : []),
                    ]);
                    if (! $written) {
                        $counts['changed']++;

                        return;
                    }
                    $counts[$r['status']]++;
                    $counts['approved'] += $auto ? 1 : 0;

                    if ($req->erp_checked_at !== null) {
                        RequestLine::where('request_id', $req->id)->delete(); // a recheck replaces the old lines
                    }
                    if ($r['lines']) {
                        RequestLine::insert(array_map(fn ($l) => [...$l, 'request_id' => $req->id, 'item_desc' => $names[$l['item_code']] ?? null], $r['lines']));
                    }

                    RequestEvent::record($req->id, 'erp_checked', 'system', null, null, null, $this->note($req->pcs_claimed, $r, $cap).$held, [
                        'status' => $r['status'],
                        'pcs_claimed' => $req->pcs_claimed,
                        'pcs_erp' => $r['pcs_erp'],
                        'amount' => $r['amount'],
                        'max_price_per_pc' => $r['max_per_pc'],
                        // The code check flags and holds auto-approval, never blocks; a date mismatch is recorded only.
                        'bos_code_status' => $codeStatus,
                        'bos_customer_codes' => $rows->pluck('dr_cust_no')->unique()->values()->all(),
                        'bos_received_date' => $rows->first()?->dr_received_date,
                        'date_matches' => $rows->isEmpty() ? null : (string) $rows->first()->dr_received_date === $req->dr_date->toDateString(),
                    ]);

                    if ($auto) {
                        RequestEvent::record($req->id, 'approved', 'system', null, 'filed', 'approved', 'Auto validated: the claim matches BOS.', ['amount' => $r['amount']]);
                    }
                });
            };

            try {
                $write($auto, $held);
            } catch (UniqueConstraintViolationException) {
                $write(false, ' Not approved: another request already claims this delivery. Held for the AS.');
            }
        }
    }

    /**
     * Is the DR's BOS code one of the customer's? confirmed | unconfirmed | unmapped (customer has no codes) | mismatch;
     * null when BOS has no row for the DR. Only `confirmed` may be auto-approved (docs/rules.md, Customers).
     *
     * @param  array<string, bool>  $codes  the customer's codes => confirmed
     */
    private function codeStatus(?string $code, array $codes): ?string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }

        return match (true) {
            $codes === [] => 'unmapped',
            ! isset($codes[$code]) => 'mismatch',
            $codes[$code] => 'confirmed',
            default => 'unconfirmed',
        };
    }

    private function note(int $claimed, array $r, ?string $cap): string
    {
        return match ($r['status']) {
            'no_data' => 'DR not found in BOS (wrong DR, or not synced yet). It is rechecked on the schedule.',
            'no_match' => $r['pcs_erp']
                ? "BOS shows {$r['pcs_erp']} pcs returned on this DR; the claim is {$claimed} pcs."
                : "BOS shows no returns on this DR; the claim is {$claimed} pcs.",
            'price_check' => 'Pieces match, but ₱'.bcadd($r['max_per_pc'], '0.005', 2)." per piece is over the ₱{$cap} limit. Held for the AS.",
            default => "BOS shows {$r['pcs_erp']} pcs returned, the same as the claim. Auto-validated.",
        };
    }
}
