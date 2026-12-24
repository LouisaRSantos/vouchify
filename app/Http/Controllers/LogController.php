<?php

namespace App\Http\Controllers;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The Audit logs screen (slice 23a, docs/rules.md, Logging): one read-only list of `activity_logs` and `request_events`, newest first.
 * There is no write route on purpose: entries are never edited or removed, not even by an admin.
 */
class LogController extends Controller
{
    private const PER_PAGE = 50;

    private const MAX_PER = 500;

    /** Sign-ins are listed (under Users) but are not "changes", so the four totals leave them out. */
    private const SIGN_INS = "('login', 'login.failed', 'logout')";

    /** `!` is the escape character: SQLite's LIKE has no default one, so say so for both databases. */
    private function like(string $q, string $before = '%', string $after = '%'): string
    {
        return $before.strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']).$after;
    }

    /**
     * The two logs (a = activity_logs, r = request_events), each read as `l` from $floor on (null reads everything), with the SQL and the
     * bindings that work out the kind of an entry.
     *
     * @return array<string, array{Builder, string, list<string>}>
     */
    private function logs(?Carbon $floor): array
    {
        $kind = 'case';
        $binds = [];
        foreach (config('audit.activity_kinds') as $prefix => $k) {
            $kind .= " when l.action like ? escape '!' then '{$k}'";
            $binds[] = $this->like($prefix, '', '%');
        }
        $kind .= " else 'system' end";

        $events = config('audit.voucher_events');
        $reqKind = 'case when l.action in ('.implode(',', array_fill(0, count($events), '?')).") then 'vouchers' else 'requests' end";

        $from = fn (string $table) => DB::table("{$table} as l")->when($floor, fn ($b) => $b->where('l.created_at', '>=', $floor->toDateTimeString()));

        return ['a' => [$from('activity_logs'), $kind, $binds], 'r' => [$from('request_events'), $reqKind, $events]];
    }

    /**
     * Both logs as one table `l`, with the person, the role and the request joined on. $newest, given each log and its kind, narrows it
     * before the two are put together and joined, so a page reads its own rows and not the whole period (QA-14).
     */
    private function joined(?Carbon $floor, ?\Closure $newest = null): Builder
    {
        $logs = [];
        foreach ($this->logs($floor) as $src => [$log, $kind, $binds]) {
            $request = $src === 'r' ? 'l.request_id' : 'null as request_id';
            $log->selectRaw("'{$src}' as src, l.id, l.created_at, l.actor_type, l.actor_id, l.action, {$request}, {$kind} as kind", $binds);
            $logs[] = $newest ? $newest($log, $kind, $binds) : $log;
        }

        return DB::query()->fromSub($logs[0]->unionAll($logs[1]), 'l')
            ->leftJoin('users as u', fn ($j) => $j->on('u.id', '=', 'l.actor_id')->whereIn('l.actor_type', ['user', 'staff']))
            ->leftJoin('customers as c', fn ($j) => $j->on('c.id', '=', 'l.actor_id')->where('l.actor_type', 'customer'))
            ->leftJoin('roles as ro', 'ro.id', '=', 'u.role_id')
            ->leftJoin('voucher_requests as r', 'r.id', '=', 'l.request_id');
    }

    /**
     * GET /api/logs (logs.view): 3 queries (auth, the counts, the page).
     * ?period=today|7|30|all (default 30); ?who= people, system, or a user id; ?kind= one of config('audit.kinds'); ?q= searches the
     * person, the action (as it is written on screen) and the ticket number; ?per= (50 to 500) is how many rows to show ("Show 50 more"
     * asks for 50 more than before).
     * `counts` follow every filter but the kind (they are the chips); `totals` follow no filter (changes today, by people, by the
     * system, admin changes in 7 days; sign-ins are not changes).
     */
    public function index(Request $request): JsonResponse
    {
        $period = in_array($request->query('period'), ['today', '7', 'all'], true) ? $request->query('period') : '30';
        $kind = array_key_exists((string) $request->query('kind'), config('audit.kinds')) ? $request->query('kind') : null;
        $per = min(max((int) $request->query('per', self::PER_PAGE), 1), self::MAX_PER);
        $q = trim((string) $request->query('q', ''));
        $who = (string) $request->query('who', '');

        $today = Carbon::now()->startOfDay();
        $week = $today->copy()->subDays(6); // the last 7 days: today and the 6 before it, as Vouchers counts them
        $start = match ($period) {
            'today' => $today, '7' => $week, '30' => $today->copy()->subDays(29), default => null,
        };
        // the totals look back 7 days whatever the period is
        $floor = $start === null ? null : ($start->lt($week) ? $start : $week);

        [$where, $binds] = ['1 = 1', []];
        if ($start) {
            $where .= ' and l.created_at >= ?';
            $binds[] = $start->toDateTimeString();
        }
        if ($who === 'people') {
            $where .= " and l.actor_type <> 'system'";
        } elseif ($who === 'system') {
            $where .= " and l.actor_type = 'system'";
        } elseif (ctype_digit($who)) {
            $where .= " and l.actor_type in ('user', 'staff') and l.actor_id = ?";
            $binds[] = (int) $who;
        }
        if ($q !== '') {
            // the action is written on screen as a sentence, so a search also matches the actions whose sentence has the words
            $sentences = collect(config('audit.labels'))->filter(fn ($s) => Str::contains($s, $q, true))->keys()->all();
            $where .= " and (u.name like ? escape '!' or c.name like ? escape '!' or r.ticket_no like ? escape '!' or l.action like ? escape '!'";
            array_push($binds, ...array_fill(0, 4, $this->like($q)));
            if ($sentences) {
                $where .= ' or l.action in ('.implode(',', array_fill(0, count($sentences), '?')).')';
                array_push($binds, ...$sentences);
            }
            $where .= ')';
        }

        $totals = 'sum(case when l.created_at >= ? and l.action not in '.self::SIGN_INS.' then 1 else 0 end) as today,'
            .' sum(case when l.created_at >= ? and l.action not in '.self::SIGN_INS." and l.actor_type <> 'system' then 1 else 0 end) as today_people,"
            .' sum(case when l.created_at >= ? and l.action not in '.self::SIGN_INS.' then 1 else 0 end) as week';
        $totalBinds = [$today->toDateTimeString(), $today->toDateTimeString(), $week->toDateTimeString()];
        if ($q === '') {
            // no name to look for: the chips count the period and the totals only 7 days, each log by itself, from its index alone (QA-14)
            $parts = [];
            foreach ($this->logs($start) as [$log, $kindSql, $kindBinds]) {
                $parts[] = $log->whereRaw($where, $binds)->selectRaw("{$kindSql} as kind, count(*) as n, 0 as today, 0 as today_people, 0 as week", $kindBinds);
            }
            foreach ($this->logs($week) as [$log, $kindSql, $kindBinds]) {
                $parts[] = $log->selectRaw("{$kindSql} as kind, 0 as n, {$totals}", [...$kindBinds, ...$totalBinds]);
            }
            $stats = collect($parts)->map(fn ($p) => $p->groupByRaw('1'))->reduce(fn ($all, $p) => $all ? $all->unionAll($p) : $p)->get();
        } else {
            $stats = $this->joined($floor)
                ->selectRaw("l.kind, sum(case when {$where} then 1 else 0 end) as n, {$totals}", [...$binds, ...$totalBinds])->groupBy('l.kind')->get();
        }

        $counts = [];
        foreach (array_keys(config('audit.kinds')) as $k) {
            $counts[$k] = (int) $stats->where('kind', $k)->sum('n');
        }
        $todayN = (int) $stats->sum('today');
        $todayPeople = (int) $stats->sum('today_people');
        $total = $kind ? $counts[$kind] : array_sum($counts);

        $newest = fn (Builder $log, string $kindSql, array $kindBinds) => $log
            ->whereRaw($where, $binds)
            ->when($kind, fn ($b) => $b->whereRaw("{$kindSql} = ?", [...$kindBinds, $kind]))
            ->orderByDesc('l.created_at')->orderByDesc('l.id')->limit($per + 1);
        $page = $this->joined($floor, $q === '' ? $newest : null)
            ->whereRaw($where, $binds)
            ->when($kind, fn ($b) => $b->where('l.kind', $kind))
            ->orderByDesc('l.created_at')->orderBy('l.src')->orderByDesc('l.id')
            ->limit($per + 1)
            ->select(['l.*', 'u.name as uname', 'u.email as uemail', 'ro.name as role', 'c.name as cname', 'r.ticket_no']);
        // the long columns come last, for the rows on the page only: with them in `joined`, a search copied every entry whole (QA-14)
        $rows = DB::query()->fromSub($page, 'p')
            ->leftJoin('activity_logs as al', fn ($j) => $j->on('al.id', '=', 'p.id')->where('p.src', 'a'))
            ->leftJoin('request_events as re', fn ($j) => $j->on('re.id', '=', 'p.id')->where('p.src', 'r'))
            ->orderByDesc('p.created_at')->orderBy('p.src')->orderByDesc('p.id')
            ->get(['p.*', 're.note', 're.from_stage', 're.to_stage', DB::raw('coalesce(al.meta, re.meta) as meta')]);

        return response()->json([
            'rows' => $rows->take($per)->map(fn ($e) => $this->row($e))->values(),
            'more' => $rows->count() > $per,
            'total' => $total,
            'counts' => $counts,
            'totals' => ['today' => $todayN, 'people' => $todayPeople, 'system' => $todayN - $todayPeople, 'week' => (int) $stats->whereIn('kind', ['users', 'roles', 'settings'])->sum('week')],
        ]);
    }

    /** GET /api/logs/people (logs.view): the people the Who list offers, 2 queries. Everyone with an account, turned off or not. */
    public function people(): JsonResponse
    {
        return response()->json(['people' => DB::table('users')->orderBy('name')->orderBy('id')->get(['id', 'name'])]);
    }

    /** One entry as the screen shows it. */
    private function row(object $e): array
    {
        $meta = is_string($e->meta) ? (json_decode($e->meta, true) ?: []) : [];
        $isUser = in_array($e->actor_type, ['user', 'staff'], true);
        [$changes, $details] = $this->changes($meta, $e);

        return [
            'entry' => strtoupper($e->src).'-'.$e->id,
            'at' => Carbon::parse($e->created_at)->toIso8601String(),
            'who' => [
                'type' => $e->actor_type === 'system' ? 'system' : ($isUser || $e->actor_type === 'customer' ? 'person' : 'guest'),
                'name' => $isUser ? $e->uname : ($e->actor_type === 'customer' ? $e->cname : null),
                'role' => $isUser ? $e->role : ($e->actor_type === 'customer' ? 'Customer' : null),
                'email' => $isUser ? $e->uemail : null,
            ],
            'action' => config('audit.labels')[$e->action] ?? Str::ucfirst(str_replace(['.', '_'], ' ', $e->action)),
            'kind' => $e->kind,
            'request' => $e->request_id ? ['id' => (int) $e->request_id, 'ticket' => $e->ticket_no] : null,
            'note' => $e->note,
            'changes' => $changes,
            'details' => $details,
        ];
    }

    /**
     * The Before / After table and the other details of an entry, from its `meta` (`before` and `after`, a value or a list of values)
     * and, for a request event, the stage move. Values are shown as text; nothing secret is ever put in a log row (docs/rules.md).
     *
     * @return array{0: list<array{string, string, string}>, 1: list<array{string, string}>}
     */
    private function changes(array $meta, object $e): array
    {
        $changes = [];
        if (array_key_exists('before', $meta) || array_key_exists('after', $meta)) {
            [$b, $a] = [$meta['before'] ?? null, $meta['after'] ?? null];
            if (is_array($b) || is_array($a)) {
                foreach (array_unique([...array_keys((array) $b), ...array_keys((array) $a)]) as $k) {
                    $changes[] = [(string) $k, $this->text($b[$k] ?? null), $this->text($a[$k] ?? null)];
                }
            } else {
                $changes[] = [(string) ($meta['key'] ?? $meta['permission'] ?? 'Value'), $this->text($b), $this->text($a)];
            }
        }
        if ($e->from_stage !== null || $e->to_stage !== null) {
            $changes[] = ['Stage', $this->text($e->from_stage), $this->text($e->to_stage)];
        }

        // key and permission name the row of the Before / After table, so they are not repeated as details
        $skip = $changes && array_key_exists('before', $meta) ? ['before', 'after', 'key', 'permission'] : ['before', 'after'];
        $details = [];
        foreach ($meta as $k => $v) {
            if (! in_array($k, $skip, true) && count($details) < 10) {
                $details[] = [(string) $k, $this->text($v)];
            }
        }

        return [$changes, $details];
    }

    private function text(mixed $v): string
    {
        return match (true) {
            $v === null => '–',
            is_bool($v) => $v ? 'On' : 'Off',
            is_scalar($v) => Str::limit((string) $v, 300),
            default => Str::limit((string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 300),
        };
    }
}
