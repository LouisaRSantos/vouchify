<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\VoucherRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/ra/requests: the RA app files a returned-breakages claim (docs/rules.md, RA). No session; RaApiKey checks the key.
 * Queries: 3 (customer by email, the request, its event). A repeat is 3 as well (customer, failed insert, read).
 * The request and its event are INSERT ... SELECT, so the customer id, the specialist and the issue type are looked up
 * inside the insert and never cost a query of their own. An email that is not somebody who may endorse assigns nobody (QA-11).
 */
class RaRequestController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ra_no' => 'required|string|max:50',
            'order_reference' => ['required', 'string', 'regex:/^[A-Za-z]{0,5}\d{1,10}$/'],
            'dr_no' => 'required|string|max:50',
            'delivery_date' => 'required|date_format:Y-m-d,m/d/Y',
            'qty' => 'required|numeric|min:1|max:100000',
            'email' => 'required|email:strict|max:190',
            'account_specialist_email' => 'nullable|email|max:190',
            'customer_no' => 'nullable|string|max:50', // the BOS customer code: kept in the event until slice 15 maps it
        ]);

        $dr = strtoupper(preg_replace('/\s+/', '', $data['dr_no']));
        $order = strtoupper($data['order_reference']);
        $base = VoucherRequest::ticketFor($order, $dr);
        // An RA request has its own ticket: the customer's claim on the same DR keeps RTV-<order>-<DR> (slice 10b)
        $ticket = $base === null ? null : $base.'-RA';
        if ($ticket === null || strlen($ticket) > 30) {
            return response()->json(['message' => 'The DR number must end in digits, like MADBDR0000037690.'], 422);
        }

        $email = strtolower(trim($data['email']));
        $as = isset($data['account_specialist_email']) ? strtolower(trim($data['account_specialist_email'])) : null;
        $day = str_contains($data['delivery_date'], '/')
            ? Carbon::createFromFormat('m/d/Y', $data['delivery_date'])->toDateString()
            : $data['delivery_date'];
        $now = now()->format('Y-m-d H:i:s');
        $ra = trim($data['ra_no']);
        $qty = (int) round((float) $data['qty']);
        $endorsers = User::ENDORSERS;

        // 1: the customer, from Shopify's list (slice 11) when the email is there; else a row from the email alone
        DB::table('customers')->insertOrIgnore(['email' => $email, 'name' => mb_strtoupper($email), 'created_at' => $now, 'updated_at' => $now]);

        try {
            DB::transaction(function () use ($ticket, $dr, $order, $day, $qty, $as, $endorsers, $ra, $now, $email, $data) {
                // 2: the request
                DB::insert(
                    "insert into voucher_requests (ticket_no, ra_no, customer_id, dr_no, shopify_order_name, dr_date, issue_type_id, pcs_claimed, source, stage, account_specialist_id, created_at, updated_at)
                     select ?, ?, c.id, ?, ?, ?, (select id from issue_types where code = 'returned_breakages'), ?, 'ra', 'filed',
                            (select u.id {$endorsers} and u.email = ?), ?, ?
                     from customers c where c.email = ?",
                    [$ticket, $ra, $dr, $order, $day, $qty, $as, $now, $now, $email],
                );
                // 3: its first event, in the same way
                DB::insert(
                    "insert into request_events (request_id, actor_type, action, to_stage, note, meta, created_at)
                     select id, 'system', 'filed', 'filed', ?, ?, ? from voucher_requests where ra_no = ?",
                    ["Filed from the RA app ({$ra}).", json_encode(['ra_no' => $ra, 'qty' => $qty, 'email' => $email, 'customer_no' => $data['customer_no'] ?? null]), $now, $ra],
                );
            });
        } catch (UniqueConstraintViolationException) {
            // the same RA number, or the same order and DR, again: say what we already have, create nothing
            $old = DB::table('voucher_requests')->where('ra_no', $ra)->orWhere('ticket_no', $ticket)->first(['ticket_no', 'stage']);

            return response()->json(['request' => ['ticket_no' => $old?->ticket_no, 'stage' => $old?->stage, 'created' => false]]);
        }

        return response()->json(['request' => ['ticket_no' => $ticket, 'stage' => 'filed', 'created' => true]], 201);
    }
}
