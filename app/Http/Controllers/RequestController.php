<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\VoucherRequest;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Requests (docs/vouchify-phase1.md).
 * Queries: options 2 (auth, the staff who can verify). store 3 (auth, insert, event); a DR already filed is 3 too
 * (auth, failed insert, select its ticket). index 2 (auth, one page).
 * Who sees what: requests.view_all sees every request, requests.view_own only those assigned to the signed-in user.
 * There is no ERP check or BOS lookup here: the request is saved as filed (slices 5 and 6 take it on).
 */
class RequestController extends Controller
{
    /** What the File page needs for first paint. */
    public function options(Request $request): JsonResponse
    {
        $staff = DB::table('users')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'users.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('permissions.code', 'requests.verify')
            ->where('users.is_active', true)
            ->orderBy('users.name')
            ->get(['users.id', 'users.name']);

        return response()->json([
            'issue_types' => array_values(array_map(
                fn ($t) => ['id' => $t['id'], 'name' => $t['name'], 'needs_notes' => $t['code'] === 'others'],
                array_filter(IssueType::cached(), fn ($t) => $t['is_active']),
            )),
            'specialists' => $staff,
            'me' => $request->user()->id,
            'today' => now()->toDateString(), // Asia/Manila: the latest delivery date that makes sense
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $types = array_column(IssueType::cached(), null, 'id');

        $data = $request->validate([
            'customer_id' => 'required|integer|min:1',
            'order_reference' => ['required', 'string', 'regex:/^[A-Za-z]{0,5}\d{1,10}$/'],
            'dr_no' => 'required|string|max:50',
            'dr_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'issue_type_id' => ['bail', 'required', 'integer', fn ($a, $v, $fail) => ($types[$v]['is_active'] ?? false) || $fail('Pick an issue type from the list.')],
            'pcs_claimed' => 'required|integer|min:1|max:100000',
            'account_specialist_id' => 'nullable|integer|min:1',
            'notes' => 'nullable|string|max:2000',
        ], [
            'order_reference.required' => 'Enter the order reference, like CRS45500.',
            'order_reference.regex' => 'The order reference is letters then digits, like CRS45500.',
            'dr_no.required' => 'Enter the DR number.',
            'dr_date.required' => 'Pick the delivery date.',
            'dr_date.before_or_equal' => 'The delivery date cannot be in the future.',
            'pcs_claimed.min' => 'Enter at least 1 pc.',
            'pcs_claimed.required' => 'Enter how many pcs.',
        ]);

        $drNo = strtoupper(preg_replace('/\s+/', '', $data['dr_no']));
        $order = strtoupper($data['order_reference']);
        $notes = isset($data['notes']) ? trim($data['notes']) : '';
        $ticket = VoucherRequest::ticketFor($order, $drNo);

        if ($ticket === null) {
            return $this->refuse('The DR number must end in digits, like MADBDR0000037690.');
        }
        if ($types[$data['issue_type_id']]['code'] === 'others' && $notes === '') {
            return $this->refuse('Describe the issue in the notes.');
        }

        try {
            $filed = DB::transaction(function () use ($request, $data, $drNo, $order, $ticket, $notes) {
                $row = VoucherRequest::create([
                    'ticket_no' => $ticket,
                    'customer_id' => $data['customer_id'],
                    'dr_no' => $drNo,
                    'customer_dr' => $drNo,
                    'shopify_order_name' => $order,
                    'dr_date' => $data['dr_date'],
                    'issue_type_id' => $data['issue_type_id'],
                    'pcs_claimed' => $data['pcs_claimed'],
                    'source' => 'customer',
                    'stage' => 'filed',
                    'account_specialist_id' => $data['account_specialist_id'] ?? null,
                    'notes' => $notes ?: null,
                ]);

                RequestEvent::record($row->id, 'filed', 'staff', $request->user()->id, null, 'filed', $notes ?: null, ['filed_for' => $data['customer_id']]);

                return $row;
            });
        } catch (UniqueConstraintViolationException) {
            $existing = VoucherRequest::withTrashed()->where('customer_dr', $drNo)->value('ticket_no');

            return $this->refuse($existing
                ? "Already filed, see {$existing}."
                : 'That ticket number is already used. Ask an admin.');
        } catch (QueryException $e) {
            // a customer or specialist that is not there (MySQL and SQLite word it differently, so match on the text)
            if (! str_contains(strtolower($e->getMessage()), 'foreign key')) {
                throw $e;
            }

            return $this->refuse('That customer or account specialist no longer exists. Reload the page.');
        }

        return response()->json(['request' => ['id' => $filed->id, 'ticket_no' => $ticket, 'stage' => 'filed']], 201);
    }

    /**
     * One page of requests, newest first. ?q= searches ticket, order, DR and customer name; ?page= pages.
     * Without requests.view_all only the requests assigned to the user (account_specialist_id, indexed) come back,
     * search included. Unassigned requests are seen by view_all only.
     */
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        // `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases
        $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $types = array_column(IssueType::cached(), 'name', 'id');

        $page = DB::table('voucher_requests as r')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->whereNull('r.deleted_at')
            ->when(! $request->user()->hasPermission('requests.view_all'), fn ($query) => $query->where('r.account_specialist_id', $request->user()->id))
            ->when($q !== '', fn ($query) => $query->whereRaw(
                "(r.ticket_no like ? escape '!' or r.dr_no like ? escape '!' or r.shopify_order_name like ? escape '!' or c.name like ? escape '!')",
                [$like, $like, $like, $like],
            ))
            ->orderByDesc('r.id')
            ->select('r.id', 'r.ticket_no', 'r.dr_no', 'r.shopify_order_name as order', 'r.issue_type_id', 'r.pcs_claimed as pcs', 'r.stage', 'r.created_at', 'c.name as customer')
            ->simplePaginate(25);

        return response()->json([
            'items' => $page->getCollection()->map(fn ($r) => [
                'id' => $r->id,
                'ticket' => $r->ticket_no,
                'customer' => $r->customer,
                'dr' => $r->dr_no,
                'order' => $r->order,
                'issue' => $types[$r->issue_type_id] ?? '',
                'pcs' => $r->pcs,
                'stage' => $r->stage,
                'status' => VoucherRequest::STAGE_LABELS[$r->stage],
                'filed_at' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null, // Asia/Manila, with its offset
            ])->values(),
            'next' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ]);
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }
}
