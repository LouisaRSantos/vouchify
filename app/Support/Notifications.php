<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\User;
use App\Models\VoucherRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The bell (slice 27a, docs/rules.md, Notifications). A notification is never stored: it is a `request_events` row, read
 * through the person's own view of requests. Only the read marker is stored (users.notes_read_at, notes_read_ids).
 * Who hears what is decided here, by permission, never by role name: the three lists are in `kinds()`.
 */
class Notifications
{
    public const DAYS = 6;

    public const LIMIT = 20;

    private const KEEP_IDS = 50;

    /** What a customer hears (slice 35). `approved` is left out: `code_created` follows it, and only then is there a code to crack. */
    private const CUSTOMER = ['filed', 'returned', 'endorsed', 'code_created', 'code_used', 'rejected', 'covered', 'photo_asked'];

    /**
     * The event actions this person hears, or [] when they have no bell. By permission, never by role name:
     *  - endorse, not every: an account specialist (27a), who sees only their own requests;
     *  - approve and every, not endorse: Logistics (27b), who hears what is endorsed to it;
     *  - endorse and every: the admin (27c), who hears the union of the two without RA starts and approvals (the Dashboard shows those).
     *
     * @return list<string>
     */
    public static function kinds(User|Customer $user): array
    {
        $can = fn (string $code) => $user->hasPermission($code);
        if (! $can('requests.view')) {
            return [];
        }
        if ($user instanceof Customer) { // slice 35: the Customer role's permission decides, never the role name
            return self::CUSTOMER;
        }
        if ($can('requests.endorse') && ! $can('requests.every')) {
            return ['filed', 'fixed', 'sent_back', 'approved'];
        }
        if ($can('requests.approve') && $can('requests.every') && ! $can('requests.endorse')) {
            return ['endorsed'];
        }
        if ($can('requests.endorse') && $can('requests.every')) {
            return ['filed', 'fixed', 'endorsed', 'sent_back'];
        }

        return [];
    }

    public static function enabled(User|Customer $user): bool
    {
        return self::kinds($user) !== [];
    }

    /**
     * The newest notifications, one query. Never about the person's own action; only requests they may see.
     *
     * @return array{items: list<array<string, mixed>>, unread: int}
     */
    public static function list(User|Customer $user): array
    {
        $kinds = self::kinds($user);
        if (! $kinds) {
            return ['items' => [], 'unread' => 0];
        }

        $cutoff = now()->subDays(self::DAYS);
        $readAt = $user->notes_read_at ? Carbon::parse($user->notes_read_at) : null;
        $readIds = array_map('intval', json_decode($user->notes_read_ids ?? '[]', true) ?: []);

        $rows = $user instanceof Customer ? self::customerRows($user, $cutoff) : DB::table('request_events as e')
            ->join('voucher_requests as r', 'r.id', '=', 'e.request_id')
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')
            ->leftJoin('issue_types as it', 'it.id', '=', 'r.issue_type_id')
            ->whereNull('r.deleted_at')
            ->where('e.created_at', '>=', $cutoff)
            ->whereIn('e.action', $kinds)
            ->whereRaw("not (e.actor_type = 'staff' and e.actor_id = ?)", [$user->id])
            // whoever sees every request hears every request; anyone else only their own (and the unassigned RA ones)
            ->when(! $user->hasPermission('requests.every'), fn ($q) => $q->where(VoucherRequest::mine($user->id, 'r.')))
            // an endorsement: only the latest one of a request (a request sent back and endorsed again is one notice), and
            // none once the request is closed (rejected, covered): nothing is left for the person to do
            ->when(in_array('endorsed', $kinds, true), fn ($q) => $q
                ->whereRaw("(e.action != 'endorsed' or e.id = (select max(x.id) from request_events x where x.request_id = e.request_id and x.action = 'endorsed'))")
                ->whereRaw("not (e.action = 'endorsed' and r.stage in ('rejected', 'covered'))"))
            // the admin's list holds both the filings and the endorsements: it leaves out RA starts and an endorsement that has been approved since
            ->when(in_array('filed', $kinds, true) && in_array('endorsed', $kinds, true), fn ($q) => $q
                ->whereRaw("not (e.action = 'filed' and r.source = 'ra')")
                ->whereRaw("not (e.action = 'endorsed' and r.stage in ('approved', 'issued', 'used'))"))
            ->orderByDesc('e.id')
            ->limit(self::LIMIT)
            ->get(['e.id', 'e.action', 'e.actor_type', 'e.note', 'e.meta', 'e.created_at', 'r.id as request_id', 'r.ticket_no', 'r.pcs_claimed', 'r.source', 'r.stage', 'c.name as customer', 'it.name as issue']);

        $items = [];
        foreach ($rows as $e) {
            $at = Carbon::parse($e->created_at);
            $items[] = [
                'id' => (int) $e->id,
                'request_id' => (int) $e->request_id,
                'at' => $at->toIso8601String(),
                'unread' => $at->gt($readAt ?? $cutoff) && ! in_array((int) $e->id, $readIds, true),
                ...($user instanceof Customer ? self::customerWords($e) : self::words($e)),
            ];
        }

        return ['items' => $items, 'unread' => count(array_filter($items, fn ($i) => $i['unread']))];
    }

    /** Mark everything read, or one event. Returns nothing: the screen already knows. 1 query. */
    public static function markRead(User|Customer $user, ?int $id): void
    {
        $ids = array_map('intval', json_decode($user->notes_read_ids ?? '[]', true) ?: []);

        DB::table($user->getTable())->where('id', $user->id)->update($id === null
            ? ['notes_read_at' => now(), 'notes_read_ids' => null]
            : ['notes_read_ids' => json_encode(array_slice(array_values(array_unique([...$ids, $id])), -self::KEEP_IDS))]);
    }

    /**
     * A customer's notifications (slice 35), one query: their own requests (not deleted, not imported), never their own action,
     * the latest endorsement only. The voucher is joined for the amount, its status and the order. Nothing from BOS or staff leaves.
     */
    private static function customerRows(Customer $c, Carbon $cutoff): Collection
    {
        return DB::table('request_events as e')
            ->join('voucher_requests as r', 'r.id', '=', 'e.request_id')
            ->join('issue_types as it', 'it.id', '=', 'r.issue_type_id')
            ->leftJoin('vouchers as v', 'v.request_id', '=', 'r.id')
            ->where('r.customer_id', $c->id)
            ->whereNull('r.deleted_at')
            ->where('r.source', '<>', 'import')
            ->where('e.created_at', '>=', $cutoff)
            ->whereIn('e.action', self::CUSTOMER)
            ->whereRaw("not (e.actor_type = 'customer' and e.actor_id = ?)", [$c->id])
            ->whereRaw("(e.action != 'endorsed' or e.id = (select max(x.id) from request_events x where x.request_id = e.request_id and x.action = 'endorsed'))")
            ->orderByDesc('e.id')
            ->limit(self::LIMIT)
            ->get(['e.id', 'e.action', 'e.note', 'e.meta', 'e.created_at', 'r.id as request_id', 'r.ticket_no', 'r.pcs_claimed', 'r.dr_no', 'r.stage',
                'r.source', 'r.ra_confirmed_at', 'it.name as issue', 'v.amount', 'v.status as voucher', 'v.used_order_name', 'v.code']);
    }

    /**
     * The customer's words (slice 35, the prototype's customer branch of notes()). `action` is open (the request) or crack (Home's reveal).
     *
     * @return array{tone: string, icon: string, title: string, sub: string, action: string}
     */
    private static function customerWords(object $e): array
    {
        $t = $e->ticket_no;
        $peso = fn ($v) => '₱'.number_format((float) $v, 2); // display only; the amount stays a string everywhere else
        $meta = json_decode($e->meta ?? 'null', true) ?? [];
        $open = fn (string $tone, string $icon, string $title, string $sub) => compact('tone', 'icon', 'title', 'sub') + ['action' => 'open'];

        return match ($e->action) {
            'filed' => $open('', 'requests', "We started {$t} for you", "{$e->pcs_claimed} pcs, ".mb_strtolower($e->issue)." on {$e->dr_no}. "
                .($e->source === 'ra' && $e->stage === 'filed' && $e->ra_confirmed_at === null ? 'Please check the details and confirm.' : 'Nothing for you to do.')),
            'returned' => $e->stage === 'returned'
                ? $open('w', 'reasons', "{$t} needs a fix", $e->note ?: 'Open it to see what to change.')
                : $open('', 'reasons', "{$t} was returned to you", 'You’ve already sent it again.'),
            'endorsed' => $open('', 'as', "{$t} passed the first check", match ($e->stage) {
                'endorsed' => 'Logistics is checking the delivery record.',
                'approved', 'issued', 'used' => 'Logistics approved it too.',
                default => 'It needs another look before Logistics.',
            }),
            'code_created' => $e->voucher === 'used'
                ? $open('g', 'vouchers', 'Your '.$peso($e->amount).' voucher is ready', 'You’ve used this one.')
                : ['tone' => 'g', 'icon' => 'vouchers', 'title' => 'Your '.$peso($e->amount).' voucher is ready', 'sub' => 'Crack your egg to get the code.', 'action' => 'crack'],
            'code_used' => $open('', 'bag', ($meta['order'] ?? $e->used_order_name) ? 'Voucher used on order '.($meta['order'] ?? $e->used_order_name) : 'Voucher used',
                $peso($meta['amount'] ?? $e->amount).', '.($meta['code'] ?? $e->code)),
            'rejected' => $open('w', 'reasons', "{$t} was closed", $e->note ?: 'Open it to see why.'),
            'photo_asked' => $e->stage === 'filed'
                ? $open('w', 'reasons', "{$t} needs a photo", 'Open it to add one.')
                : $open('', 'reasons', "We asked for a photo on {$t}", 'It has moved on since.'),
            default => $open('', 'reasons', "{$t} was closed", 'Another request covers this delivery.'), // covered
        };
    }

    /**
     * The words of one notification: tone ('' orange, w coral, g green), icon key, title, detail.
     *
     * @return array{tone: string, icon: string, title: string, sub: string}
     */
    private static function words(object $e): array
    {
        $ticket = $e->ticket_no;
        $what = "{$e->pcs_claimed} pcs, ".mb_strtolower($e->issue);
        $amount = json_decode($e->meta ?? 'null', true)['amount'] ?? null;
        $peso = $amount !== null ? ' · ₱'.number_format((float) $amount, 2) : ''; // display only; the amount stays a string everywhere else

        return match (true) {
            // Logistics (27b): the words follow where the request is now
            $e->action === 'endorsed' && $e->stage === 'endorsed' => ['tone' => '', 'icon' => 'logistics', 'title' => 'Ready for a DR check', 'sub' => "{$ticket} · {$e->customer} · {$what}"],
            $e->action === 'endorsed' && in_array($e->stage, ['approved', 'issued', 'used'], true) => ['tone' => 'g', 'icon' => 'peso', 'title' => "{$ticket} is approved", 'sub' => "{$e->customer} · {$what}"],
            $e->action === 'endorsed' => ['tone' => '', 'icon' => 'reasons', 'title' => "{$ticket} went back for a fix", 'sub' => "{$e->customer} · {$what}"],
            $e->action === 'filed' && $e->source === 'ra' => ['tone' => '', 'icon' => 'ras', 'title' => "New from RA: {$e->customer}", 'sub' => "{$ticket} · {$e->pcs_claimed} pcs"],
            $e->action === 'filed' => ['tone' => '', 'icon' => 'requests', 'title' => "New request from {$e->customer}", 'sub' => "{$ticket} · {$what}"],
            $e->action === 'fixed' => ['tone' => '', 'icon' => 'requests', 'title' => "{$e->customer} fixed {$ticket}", 'sub' => $what],
            $e->action === 'sent_back' => ['tone' => 'w', 'icon' => 'reasons', 'title' => "Logistics returned {$ticket}", 'sub' => $e->note ?: 'It is back with you.'],
            $e->actor_type === 'system' => ['tone' => '', 'icon' => 'bolt', 'title' => "{$ticket} was auto validated", 'sub' => $e->customer.$peso],
            default => ['tone' => 'g', 'icon' => 'peso', 'title' => "{$ticket} was approved", 'sub' => $e->customer.$peso],
        };
    }
}
