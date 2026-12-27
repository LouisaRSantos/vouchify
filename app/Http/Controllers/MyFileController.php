<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\User;
use App\Support\SettingRules;
use App\Support\VoucherCode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A customer files their own request, or fixes a returned one (slice 33; `auth:customer`, the Customer role's `requests.add` / `requests.edit`).
 * The customer is always the signed-in one: a `customer_id` in the body is ignored. The account specialist is required and must be an
 * active person who can endorse (checked inside the write, so it costs no query). Photos go through RequestPhotoController::store.
 *
 * Queries: options 3 (auth, the specialists with the one on this customer's newest request marked, the RA requests they may confirm). store 3 (auth, one guarded
 * INSERT ... SELECT, the event); a delivery already held 2 or 3, one with a voucher or a bad specialist 3 (one read says which); the
 * answers name no ticket (it may be another customer's). fix 3 (auth, one guarded UPDATE, the event); when nothing moved, 3 (auth,
 * the update, one read to say why). A delivery is its VoucherCode::key, kept as `dr_key`; one with a voucher is never filed (QA-03, QA-04).
 * A claim holds its delivery (`customer_dr`) only when the DR is on the customer's own order (QA-07, `holds`).
 */
class MyFileController extends Controller
{
    /** A customer files a delivery at most this old (QA-24). Staff may file an older one, and a returned request can always be fixed. */
    public const MAX_DAYS = 180;

    private static function oldest(): string
    {
        return now()->subDays(self::MAX_DAYS)->toDateString();
    }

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

        // a request the RA app started and they have not confirmed: the form sends them there instead of filing the DR again
        $ra = DB::table('voucher_requests')->where('customer_id', $me->id)->where('source', 'ra')->where('stage', 'filed')
            ->whereNull('ra_confirmed_at')->whereNull('deleted_at')->get(['id', 'dr_no as dr']);

        return response()->json([
            'ra' => $ra,
            'issue_types' => RequestController::issueOptions(),
            'specialists' => $staff->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values(),
            'last' => $staff->first()?->last, // their account specialist last time, preselected
            'name' => $me->name,
            'email' => $me->email,
            'max_pcs' => SettingRules::cached('max_claim_pcs'),
            'today' => now()->toDateString(),
            'oldest' => self::oldest(),
        ]);
    }

    /** The filing checks, with the customer taken from the sign-in. */
    private function check(Request $request): array|JsonResponse
    {
        $types = array_column(IssueType::cached(), null, 'id');
        $rules = RequestController::rules($types);
        unset($rules['customer_id']);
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
        if ($d['dr_date'] < self::oldest()) {
            return $this->refuse('This delivery is over '.self::MAX_DAYS.' days old. Ask your account specialist.');
        }
        $me = $request->user();
        $row = RequestController::insertRequest($d, $me->id, self::holds($me, $d), User::ENDORSERS.' and u.id = ?', [$d['account_specialist_id']], ['customer', $me->id]);

        if ($row === null) {
            return $this->refuse(DB::selectOne('select '.RequestController::VOUCHERED.' as v', [$d['dr'], $d['key']])->v
                ? self::VOUCHERED_MESSAGE : 'Choose your account specialist from the list.');
        }
        if (array_key_exists('held', $row)) {
            return $this->refuse(self::FILED_MESSAGE);
        }

        return response()->json(['request' => $row], 201);
    }

    /**
     * SQL of `customer_dr` (QA-07): the delivery's key when the DR is on one of the customer's own orders, so the claim holds the delivery;
     * null for any other DR: accepted, but it blocks nobody until the account specialist endorses it. The DR is matched as written, so a
     * shorter spelling of their own DR is checked by the specialist too.
     */
    private static function holds(Customer $me, array $d): string
    {
        [$shopifyId, $dr, $key] = array_map(fn ($v) => DB::escape((string) $v), [$me->shopify_customer_id, $d['dr'], $d['key']]);

        return "case when exists (select 1 from orders ox join order_drs dx on dx.shopify_order_name = ox.name
            where ox.shopify_customer_id = {$shopifyId} and dx.dr_no = {$dr}) then {$key} end";
    }

    /** Fix and resend a returned request of their own: back to filed, the BOS check again, the old endorsement and remarks cleared. */
    public function fix(Request $request, int $id): JsonResponse
    {
        $d = $this->check($request);
        if ($d instanceof JsonResponse) {
            return $d;
        }
        $me = $request->user()->id;
        $holds = self::holds($request->user(), $d);
        $fields = [
            'dr_no' => $d['dr'],
            'dr_key' => $d['key'],
            'shopify_order_name' => $d['order'],
            'dr_date' => $d['dr_date'],
            'issue_type_id' => $d['issue_type_id'],
            'pcs_claimed' => $d['pcs_claimed'],
            'account_specialist_id' => $d['account_specialist_id'],
            'notes' => $d['notes'] ?: null,
        ];

        try {
            $moved = DB::transaction(function () use ($id, $me, $fields, $holds, $d) {
                $done = DB::table('voucher_requests')
                    ->where('id', $id)->where('customer_id', $me)->where('stage', 'returned')->whereNull('deleted_at')
                    ->whereNotIn('source', ['import', 'ra']) // only what the customer filed (QA-06)
                    ->whereRaw('exists (select 1 '.User::ENDORSERS.' and u.id = ?)', [$fields['account_specialist_id']])
                    ->whereRaw('not '.RequestController::VOUCHERED, [$d['dr'], $d['key']])
                    ->whereRaw(self::HOLDER.' is null', [$d['key'], $id])
                    ->update([...$fields, 'customer_dr' => DB::raw($holds), 'stage' => 'filed', 'remarks' => null, 'endorsed_by' => null, 'endorsed_at' => null,
                        'erp_status' => 'pending', 'auto_validated' => false, 'updated_at' => now()]);
                if ($done) {
                    RequestEvent::record($id, 'fixed', 'customer', $me, 'returned', 'filed', null, ['now' => $fields]);
                }

                return $done;
            }, 3); // tried again when MySQL picks it as a deadlock's victim
        } catch (UniqueConstraintViolationException) {
            return $this->refuse(self::FILED_MESSAGE); // another request of their own is on that delivery
        }

        if (! $moved) {
            $row = DB::table('voucher_requests')->where('id', $id)->where('customer_id', $me)->whereNull('deleted_at')
                ->whereNotIn('source', ['import', 'ra'])->selectRaw('stage, '.RequestController::VOUCHERED.' as v, '.self::HOLDER.' as h', [$d['dr'], $d['key'], $d['key'], $id])->first();

            return match ($row?->stage) {
                null => response()->json(['message' => 'That request was not found.'], 404),
                'returned' => $this->refuse(match (true) {
                    (bool) $row->v => self::VOUCHERED_MESSAGE,
                    $row->h !== null => self::FILED_MESSAGE,
                    default => 'Choose your account specialist from the list.',
                }),
                default => response()->json(['message' => 'This request is not waiting for a fix any more. Reload to see where it is now.'], 409),
            };
        }

        return response()->json(['request' => ['id' => $id, 'stage' => 'filed']]);
    }

    /**
     * A customer confirms a request the RA app started for them (docs/rules.md, RA), once: the order number, pieces, concern and account
     * specialist may change, never the DR or its date. Order and pieces unchanged: it stays an RA request, BOS is asked again and may
     * approve it (not "Others"). Changed: it becomes their own claim (the account specialist, then Logistics), never approved by the system.
     * 3 queries (auth, one guarded UPDATE, the event); refused: 3 (one read says why).
     */
    public function confirm(Request $request, int $id): JsonResponse
    {
        $types = array_column(IssueType::cached(), null, 'id');
        $data = $request->validate(
            array_intersect_key(RequestController::rules($types), array_flip(['order_reference', 'issue_type_id', 'pcs_claimed', 'account_specialist_id', 'notes']))
                + ['dr_no' => 'required|string|max:50'],
            [...RequestController::MESSAGES, 'account_specialist_id.required' => 'Choose your account specialist.'],
        );
        $notes = trim((string) ($data['notes'] ?? ''));
        if ($types[$data['issue_type_id']]['code'] === 'others' && $notes === '') {
            return $this->refuse('Describe the issue in the notes.');
        }
        $me = $request->user()->id;
        $dr = $data['dr_no'];
        $key = VoucherCode::key($dr);
        $order = strtoupper($data['order_reference']);
        $pcs = (int) $data['pcs_claimed'];
        $holds = self::holds($request->user(), ['dr' => $dr, 'key' => $key]);
        $now = now()->toDateTimeString();

        try {
            $moved = DB::transaction(function () use ($id, $me, $data, $notes, $dr, $key, $order, $pcs, $holds, $now) {
                $done = DB::table('voucher_requests')
                    ->where('id', $id)->where('customer_id', $me)->where('source', 'ra')->where('stage', 'filed')
                    ->whereNull('ra_confirmed_at')->whereNull('deleted_at')->where('dr_no', $dr)
                    ->whereRaw('exists (select 1 '.User::ENDORSERS.' and u.id = ?)', [$data['account_specialist_id']])
                    ->whereRaw('not '.RequestController::VOUCHERED, [$dr, $key])
                    ->whereRaw(self::HOLDER.' is null', [$key, $id])
                    ->update([
                        // first: MySQL reads the columns set before it, and these two must be the old ones
                        'source' => DB::raw('case when shopify_order_name = '.DB::escape($order)." and pcs_claimed = {$pcs} then 'ra' else 'customer' end"),
                        'shopify_order_name' => $order, 'pcs_claimed' => $pcs, 'issue_type_id' => $data['issue_type_id'],
                        'account_specialist_id' => $data['account_specialist_id'], 'notes' => $notes ?: null,
                        'dr_key' => $key, 'customer_dr' => DB::raw($holds), 'ra_confirmed_at' => $now,
                        'erp_status' => 'pending', 'pcs_erp' => null, 'amount_computed' => '0.00', 'auto_validated' => false, 'updated_at' => $now,
                    ]);
                if ($done) {
                    DB::insert(
                        "insert into request_events (request_id, actor_type, actor_id, action, from_stage, to_stage, note, created_at)
                         select id, 'customer', ?, 'confirmed', 'filed', 'filed', case when source = 'ra' then ? else ? end, ? from voucher_requests where id = ?",
                        [$me, "Confirmed: {$pcs} pcs on order {$order}, as the RA app sent it.", "Changed to {$pcs} pcs on order {$order}. Endorse it to Logistics.", $now, $id],
                    );
                }

                return $done;
            }, 3); // tried again when MySQL picks it as a deadlock's victim
        } catch (UniqueConstraintViolationException) {
            return $this->refuse(self::FILED_MESSAGE); // another request of their own is on that delivery
        }

        if (! $moved) {
            $row = DB::table('voucher_requests')->where('id', $id)->where('customer_id', $me)->whereNull('deleted_at')
                ->selectRaw('source, stage, ra_confirmed_at, dr_no, '.RequestController::VOUCHERED.' as v, '.self::HOLDER.' as h', [$dr, $key, $key, $id])->first();
            if (! $row) {
                return response()->json(['message' => 'That request was not found.'], 404);
            }
            if ($row->source !== 'ra' || $row->stage !== 'filed' || $row->ra_confirmed_at !== null || $row->dr_no !== $dr) {
                return response()->json(['message' => 'There is nothing to confirm on this request any more. Reload to see where it is now.'], 409);
            }

            return $this->refuse(match (true) {
                (bool) $row->v => self::VOUCHERED_MESSAGE,
                $row->h !== null => self::FILED_MESSAGE,
                default => 'Choose your account specialist from the list.',
            });
        }

        return response()->json(['request' => ['id' => $id, 'stage' => 'filed']]);
    }

    /** SQL: the other request holding a delivery, or null; binds [key, this request]. The limit keeps it a derived table: MySQL refuses the updated table itself. */
    private const HOLDER = '(select hx.id from (select id from voucher_requests where customer_dr = ? limit 1) as hx where hx.id <> ?)';

    /** No ticket in either: the request or the voucher may be another customer's. */
    private const FILED_MESSAGE = 'This delivery was already filed. See your Requests, or ask your account specialist.';

    private const VOUCHERED_MESSAGE = 'This delivery already has a voucher. See your Vouchers, or ask your account specialist.';

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }
}
