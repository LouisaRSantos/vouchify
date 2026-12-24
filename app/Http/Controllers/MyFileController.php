<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Models\RequestEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A customer files their own request, or fixes a returned one (slice 33; `auth:customer`, the Customer role's `requests.add` / `requests.edit`).
 * The customer is always the signed-in one: a `customer_id` in the body is ignored. The account specialist is required and must be an
 * active person who can endorse (checked inside the write, so it costs no query). Photos go through RequestPhotoController::store.
 *
 * Queries: options 2 (auth, the specialists with the one on this customer's newest request marked). store 3 (auth, one guarded
 * INSERT ... SELECT, the event); a delivery already filed is 2, one with a voucher or a bad specialist 3 (one read says which); the
 * answers name no ticket (it may be another customer's). fix 3 (auth, one guarded UPDATE, the event); when nothing moved, 3 (auth,
 * the update, one read to say why). A delivery is its VoucherCode::key, kept as `customer_dr`; one with a voucher is never filed (QA-03, QA-04).
 */
class MyFileController extends Controller
{
    /** The account specialist ? is on and may endorse: the row exists only then (one row per person, one role each). */
    private const ENDORSER = "from users u join role_permissions rp on rp.role_id = u.role_id
        join permissions pm on pm.id = rp.permission_id where u.id = ? and u.is_active = 1 and pm.code = 'requests.endorse'";

    public function options(Request $request): JsonResponse
    {
        $me = $request->user();
        $staff = DB::table('users')
            ->join('role_permissions', 'role_permissions.role_id', '=', 'users.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('permissions.code', 'requests.endorse')
            ->where('users.is_active', true)
            ->orderBy('users.name')
            ->selectRaw('users.id, users.name, (select account_specialist_id from voucher_requests where customer_id = ? and deleted_at is null
                and account_specialist_id is not null order by id desc limit 1) as last', [$me->id])
            ->get();

        return response()->json([
            'issue_types' => RequestController::issueOptions(),
            'specialists' => $staff->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values(),
            'last' => $staff->first()?->last, // their account specialist last time, preselected
            'name' => $me->name,
            'email' => $me->email,
            'today' => now()->toDateString(),
        ]);
    }

    /** The filing checks, with the customer taken from the sign-in and the account specialist required. */
    private function check(Request $request): array|JsonResponse
    {
        $types = array_column(IssueType::cached(), null, 'id');
        $rules = RequestController::rules($types);
        unset($rules['customer_id']);
        $rules['account_specialist_id'] = 'required|integer|min:1';
        $data = $request->validate($rules, [...RequestController::MESSAGES, 'account_specialist_id.required' => 'Choose your account specialist.']);

        $clean = RequestController::normalize($data, $types);

        return is_string($clean) ? $this->refuse($clean) : [...$data, ...$clean];
    }

    public function store(Request $request): JsonResponse
    {
        $d = $this->check($request);
        if ($d instanceof JsonResponse) {
            return $d;
        }
        $me = $request->user()->id;
        $now = now()->toDateTimeString();

        try {
            $id = DB::transaction(function () use ($d, $me, $now) {
                $added = DB::affectingStatement(
                    'insert into voucher_requests (ticket_no, customer_id, dr_no, customer_dr, shopify_order_name, dr_date, issue_type_id,
                        pcs_claimed, source, stage, account_specialist_id, notes, created_at, updated_at)
                     select ?, ?, ?, ?, ?, ?, ?, ?, \'customer\', \'filed\', ?, ?, ?, ? '.self::ENDORSER.' and not '.RequestController::VOUCHERED,
                    [$d['ticket'], $me, $d['dr'], $d['key'], $d['order'], $d['dr_date'], $d['issue_type_id'], $d['pcs_claimed'],
                        $d['account_specialist_id'], $d['notes'] ?: null, $now, $now, $d['account_specialist_id'], $d['dr'], $d['key']],
                );
                if (! $added) {
                    return null;
                }
                $id = (int) DB::getPdo()->lastInsertId();
                RequestEvent::record($id, 'filed', 'customer', $me, null, 'filed', $d['notes'] ?: null);

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->refuse('This delivery was already filed. See your Requests, or ask your account specialist.');
        }

        if ($id === null) {
            return $this->refuse(DB::selectOne('select '.RequestController::VOUCHERED.' as v', [$d['dr'], $d['key']])->v
                ? self::VOUCHERED_MESSAGE : 'Choose your account specialist from the list.');
        }

        return response()->json(['request' => ['id' => $id, 'ticket_no' => $d['ticket'], 'stage' => 'filed']], 201);
    }

    /** Fix and resend a returned request of their own: back to filed, the BOS check again, the old endorsement and remarks cleared. */
    public function fix(Request $request, int $id): JsonResponse
    {
        $d = $this->check($request);
        if ($d instanceof JsonResponse) {
            return $d;
        }
        $me = $request->user()->id;
        $fields = [
            'dr_no' => $d['dr'],
            'customer_dr' => $d['key'],
            'shopify_order_name' => $d['order'],
            'dr_date' => $d['dr_date'],
            'issue_type_id' => $d['issue_type_id'],
            'pcs_claimed' => $d['pcs_claimed'],
            'account_specialist_id' => $d['account_specialist_id'],
            'notes' => $d['notes'] ?: null,
        ];

        try {
            $moved = DB::transaction(function () use ($id, $me, $fields, $d) {
                $done = DB::table('voucher_requests')
                    ->where('id', $id)->where('customer_id', $me)->where('stage', 'returned')->whereNull('deleted_at')
                    ->whereNotIn('source', ['import', 'ra']) // only what the customer filed (QA-06)
                    ->whereRaw('exists (select 1 '.self::ENDORSER.')', [$fields['account_specialist_id']])
                    ->whereRaw('not '.RequestController::VOUCHERED, [$d['dr'], $d['key']])
                    ->update([...$fields, 'stage' => 'filed', 'remarks' => null, 'endorsed_by' => null, 'endorsed_at' => null,
                        'erp_status' => 'pending', 'auto_validated' => false, 'updated_at' => now()]);
                if ($done) {
                    RequestEvent::record($id, 'fixed', 'customer', $me, 'returned', 'filed', null, ['now' => $fields]);
                }

                return $done;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->refuse('This delivery was already filed. See your Requests, or ask your account specialist.');
        }

        if (! $moved) {
            $row = DB::table('voucher_requests')->where('id', $id)->where('customer_id', $me)->whereNull('deleted_at')
                ->whereNotIn('source', ['import', 'ra'])->selectRaw('stage, '.RequestController::VOUCHERED.' as v', [$d['dr'], $d['key']])->first();

            return match ($row?->stage) {
                null => response()->json(['message' => 'That request was not found.'], 404),
                'returned' => $this->refuse($row->v ? self::VOUCHERED_MESSAGE : 'Choose your account specialist from the list.'),
                default => response()->json(['message' => 'This request is not waiting for a fix any more. Reload to see where it is now.'], 409),
            };
        }

        return response()->json(['request' => ['id' => $id, 'stage' => 'filed']]);
    }

    /** No ticket: the voucher may be another customer's. */
    private const VOUCHERED_MESSAGE = 'This delivery already has a voucher. See your Vouchers, or ask your account specialist.';

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }
}
