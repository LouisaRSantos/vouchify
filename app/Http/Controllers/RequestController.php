<?php

namespace App\Http\Controllers;

use App\Models\IssueType;
use App\Models\User;
use App\Models\VoucherRequest;
use App\Support\SettingRules;
use App\Support\VoucherCode;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Requests (docs/vouchify-phase1.md).
 * Queries: options 2 (auth, the staff who can verify). store 3 (auth, insert, event); a delivery already held, or one that
 * already has a voucher, is 3 too (auth, the write, one read says which and names the ticket). index 2 (auth, one page).
 * Who sees what: requests.every sees every request, requests.view only those assigned to the signed-in user.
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
            ->where('permissions.code', 'requests.endorse')
            ->where('users.is_active', true)
            ->orderBy('users.name')
            ->get(['users.id', 'users.name']);

        return response()->json([
            'issue_types' => self::issueOptions(),
            'specialists' => $staff,
            'me' => $request->user()->id,
            'max_pcs' => SettingRules::cached('max_claim_pcs'),
            'today' => now()->toDateString(), // Asia/Manila: the latest delivery date that makes sense
        ]);
    }

    /** The issue types that are on, as the form shows them (staff and customers alike; 0 queries, cached). */
    public static function issueOptions(): array
    {
        return array_values(array_map(
            fn ($t) => ['id' => $t['id'], 'name' => $t['name'], 'needs_notes' => $t['code'] === 'others',
                // the egg tray's word and look (user's mapping, 2026-12-22)
                'tray' => ['returned_breakages' => 'broken', 'un_served' => 'missing'][$t['code']] ?? 'other'],
            array_filter(IssueType::cached(), fn ($t) => $t['is_active']),
        ));
    }

    /** No specialist, or one who is off or may not endorse: nobody would ever verify the request (QA-10). */
    public const NO_SPECIALIST = 'Choose the account specialist from the list.';

    /** The checks a filed claim passes, shared by filing and by fixing a returned one. */
    public static function rules(array $types): array
    {
        $most = SettingRules::cached('max_claim_pcs');

        return [
            'customer_id' => 'required|integer|min:1',
            'order_reference' => ['required', 'string', 'regex:/^[A-Za-z]{0,5}\d{1,10}$/'],
            // letters and digits only: MADBDR-37690 or an accented letter would be another delivery to `key` (QA-07, QA-23); spaces are dropped
            'dr_no' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9 ]+$/D'],
            'dr_date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'issue_type_id' => ['bail', 'required', 'integer', fn ($a, $v, $fail) => ($types[$v]['is_active'] ?? false) || $fail('Pick an issue type from the list.')],
            'pcs_claimed' => ['bail', 'required', 'integer', 'min:1', fn ($a, $v, $fail) => $v <= $most || $fail('One request can have at most '.number_format($most).' pcs.')], // QA-13
            'account_specialist_id' => 'required|integer|min:1', // and one who may be: User::ENDORSERS, inside the write
            'notes' => 'nullable|string|max:2000',
        ];
    }

    public const MESSAGES = [
        'order_reference.required' => 'Enter the order reference, like CRS45500.',
        'order_reference.regex' => 'The order reference is letters then digits, like CRS45500.',
        'dr_no.required' => 'Enter the DR number.',
        'dr_no.regex' => 'A DR number is letters and digits only, like MADBDR0000037690.',
        'account_specialist_id.required' => self::NO_SPECIALIST,
        'dr_date.required' => 'Pick the delivery date.',
        'dr_date.before_or_equal' => 'The delivery date cannot be in the future.',
        'pcs_claimed.min' => 'Enter at least 1 pc.',
        'pcs_claimed.required' => 'Enter how many pcs.',
    ];

    /**
     * The DR and order as they are stored, the notes trimmed, and the ticket they would make; or the sentence to refuse with.
     *
     * `key` is the delivery (VoucherCode::key), kept as `dr_key`, and as `customer_dr` while the claim holds it (QA-07).
     *
     * @return array{dr: string, key: string, order: string, notes: string, ticket: string}|string
     */
    public static function normalize(array $data, array $types): array|string
    {
        $dr = strtoupper(preg_replace('/\s+/', '', $data['dr_no']));
        $order = strtoupper($data['order_reference']);
        $notes = isset($data['notes']) ? trim($data['notes']) : '';
        $ticket = VoucherRequest::ticketFor($order, $dr);

        if ($ticket === null) {
            return 'The DR number must end in digits, like MADBDR0000037690.';
        }
        if ($types[$data['issue_type_id']]['code'] === 'others' && $notes === '') {
            return 'Describe the issue in the notes.';
        }

        return ['dr' => $dr, 'key' => VoucherCode::key($dr), 'order' => $order, 'notes' => $notes, 'ticket' => $ticket];
    }

    /** SQL true when the delivery already has a voucher, any status (QA-03); binds [dr, key]. Old-sheet vouchers keep their own code. */
    public const VOUCHERED = 'exists (select 1 from vouchers vx where vx.dr_no = ? or vx.code = ?)';

    /** The ticket of the request holding the delivery's voucher, or null. One query. */
    public static function voucheredBy(string $dr, string $key): ?string
    {
        return DB::table('vouchers as v')->join('voucher_requests as r', 'r.id', '=', 'v.request_id')
            ->where(fn ($q) => $q->where('v.dr_no', $dr)->orWhere('v.code', $key))->value('r.ticket_no');
    }

    /**
     * SQL on `gx`: a Google Form request still open on this delivery that a new claim would double (docs/pilot.md): the same
     * customer's, or one an account specialist has passed. Binds [key, customer]. Asked only while the sheet switches are on.
     */
    private const ON_THE_FORM = "gx.source = 'import' and gx.sheet_code = ? and gx.stage in ('filed', 'endorsed', 'approved') and gx.deleted_at is null
        and (gx.customer_id = ? or gx.stage <> 'filed')";

    /**
     * Files one request, for staff and customers: one guarded INSERT ... SELECT, then its event. $holds is the SQL of `customer_dr`: the
     * key when the claim holds the delivery (QA-07). Returns the request; null when the delivery has a voucher or $from has no row;
     * `held` when the delivery is held or the customer has it already (their ticket when it is known without a read).
     *
     * The insert never reads voucher_requests: on MySQL that locks the gap it inserts into, and two filings at the same moment deadlock.
     * The unique indexes refuse a second holder and a second claim of the same customer; an unproven claim on a held delivery is refused
     * by its event, which is only written when nobody else holds it.
     *
     * Another customer's unproven claim may have the ticket number already (it is the order and the DR): this one then gets the customer's
     * id behind it. That took a second insert, so its event is written after the response, to stay at 3 queries.
     *
     * @param  array<string, mixed>  $d  the validated and normalized form
     * @param  string  $from  the rest of the select, up to and with its where
     * @param  array{string, int}  $actor  who files: customer or staff, and their id
     * @return array{id: int, ticket_no: string, stage: string}|array{held: string|null}|null
     */
    public static function insertRequest(array $d, int $customerId, string $holds, string $from, array $binds, array $actor, ?array $meta = null): ?array
    {
        $now = now()->toDateTimeString();
        $form = SettingRules::sheetOpen() ? ' and not exists (select 1 from voucher_requests gx where '.self::ON_THE_FORM.')' : '';
        $onForm = $form === '' ? [] : [$d['key'], $customerId];
        // a customer never files a DR the RA app already started for them: they confirm that one (docs/rules.md, RA)
        if ($actor[0] === 'customer') {
            $form .= " and not exists (select 1 from voucher_requests rx where rx.customer_id = ? and rx.dr_no = ? and rx.source = 'ra'
                and rx.stage = 'filed' and rx.ra_confirmed_at is null and rx.deleted_at is null)";
            array_push($onForm, $customerId, $d['dr']);
        }
        $insert = function (string $ticket, string $guard = '', array $guardBinds = []) use ($d, $customerId, $holds, $from, $binds, $now): ?array {
            $added = DB::affectingStatement(
                "insert into voucher_requests (ticket_no, customer_id, dr_no, dr_key, customer_dr, shopify_order_name, dr_date, issue_type_id,
                    pcs_claimed, source, stage, account_specialist_id, notes, created_at, updated_at)
                 select ?, ?, ?, ?, {$holds}, ?, ?, ?, ?, 'customer', 'filed', ?, ?, ?, ? {$from} and not ".self::VOUCHERED.$guard,
                [$ticket, $customerId, $d['dr'], $d['key'], $d['order'], $d['dr_date'], $d['issue_type_id'], $d['pcs_claimed'],
                    $d['account_specialist_id'], $d['notes'] ?: null, $now, $now, ...$binds, $d['dr'], $d['key'], ...$guardBinds],
            );

            return $added ? ['id' => (int) DB::getPdo()->lastInsertId(), 'ticket_no' => $ticket, 'stage' => 'filed'] : null;
        };
        $log = fn (int $id, string $guard = '', array $guardBinds = []) => DB::affectingStatement(
            "insert into request_events (request_id, actor_type, actor_id, action, to_stage, note, meta, created_at)
             select ?, ?, ?, 'filed', 'filed', ?, ?, ? from (select 1) as one {$guard}",
            [$id, ...$actor, $d['notes'] ?: null, $meta ? json_encode($meta) : null, $now, ...$guardBinds],
        );

        try {
            return DB::transaction(function () use ($insert, $log, $d, $form, $onForm) {
                $row = $insert($d['ticket']);
                if ($row && ! $log($row['id'], 'where not exists (select 1 from voucher_requests hx where hx.customer_dr = ? and hx.id <> ?)'.$form, [$d['key'], $row['id'], ...$onForm])) {
                    throw new DomainException('held'); // takes the insert back
                }

                return $row;
            }, 3); // tried again when MySQL picks it as a deadlock's victim
        } catch (DomainException) {
            return ['held' => null, 'form' => $form !== ''];
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains((string) $e->getPrevious()?->getMessage(), 'ticket_no')) {
                return ['held' => null];
            }
        }

        // the number is taken. Not a new claim when somebody holds the delivery, when this customer has it, or when an old-sheet request has the number
        $second = "{$d['ticket']}-{$customerId}";
        try {
            $row = strlen($second) > 30 ? null : DB::transaction(fn () => $insert($second,
                $form.' and not exists (select 1 from voucher_requests hx where hx.customer_dr = ?)
                  and not exists (select 1 from voucher_requests hx where hx.dr_key = ? and hx.customer_id = ?)
                  and not exists (select 1 from voucher_requests hx where hx.ticket_no = ? and hx.dr_key is null)',
                [...$onForm, $d['key'], $d['key'], $customerId, $d['ticket']]), 3);
        } catch (UniqueConstraintViolationException) {
            $row = null;
        }
        if ($row === null) {
            return ['held' => $d['ticket']];
        }
        defer(fn () => $log($row['id']));

        return $row;
    }

    public function store(Request $request): JsonResponse
    {
        $types = array_column(IssueType::cached(), null, 'id');
        $data = $request->validate(self::rules($types), self::MESSAGES);

        $clean = self::normalize($data, $types);
        if (is_string($clean)) {
            return $this->refuse($clean);
        }
        $customer = (int) $data['customer_id'];

        try {
            // staff know whose delivery it is: their claim holds it at once (QA-07)
            $row = self::insertRequest([...$data, ...$clean], $customer, DB::escape($clean['key']),
                User::ENDORSERS.' and u.id = ?', [$data['account_specialist_id']],
                ['staff', $request->user()->id], ['filed_for' => $customer]);
        } catch (QueryException $e) {
            // a customer that is not there (MySQL and SQLite word it differently, so match on the text)
            if (! str_contains(strtolower($e->getMessage()), 'foreign key')) {
                throw $e;
            }

            return $this->refuse('That customer no longer exists. Reload the page.');
        }

        if ($row === null) {
            $by = self::voucheredBy($clean['dr'], $clean['key']);

            return $this->refuse($by ? "This DR already has a voucher, see {$by}." : self::NO_SPECIALIST);
        }
        if (array_key_exists('held', $row)) {
            if ($row['form'] ?? false) { // no ticket: reading it would be a 4th query
                return $this->refuse('This delivery was already filed on the Google Form. Search Requests for its DR.');
            }
            $by = $row['held'] ?? self::heldBy($clean['key'], $customer);

            return $this->refuse($by ? "Already filed, see {$by}." : 'Someone filed this delivery at the same moment. Try again.');
        }

        return response()->json(['request' => $row], 201);
    }

    /** The ticket of the request holding a delivery, else of the customer's own one on it (deleted ones too). One query. */
    public static function heldBy(string $key, int $customerId, int $except = 0): ?string
    {
        return VoucherRequest::withTrashed()->whereKeyNot($except)
            ->where(fn ($q) => $q->where('customer_dr', $key)->orWhere(fn ($q) => $q->where('dr_key', $key)->where('customer_id', $customerId)))
            ->orderByRaw('customer_dr is null')->value('ticket_no');
    }

    /**
     * The list's status chips, each one the stages it covers. `closed` has no chip (it is only in All).
     * The Logistics chip counts only what waits for Logistics; its tab lists everything that reached it (TAB_LOGISTICS).
     */
    private const GROUPS = [
        'review' => ['filed'],
        'logistics' => ['endorsed'],
        'returned' => ['returned'],
        'issued' => ['issued'],
        'used' => ['used'],
        'closed' => ['rejected', 'covered'],
    ];

    /** The Logistics tab: every request with an endorsement in these stages. Never a rejected or covered one. */
    private const TAB_LOGISTICS = ['endorsed', 'approved', 'issued', 'used', 'filed', 'returned'];

    private const PER_PAGE = 10;

    /** Logistics' decision, from the stage and whether it was ever endorsed: pending, approved, sent_back, or null. */
    private static function decision(string $stage, mixed $endorsedAt): ?string
    {
        return match (true) {
            $endorsedAt === null => null,
            $stage === 'endorsed' => 'pending',
            in_array($stage, ['approved', 'issued', 'used'], true) => 'approved',
            in_array($stage, ['filed', 'returned'], true) => 'sent_back',
            default => null,
        };
    }

    /**
     * One page of 10, newest first unless sorted. ?q= searches ticket, order, DR and customer name; ?page= pages;
     * ?stage= is a chip (review, logistics, returned, issued, used, closed), `auto`, `stuck` (approved, no voucher yet; QA-18), or `me` (what needs this person, slice 25); ?sort= is name, issue, t, amt or
     * stage with ?dir=asc|desc. `counts` is for the chips (not narrowed by the search), `total` is what matches.
     * The Logistics chip's number is what waits for Logistics; its tab lists every endorsed request, Pending first,
     * each item with `logistics` = pending, approved or sent_back.
     * Without requests.every only the requests assigned to the user (account_specialist_id, indexed) come back,
     * search included. Unassigned requests are seen by view_all only, except RA ones (VoucherRequest::mine).
     */
    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        // `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases
        $like = '%'.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $match = "(r.ticket_no like ? escape '!' or r.dr_no like ? escape '!' or r.shopify_order_name like ? escape '!' or c.name like ? escape '!')";
        $args = [$like, $like, $like, $like];
        $types = array_column(IssueType::cached(), 'name', 'id');
        $own = ! $request->user()->hasPermission('requests.every');

        // A left join, though every request has a customer: MySQL then reads the requests first, newest first, and stops at 10; with an
        // inner join it starts from every customer (QA-14). The counts join only for a search.
        $base = fn (bool $names = true) => DB::table('voucher_requests as r')
            ->when($names, fn ($query) => $query->leftJoin('customers as c', 'c.id', '=', 'r.customer_id'))
            ->whereNull('r.deleted_at')
            ->when($own, fn ($query) => $query->where(VoucherRequest::mine($request->user()->id, 'r.')));

        // 1: how many per stage (per auto-validated flag, and whether it was ever endorsed), how many match the search, and
        // how many need this person (VoucherRequest::needsYou: the Staff Home's "Needs you", the same rule as the Dashboard)
        $need = VoucherRequest::needsYou($request->user(), 'r.');
        [$meSql, $meArgs] = $need ?? ['0 = 1', []];
        $rows = $base($q !== '')
            ->groupBy('r.stage', 'r.auto_validated', DB::raw('r.endorsed_at is not null'), DB::raw("r.source = 'import' and r.sheet_state is null"))
            ->selectRaw(
                "r.stage, r.auto_validated as auto, (r.endorsed_at is not null) as e, (r.source = 'import' and r.sheet_state is null) as old, count(*) as n, "
                .($q === '' ? 'count(*) as hit, ' : "sum(case when {$match} then 1 else 0 end) as hit, ")
                ."sum(case when {$meSql} then 1 else 0 end) as me, "
                .($q === '' ? 'sum(case when '.$meSql.' then 1 else 0 end) as me_hit' : "sum(case when {$match} and {$meSql} then 1 else 0 end) as me_hit"),
                $q === '' ? [...$meArgs, ...$meArgs] : [...$args, ...$meArgs, ...$args, ...$meArgs],
            )
            ->get();
        $counts = [];
        $hits = [];
        foreach (self::GROUPS as $key => $stages) {
            $in = $rows->whereIn('stage', $stages);
            $counts[$key] = (int) $in->sum('n');
            $hits[$key] = (int) $in->sum('hit');
        }
        $counts['all'] = (int) $rows->sum('n'); // not a sum of the chips: the Logistics tab overlaps them
        $hits['all'] = (int) $rows->sum('hit');
        $tab = $rows->where('e', 1)->whereIn('stage', self::TAB_LOGISTICS);
        $hits['logistics'] = (int) $tab->sum('hit');
        $counts['auto'] = (int) $rows->where('auto', 1)->sum('n');
        $hits['auto'] = (int) $rows->where('auto', 1)->sum('hit');
        $stuck = $rows->where('stage', 'approved')->where('old', 0); // one the old app approved never gets a voucher here
        $counts['stuck'] = (int) $stuck->sum('n');
        $hits['stuck'] = (int) $stuck->sum('hit');
        if ($need) { // someone who can neither endorse nor approve has no "Needs you": ?stage=me then lists All
            $counts['me'] = (int) $rows->sum('me');
            $hits['me'] = (int) $rows->sum('me_hit');
        }

        $stage = (string) $request->query('stage', '');
        $total = $hits[$stage === '' ? 'all' : $stage] ?? $hits['all'];
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) $request->query('page', 1)), $pages);

        // 2: the page: its ids first, then the rows and names for those only (QA-14). Sorting by issue goes by the issue's name
        // (the names live in the cache, not in a joined table).
        asort($types);
        $issueRank = 'case r.issue_type_id '.implode(' ', array_map(fn ($id, $i) => 'when '.(int) $id.' then '.$i, array_keys($types), array_keys(array_values($types)))).' else 99 end';
        $sort = match ($request->query('sort')) {
            'name' => DB::raw('c.name'),
            'issue' => DB::raw($issueRank),
            't' => DB::raw('r.created_at'),
            'amt' => DB::raw('coalesce(r.amount_approved, 0)'),
            'stage' => DB::raw("case r.stage when 'filed' then 0 when 'endorsed' then 1 when 'approved' then 1 when 'returned' then 2 when 'issued' then 3 when 'used' then 4 else 5 end"),
            default => null,
        };

        $order = fn ($query) => $query
            ->when($sort !== null, fn ($query) => $query->orderBy($sort, $request->query('dir') === 'desc' ? 'desc' : 'asc'))
            ->when($sort === null && $stage === 'logistics', fn ($query) => $query->orderByRaw("case r.stage when 'endorsed' then 0 else 1 end")) // Pending first
            ->orderByDesc('r.id');
        $ids = $order($base($q !== '' || $request->query('sort') === 'name')
            ->when($q !== '', fn ($query) => $query->whereRaw($match, $args))
            ->when($stage === 'logistics', fn ($query) => $query->whereNotNull('r.endorsed_at')->whereIn('r.stage', self::TAB_LOGISTICS))
            ->when(isset(self::GROUPS[$stage]) && $stage !== 'logistics', fn ($query) => $query->whereIn('r.stage', self::GROUPS[$stage] ?: ['-']))
            ->when($stage === 'auto', fn ($query) => $query->where('r.auto_validated', true))
            ->when($stage === 'stuck', fn ($query) => $query->where('r.stage', 'approved')->where(fn ($q) => $q->where('r.source', '!=', 'import')->orWhereNotNull('r.sheet_state')))
            ->when($stage === 'me' && $need, fn ($query) => $query->whereRaw($meSql, $meArgs)))
            ->forPage($page, self::PER_PAGE)
            ->select('r.id');
        $list = $order(DB::query()->fromSub($ids, 'p')
            ->join('voucher_requests as r', 'r.id', '=', 'p.id')
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id'))
            ->select('r.id', 'r.ticket_no', 'r.dr_no', 'r.shopify_order_name as order', 'r.issue_type_id', 'r.pcs_claimed as pcs', 'r.stage', 'r.endorsed_at', 'r.created_at', 'r.amount_approved', 'r.auto_validated', 'r.source', 'c.name as customer')
            ->get();

        return response()->json([
            'items' => $list->map(fn ($r) => [
                'id' => $r->id,
                'ticket' => $r->ticket_no,
                'customer' => $r->customer,
                'dr' => $r->dr_no,
                'order' => $r->order,
                'issue' => $types[$r->issue_type_id] ?? '',
                'pcs' => $r->pcs,
                'stage' => $r->stage,
                'status' => VoucherRequest::STAGE_LABELS[$r->stage],
                'logistics' => self::decision($r->stage, $r->endorsed_at),
                'amount' => $r->amount_approved === null ? null : bcadd((string) $r->amount_approved, '0', 2), // DECIMAL as a string (never a float), or null while not set
                'auto' => (bool) $r->auto_validated,
                'source' => $r->source,
                'filed_at' => $r->created_at ? Carbon::parse($r->created_at)->toIso8601String() : null, // Asia/Manila, with its offset
            ])->values(),
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'counts' => $counts + ['me' => null], // null: this person cannot act, so there is no "Needs you"
            // the one stage this person acts on alone: the Staff Home leaves its chip out (it is what "Needs you" shows)
            'own' => match (true) {
                $need === null => '',
                $request->user()->hasPermission('requests.endorse') && ! $request->user()->hasPermission('requests.approve') => 'review',
                $request->user()->hasPermission('requests.approve') && ! $request->user()->hasPermission('requests.endorse') => 'logistics',
                default => '',
            },
        ]);
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }
}
