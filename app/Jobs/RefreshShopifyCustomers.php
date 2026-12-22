<?php

namespace App\Jobs;

use App\Models\Setting;
use App\Models\SyncRun;
use App\Support\Shopify;
use App\Support\ShopifyException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps a local copy of the Shopify customer list (docs/rules.md, Customers). Runs from the scheduler every night,
 * inline, only reads Shopify, and is safe to run twice. It reads customers changed since the watermark (setting
 * `shopify_customers_since`), PAGES pages of 250 at most a run, and for each one:
 *  - a row with that Shopify ID is updated (name, first and last name, store code = the default address's company, email);
 *  - else a row with that email (filed by staff earlier) gets the ID and Shopify's names;
 *  - else a new row is added.
 * A customer with no email is skipped. A clash (the email belongs to a row with another Shopify ID) leaves both alone and
 * is counted. Nothing is ever deleted. The watermark moves after each page, so a failed or capped run resumes there.
 * Returns true when more is waiting (the artisan command loops on it).
 * Queries: 1 settings, then per page 2 reads, 1 insert and a write per changed row, plus 1 watermark write.
 * ponytail: if more than PAGES x 250 customers share one updatedAt (a bulk import) the watermark cannot pass them.
 */
class RefreshShopifyCustomers
{
    public const PAGES = 10;

    public function handle(Shopify $shopify): bool
    {
        $since = Setting::find('shopify_customers_since')?->value;
        $run = SyncRun::create(['type' => 'shopify_customers', 'status' => 'running', 'started_at' => now()]);
        $c = ['seen' => 0, 'added' => 0, 'linked' => 0, 'updated' => 0, 'unchanged' => 0, 'no_email' => 0, 'conflicts' => 0, 'pages' => 0];
        $cursor = null;

        try {
            do {
                $page = $shopify->customersPage($cursor, $since);
                $cursor = $page['next'];
                $c['pages']++;

                if ($page['nodes']) {
                    $this->apply($page['nodes'], $c);
                    Setting::updateOrCreate(['key' => 'shopify_customers_since'], ['value' => end($page['nodes'])['updatedAt']]);
                }
            } while ($cursor && $c['pages'] < self::PAGES);
        } catch (Throwable $e) {
            // ShopifyException messages are safe to store; anything else gets only its class, never connection details
            $run->update(['status' => 'failed', 'finished_at' => now(), 'counts' => $c, 'error' => $e instanceof ShopifyException ? $e->getMessage() : class_basename($e)]);

            return false;
        }

        $run->update(['status' => 'done', 'finished_at' => now(), 'counts' => $c]);

        return $cursor !== null;
    }

    /** @param list<array<string, mixed>> $nodes */
    private function apply(array $nodes, array &$c): void
    {
        $rows = [];
        foreach ($nodes as $n) {
            $c['seen']++;
            $email = mb_strtolower(trim((string) ($n['email'] ?? '')));
            if ($email === '') {
                $c['no_email']++;

                continue;
            }
            $id = preg_replace('/\D/', '', $n['id']); // digits only, kept as text
            $first = mb_strtoupper(trim((string) $n['firstName'])); // names are stored in capitals
            $last = mb_strtoupper(trim((string) $n['lastName']));
            $store = trim((string) ($n['defaultAddress']['company'] ?? ''));
            $rows[$id] = ['id' => $id, 'email' => $email, 'name' => mb_substr(trim("{$first} {$last}") ?: mb_strtoupper($email), 0, 150),
                'first_name' => mb_substr($first, 0, 100) ?: null, 'last_name' => mb_substr($last, 0, 100) ?: null, 'store_code' => mb_substr($store, 0, 100) ?: null];
        }
        if (! $rows) {
            return;
        }

        $byId = DB::table('customers')->whereIn('shopify_customer_id', array_keys($rows))->get()->keyBy('shopify_customer_id');
        $byEmail = DB::table('customers')->whereIn('email', array_column($rows, 'email'))->get()->keyBy('email');
        $now = now();
        $new = [];
        $taken = [];

        foreach ($rows as $r) {
            if ($mine = $byId->get($r['id'])) {
                $emailFree = $r['email'] === $mine->email || ! $byEmail->has($r['email']);
                $want = ['name' => $r['name'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'store_code' => $r['store_code'],
                    'email' => $emailFree ? $r['email'] : $mine->email];
                $emailFree || $c['conflicts']++;
                if ($want == array_intersect_key((array) $mine, $want)) {
                    $c['unchanged']++;
                } else {
                    DB::table('customers')->where('id', $mine->id)->update($want + ['synced_at' => $now, 'updated_at' => $now]);
                    $c['updated']++;
                }
            } elseif ($row = $byEmail->get($r['email'])) {
                if ($row->shopify_customer_id !== null) {
                    $c['conflicts']++;
                } else {
                    DB::table('customers')->where('id', $row->id)->update(['shopify_customer_id' => $r['id'], 'name' => $r['name'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'store_code' => $r['store_code'], 'synced_at' => $now, 'updated_at' => $now]);
                    $c['linked']++;
                }
            } elseif (isset($taken[$r['email']])) {
                $c['conflicts']++;
            } else {
                $taken[$r['email']] = true;
                $new[] = ['shopify_customer_id' => $r['id'], 'email' => $r['email'], 'name' => $r['name'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'store_code' => $r['store_code'], 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now];
                $c['added']++;
            }
        }

        $new && DB::table('customers')->insert($new);
    }
}
