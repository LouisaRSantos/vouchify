<?php

namespace App\Jobs;

use App\Models\RequestEvent;
use App\Models\VoucherRequest;
use Illuminate\Support\Facades\DB;

/**
 * One delivery gets one voucher (docs/rules.md, Requests, Covered). Finds an RA request and a customer claim on the same DR
 * and closes one as "covered by" the other:
 *  - the RA request is open and the claim has the same pieces, or the claim already has its voucher on the way: the RA request is covered,
 *    but only by a claim that holds its delivery: an unproven one may be on somebody else's DR (QA-07);
 *  - the claim is open and the RA request is already approved or later: the claim is covered;
 *  - open on both sides with different pieces: nothing happens, the account specialist chooses (POST /api/requests/{id}/cover).
 * Scheduler, every minute. Queries: 1 when there is nothing to do; per pair 2 (guarded update, event). At most 200 pairs a run.
 */
class CoverRaRequests
{
    private const OPEN = ['filed', 'returned', 'endorsed'];

    private const DONE = ['approved', 'issued', 'used'];

    public function handle(): void
    {
        $pairs = DB::table('voucher_requests as r')
            ->join('voucher_requests as c', 'c.dr_no', '=', 'r.dr_no') // customer_dr is the delivery key (QA-04), dr_no the DR as sent
            ->where('r.source', 'ra')->where('c.source', 'customer')
            ->whereNull('r.deleted_at')->whereNull('c.deleted_at')
            ->whereIn('r.stage', [...self::OPEN, ...self::DONE])
            ->whereIn('c.stage', [...self::OPEN, ...self::DONE])
            ->orderBy('r.id')->limit(200)
            ->get(['r.id as rid', 'r.stage as rstage', 'r.pcs_claimed as rpcs', 'r.ticket_no as rticket',
                'c.id as cid', 'c.stage as cstage', 'c.pcs_claimed as cpcs', 'c.ticket_no as cticket', 'c.customer_dr as holds']);

        foreach ($pairs as $p) {
            $raOpen = in_array($p->rstage, self::OPEN, true);
            $claimOpen = in_array($p->cstage, self::OPEN, true);

            if ($raOpen && $p->holds !== null && (! $claimOpen || (int) $p->rpcs === (int) $p->cpcs)) {
                $this->cover($p->rid, $p->rstage, $p->cid, $p->cticket, (int) $p->rpcs === (int) $p->cpcs ? 'the customer\'s claim has the same pieces' : 'the customer\'s claim already has its voucher');
            } elseif ($claimOpen && ! $raOpen) {
                $this->cover($p->cid, $p->cstage, $p->rid, $p->rticket, 'the RA request already has its voucher');
            }
        }
    }

    private function cover(int $id, string $from, int $by, string $byTicket, string $why): void
    {
        DB::transaction(function () use ($id, $from, $by, $byTicket, $why) {
            // guarded: a person may have moved it since the pairs were read
            $done = VoucherRequest::whereKey($id)->where('stage', $from)
                ->update(['stage' => 'covered', 'covered_by_id' => $by, 'remarks' => null]);

            if ($done) {
                RequestEvent::record($id, 'covered', 'system', null, $from, 'covered', "Covered by {$byTicket}: {$why}.", ['covered_by' => $by]);
            }
        });
    }
}
