<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\CustomerBosCode;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The BOS codes under a customer (slice 15c, `customers.view` to read, `customers.edit` to change, docs/rules.md, Customers). Staff screens only.
 * Queries: list 2 (auth, codes), add 3 (auth, insert, log; a code already used: auth, failed insert, 1 read for its owner),
 * change 3 and remove 3 (auth, log row first with INSERT ... SELECT so "before" is read in the same query, then the write; both in
 * one transaction, so a code that is not this customer's writes nothing).
 * A confirmed code lets a claim be auto-approved: the check job (`CheckDrInErp`) picks up the held claims by itself.
 */
class CustomerCodeController extends Controller
{
    public function index(int $id): JsonResponse
    {
        $codes = DB::table('customer_bos_codes')->where('customer_id', $id)->orderBy('bos_cust_no')->limit(200)
            ->get(['id', 'bos_cust_no', 'branch_name', 'is_mother', 'source', 'confirmed_at']);

        return response()->json(['items' => $codes->map(fn ($c) => $this->row($c))->values()]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'bos_cust_no' => 'required|string|max:50',
            'branch_name' => 'nullable|string|max:150',
        ], ['bos_cust_no.required' => 'Enter the BOS code.']);

        $code = trim($data['bos_cust_no']);
        $branch = trim((string) ($data['branch_name'] ?? '')) ?: null;
        if ($code === '') {
            return $this->refuse('Enter the BOS code.');
        }

        // no check first: the unique code index and the customer foreign key decide
        try {
            $row = CustomerBosCode::create(['customer_id' => $id, 'bos_cust_no' => $code, 'branch_name' => $branch, 'source' => 'manual']);
        } catch (UniqueConstraintViolationException) {
            $owner = DB::table('customer_bos_codes')->join('customers', 'customers.id', '=', 'customer_bos_codes.customer_id')
                ->where('bos_cust_no', $code)->first(['customers.id', 'customers.name']);

            return $this->refuse($owner && $owner->id === $id
                ? 'That code is already on this customer.'
                : 'That code already belongs to '.($owner->name ?? 'another customer').'. Remove it there first.', 409);
        } catch (QueryException $e) {
            if (str_contains(strtolower($e->getMessage()), 'foreign key')) {
                return $this->refuse('That customer was not found.', 404);
            }
            throw $e;
        }

        $this->log($request, 'customer.code_added', $id, ['code' => $code, 'after' => ['branch_name' => $branch]]);

        return response()->json(['item' => $this->row($row)], 201);
    }

    /** `confirmed` (bool), `branch_name`, `is_mother`: send any of them. */
    public function update(Request $request, int $id, int $code): JsonResponse
    {
        $data = $request->validate([
            'confirmed' => 'sometimes|required|boolean',
            'branch_name' => 'sometimes|nullable|string|max:150',
            'is_mother' => 'sometimes|required|boolean',
        ]);

        $set = [];
        if (array_key_exists('confirmed', $data)) {
            $set['confirmed_at'] = $data['confirmed'] ? now() : null;
        }
        if (array_key_exists('branch_name', $data)) {
            $set['branch_name'] = trim((string) $data['branch_name']) ?: null;
        }
        if (array_key_exists('is_mother', $data)) {
            $set['is_mother'] = (int) $data['is_mother'];
        }
        if (! $set) {
            return $this->refuse('Nothing to change.');
        }

        $action = ! array_key_exists('confirmed', $data) ? 'customer.code_updated' : ($data['confirmed'] ? 'customer.code_confirmed' : 'customer.code_unconfirmed');
        // "after" holds the sent value, or the column itself when it was not sent
        $after = "json_object('confirmed', ".(array_key_exists('confirmed_at', $set) ? '?' : '(confirmed_at is not null)')
            .", 'branch_name', ".(array_key_exists('branch_name', $set) ? '?' : 'branch_name')
            .", 'is_mother', ".(array_key_exists('is_mother', $set) ? '?' : 'is_mother').')';
        $args = [];
        array_key_exists('confirmed_at', $set) && $args[] = (int) ($set['confirmed_at'] !== null);
        array_key_exists('branch_name', $set) && $args[] = $set['branch_name'];
        array_key_exists('is_mother', $set) && $args[] = $set['is_mother'];

        $found = DB::transaction(function () use ($request, $id, $code, $set, $action, $after, $args) {
            $logged = DB::affectingStatement(
                "insert into activity_logs (actor_type, actor_id, action, subject_type, subject_id, meta, ip, created_at) select 'user', ?, ?, 'customer', customer_id, json_object('code', bos_cust_no, 'before', json_object('confirmed', (confirmed_at is not null), 'branch_name', branch_name, 'is_mother', is_mother), 'after', {$after}), ?, ? from customer_bos_codes where id = ? and customer_id = ?",
                [$request->user()->id, $action, ...$args, $request->ip(), now(), $code, $id],
            );
            $logged && DB::table('customer_bos_codes')->where('id', $code)->where('customer_id', $id)->update($set + ['updated_at' => now()]);

            return $logged > 0;
        });

        return $found ? response()->json(['ok' => true]) : $this->refuse('That code was not found.', 404);
    }

    public function destroy(Request $request, int $id, int $code): JsonResponse
    {
        $found = DB::transaction(function () use ($request, $id, $code) {
            $logged = DB::affectingStatement(
                "insert into activity_logs (actor_type, actor_id, action, subject_type, subject_id, meta, ip, created_at) select 'user', ?, 'customer.code_removed', 'customer', customer_id, json_object('code', bos_cust_no, 'before', json_object('confirmed', (confirmed_at is not null), 'branch_name', branch_name, 'is_mother', is_mother, 'source', source)), ?, ? from customer_bos_codes where id = ? and customer_id = ?",
                [$request->user()->id, $request->ip(), now(), $code, $id],
            );
            $logged && DB::table('customer_bos_codes')->where('id', $code)->where('customer_id', $id)->delete();

            return $logged > 0;
        });

        return $found ? response()->json(['ok' => true]) : $this->refuse('That code was not found.', 404);
    }

    /** @return array<string, mixed> */
    private function row(object $c): array
    {
        return ['id' => $c->id, 'code' => $c->bos_cust_no, 'branch_name' => $c->branch_name, 'is_mother' => (bool) $c->is_mother,
            'source' => $c->source, 'confirmed_at' => $c->confirmed_at ? Carbon::parse($c->confirmed_at)->toIso8601String() : null];
    }

    private function log(Request $request, string $action, int $customerId, array $meta): void
    {
        ActivityLog::record($action, 'user', $request->user()->id, (new Customer)->forceFill(['id' => $customerId]), $meta, $request->ip());
    }

    private function refuse(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }
}
