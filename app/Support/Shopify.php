<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The Shopify Admin GraphQL API (docs/shopify.md). Jobs only: never call it inside a page or JSON request.
 * The access token lasts about 24 h and is cached for 23 h; a 401 fetches a new one once and retries once.
 * Every failure is a ShopifyException with a message that is safe to store (never a secret).
 */
class Shopify
{
    private const TOKEN_KEY = 'shopify:token';

    /** The request the next calls are about, for the API log (set by a job with about()). */
    private ?int $requestId = null;

    public function about(?int $requestId): static
    {
        $this->requestId = $requestId;

        return $this;
    }

    private function shop(): string
    {
        $shop = (string) config('services.shopify.shop');

        return str_contains($shop, '.') ? $shop : "{$shop}.myshopify.com";
    }

    private function token(bool $fresh = false): string
    {
        if ($fresh) {
            Cache::forget(self::TOKEN_KEY);
        }

        return Cache::remember(self::TOKEN_KEY, now()->addHours(23), function () {
            $t = hrtime(true);
            $body = ['grant_type' => 'client_credentials', 'client_id' => config('services.shopify.client_id'), 'client_secret' => config('services.shopify.client_secret')];
            try {
                $r = Http::asForm()->timeout(20)->post('https://'.$this->shop().'/admin/oauth/access_token', $body);
            } catch (ConnectionException) {
                ApiLog::record('shopify', 'Get access key', 'POST /admin/oauth/access_token', null, ApiLog::ms($t), false, $body, ['error' => 'Could not reach Shopify.']);

                throw new ShopifyException('Could not reach Shopify to sign in.');
            }
            ApiLog::record('shopify', 'Get access key', 'POST /admin/oauth/access_token', $r->status(), ApiLog::ms($t), (bool) $r->json('access_token'), $body,
                ['http' => $r->status(), 'access_token' => $r->json('access_token') ? 'issued' : null, 'expires_in' => $r->json('expires_in')]);

            return $r->json('access_token') ?: throw new ShopifyException("Shopify sign-in failed (HTTP {$r->status()}).");
        });
    }

    /** @return array<string, mixed> the response's `data` */
    public function graphql(string $query, array $variables = [], string $call = 'Shopify call'): array
    {
        $path = '/admin/api/'.config('services.shopify.api_version').'/graphql.json';
        // Every HTTP attempt is one api_logs row. A 200 that carries userErrors counts as failed.
        $send = function (string $token) use ($query, $variables, $call, $path): Response {
            $t = hrtime(true);
            try {
                $r = Http::withHeaders(['X-Shopify-Access-Token' => $token])->timeout(20)->post('https://'.$this->shop().$path, ['query' => $query, 'variables' => $variables ?: new \stdClass]); // {} not []: Shopify refuses an empty list
            } catch (ConnectionException $e) {
                ApiLog::record('shopify', $call, "POST {$path} · {$call}", null, ApiLog::ms($t), false, $variables, ['error' => 'Could not reach Shopify.'], $this->requestId);

                throw $e;
            }
            [$summary, $ok] = $this->summary($r);
            ApiLog::record('shopify', $call, "POST {$path} · {$call}", $r->status(), ApiLog::ms($t), $ok, $variables, $summary, $this->requestId);

            return $r;
        };

        try {
            $r = $send($this->token());
            if ($r->status() === 401) {
                $r = $send($this->token(fresh: true));
            }
        } catch (ConnectionException) {
            throw new ShopifyException('Could not reach Shopify.');
        }

        if ($r->failed()) {
            throw new ShopifyException("Shopify answered HTTP {$r->status()}.");
        }
        if ($errors = $r->json('errors')) {
            throw new ShopifyException('Shopify: '.mb_substr(json_encode($errors), 0, 300));
        }

        return $r->json('data') ?? [];
    }

    /**
     * What the API log keeps of an answer: the status, any errors, and for the rest only how many rows came back (never the rows:
     * a customers page holds 250 people). @return array{0: array<string, mixed>, 1: bool} the summary and whether the call worked
     */
    private function summary(Response $r): array
    {
        $out = ['http' => $r->status()];
        $ok = $r->successful() && ! $r->json('errors');
        if ($errors = $r->json('errors')) {
            $out['errors'] = $errors;
        }
        foreach ((array) $r->json('data') as $key => $v) {
            if (is_array($v) && ! empty($v['userErrors'])) {
                $ok = false;
            }
            $out[$key] = is_array($v) && array_key_exists('nodes', $v) ? count($v['nodes']).' rows' : (is_array($v) && array_is_list($v) && $v ? count($v).' rows' : $v);
        }

        return [$out, $ok];
    }

    /**
     * The shop's name and the scopes this app holds now. A read that proves the token and the shop address work (Settings, Test);
     * the scopes tell Settings whether Shopify gives every order (`read_all_orders`) or only the last 60 days.
     *
     * @return array{name: string, scopes: list<string>}
     */
    public function shopInfo(): array
    {
        $d = $this->graphql('{ shop { name } currentAppInstallation { accessScopes { handle } } }', [], 'Get shop name');

        return [
            'name' => (string) ($d['shop']['name'] ?? throw new ShopifyException('Shopify gave no shop name.')),
            'scopes' => array_column($d['currentAppInstallation']['accessScopes'] ?? [], 'handle'),
        ];
    }

    /**
     * The code as it stands in Shopify, null when it does not exist: whose it is, what it is worth and whether it was used, so that a code
     * made by hand is never handed to the wrong customer (docs/shopify.md, Vouchers). What cannot be read comes back null.
     *
     * @return array{id: string, status: ?string, used: ?int, amount: ?string, customers: ?list<string>}|null customers: their Shopify IDs, as text
     */
    public function findCode(string $code): ?array
    {
        $node = $this->graphql(
            'query($code: String!) { codeDiscountNodeByCode(code: $code) { id codeDiscount { ... on DiscountCodeBasic { status asyncUsageCount
                context { ... on DiscountCustomers { customers { id } } } customerGets { value { ... on DiscountAmount { amount { amount } } } } } } } }',
            ['code' => $code],
            'Find voucher code',
        )['codeDiscountNodeByCode'] ?? null;
        if (! isset($node['id'])) {
            return null;
        }
        $d = $node['codeDiscount'] ?? [];
        $amount = $d['customerGets']['value']['amount']['amount'] ?? null;
        $customers = $d['context']['customers'] ?? null;

        return [
            'id' => $node['id'],
            'status' => $d['status'] ?? null,
            'used' => $d['asyncUsageCount'] ?? null,
            'amount' => is_string($amount) && preg_match('/^\d+(\.\d+)?$/', $amount) ? $amount : null,
            'customers' => $customers === null ? null : array_map(fn ($c) => preg_replace('/\D/', '', $c['id']), $customers),
        ];
    }

    /**
     * How many times each code was used, for up to 100 discount node ids in one read (docs/shopify.md, Used or not).
     * An id Shopify no longer knows is left out of the answer.
     *
     * @param  list<string>  $nodeIds
     * @return array<string, int> node id => asyncUsageCount
     */
    public function usageByIds(array $nodeIds): array
    {
        $nodes = $this->graphql(
            'query($ids: [ID!]!) { nodes(ids: $ids) { ... on DiscountCodeNode { id codeDiscount { ... on DiscountCodeBasic { asyncUsageCount } } } } }',
            ['ids' => array_values($nodeIds)],
            'Sync voucher usage',
        )['nodes'] ?? [];

        $out = [];
        foreach ($nodes as $n) {
            if (isset($n['id'])) {
                $out[$n['id']] = (int) ($n['codeDiscount']['asyncUsageCount'] ?? 0);
            }
        }

        return $out;
    }

    /**
     * The name (for example #12345) of the newest order that used each code, for up to 25 codes in one read. A code with no order yet is left out.
     *
     * @param  list<string>  $codes
     * @return array<string, string> code => order name
     */
    public function orderNamesByCodes(array $codes): array
    {
        $vars = $asks = [];
        foreach (array_values($codes) as $i => $code) {
            $vars["q{$i}"] = 'discount_code:"'.addcslashes($code, '"\\').'"';
            $asks[] = "o{$i}: orders(first: 1, sortKey: CREATED_AT, reverse: true, query: \$q{$i}) { nodes { name } }";
        }
        $data = $this->graphql('query('.implode(', ', array_map(fn ($v) => "\${$v}: String!", array_keys($vars))).') { '.implode(' ', $asks).' }', $vars, 'Find orders of codes');

        $out = [];
        foreach (array_values($codes) as $i => $code) {
            if ($name = $data["o{$i}"]['nodes'][0]['name'] ?? null) {
                $out[$code] = $name;
            }
        }

        return $out;
    }

    /**
     * One page of Shopify customers, oldest change first (docs/shopify.md, Customers). `$since` (an ISO time) keeps only
     * customers changed at or after it. Read only.
     *
     * @return array{nodes: list<array<string, mixed>>, next: ?string} next is the following page's cursor, null at the end
     */
    public function customersPage(?string $after = null, ?string $since = null): array
    {
        $c = $this->graphql(
            'query($after: String, $q: String) { customers(first: 250, after: $after, sortKey: UPDATED_AT, query: $q) { nodes { id email firstName lastName updatedAt defaultAddress { company } } pageInfo { hasNextPage endCursor } } }',
            ['after' => $after, 'q' => $since ? "updated_at:>='{$since}'" : null],
            'Refresh customers',
        )['customers'] ?? [];

        return ['nodes' => $c['nodes'] ?? [], 'next' => ($c['pageInfo']['hasNextPage'] ?? false) ? $c['pageInfo']['endCursor'] : null];
    }

    /** What the order copy keeps of each order (docs/vouchify-phase1.md, orders): nothing personal. */
    private const ORDER_FIELDS = 'id name createdAt updatedAt cancelledAt displayFinancialStatus displayFulfillmentStatus customer { id }
        currentSubtotalPriceSet { shopMoney { amount } } currentTotalDiscountsSet { shopMoney { amount } } currentTotalPriceSet { shopMoney { amount } }
        lineItems(first: 15) { nodes { title sku quantity originalUnitPriceSet { shopMoney { amount } } } }
        fulfillments(first: 5) { createdAt status }';

    /**
     * One page of orders, oldest change first (docs/shopify.md, Orders): those changed at or after `$since` (an ISO time). Read only.
     *
     * @return array{nodes: list<array<string, mixed>>, next: ?string} next is the following page's cursor, null at the end
     */
    public function ordersPage(?string $after, string $since): array
    {
        return $this->orders($after, 'UPDATED_AT', false, "updated_at:>='{$since}'", 'Sync orders');
    }

    /**
     * One page of older orders, newest first (the history fill, docs/rules.md, Orders): placed at or before `$before` and, when given,
     * at or after `$from` (ISO times). Past 60 days only with `read_all_orders`. Read only.
     *
     * @return array{nodes: list<array<string, mixed>>, next: ?string}
     */
    public function olderOrdersPage(?string $after, ?string $before, ?string $from): array
    {
        $q = implode(' AND ', array_filter([$before ? "created_at:<='{$before}'" : null, $from ? "created_at:>='{$from}'" : null]));

        return $this->orders($after, 'CREATED_AT', true, $q ?: null, 'Fill older orders');
    }

    /** @return array{nodes: list<array<string, mixed>>, next: ?string} */
    private function orders(?string $after, string $sort, bool $reverse, ?string $q, string $call): array
    {
        $o = $this->graphql(
            "query(\$after: String, \$q: String, \$reverse: Boolean) { orders(first: 50, after: \$after, sortKey: {$sort}, reverse: \$reverse, query: \$q) {
                nodes { ".self::ORDER_FIELDS.' } pageInfo { hasNextPage endCursor } } }',
            ['after' => $after, 'q' => $q, 'reverse' => $reverse],
            $call,
        )['orders'] ?? [];

        return ['nodes' => $o['nodes'] ?? [], 'next' => ($o['pageInfo']['hasNextPage'] ?? false) ? $o['pageInfo']['endCursor'] : null];
    }

    /** The customer's Shopify ID (digits, as text) found by email, null when there is none. Never a number. */
    public function customerIdByEmail(string $email): ?string
    {
        $nodes = $this->graphql('query($q: String!) { customers(first: 5, query: $q) { nodes { id email } } }', ['q' => 'email:"'.addcslashes($email, '"\\').'"'], 'Find customer')['customers']['nodes'] ?? [];
        foreach ($nodes as $n) {
            if (strcasecmp((string) $n['email'], $email) === 0) {
                return preg_replace('/\D/', '', $n['id']);
            }
        }

        return null;
    }

    /**
     * Create the voucher (docs/shopify.md, Vouchers): a fixed peso amount off, one customer, one use, once per
     * customer, no minimum, combines with order discounts, no end date (unless $endsAt, for the live test).
     * Returns the new node id (gid). A non-empty userErrors is a failure.
     */
    public function createCode(string $code, string $amount, string $customerId, ?string $endsAt = null): string
    {
        $r = $this->graphql(
            'mutation($d: DiscountCodeBasicInput!) { discountCodeBasicCreate(basicCodeDiscount: $d) { codeDiscountNode { id } userErrors { field message } } }',
            ['d' => [
                'title' => $code,
                'code' => $code,
                'startsAt' => now()->toIso8601String(),
                'endsAt' => $endsAt,
                'context' => ['customers' => ['add' => ["gid://shopify/Customer/{$customerId}"]]],
                'customerGets' => ['value' => ['discountAmount' => ['amount' => $amount, 'appliesOnEachItem' => false]], 'items' => ['all' => true]],
                'usageLimit' => 1,
                'appliesOncePerCustomer' => true,
                'combinesWith' => ['orderDiscounts' => true, 'productDiscounts' => false, 'shippingDiscounts' => false],
            ]],
            'Create voucher',
        )['discountCodeBasicCreate'] ?? [];

        if ($r['userErrors'] ?? null) {
            throw new ShopifyException('Shopify refused the code: '.mb_substr(collect($r['userErrors'])->pluck('message')->implode('; '), 0, 300));
        }

        return $r['codeDiscountNode']['id'] ?? throw new ShopifyException('Shopify answered without a code id.');
    }

    /** Delete a discount (used to clean up the live test code only). */
    public function deleteCode(string $nodeId): void
    {
        $r = $this->graphql('mutation($id: ID!) { discountCodeDelete(id: $id) { deletedCodeDiscountId userErrors { message } } }', ['id' => $nodeId], 'Delete voucher')['discountCodeDelete'] ?? [];
        if ($r['userErrors'] ?? null) {
            throw new ShopifyException('Shopify refused the delete: '.collect($r['userErrors'])->pluck('message')->implode('; '));
        }
    }
}
