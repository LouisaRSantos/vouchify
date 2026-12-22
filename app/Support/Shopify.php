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
            try {
                $r = Http::asForm()->timeout(20)->post('https://'.$this->shop().'/admin/oauth/access_token', [
                    'grant_type' => 'client_credentials',
                    'client_id' => config('services.shopify.client_id'),
                    'client_secret' => config('services.shopify.client_secret'),
                ]);
            } catch (ConnectionException) {
                throw new ShopifyException('Could not reach Shopify to sign in.');
            }

            return $r->json('access_token') ?: throw new ShopifyException("Shopify sign-in failed (HTTP {$r->status()}).");
        });
    }

    /** @return array<string, mixed> the response's `data` */
    public function graphql(string $query, array $variables = []): array
    {
        $send = function (string $token) use ($query, $variables): Response {
            return Http::withHeaders(['X-Shopify-Access-Token' => $token])->timeout(20)
                ->post('https://'.$this->shop().'/admin/api/'.config('services.shopify.api_version').'/graphql.json', ['query' => $query, 'variables' => $variables]);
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

    /** The shop's name. A read that proves the token and the shop address work (Settings, Test). */
    public function shopName(): string
    {
        return (string) ($this->graphql('{ shop { name } }')['shop']['name'] ?? throw new ShopifyException('Shopify gave no shop name.'));
    }

    /** The discount code's node id (gid) when the code already exists, else null. */
    public function findCode(string $code): ?string
    {
        return $this->graphql('query($code: String!) { codeDiscountNodeByCode(code: $code) { id } }', ['code' => $code])['codeDiscountNodeByCode']['id'] ?? null;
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
        )['nodes'] ?? [];

        $out = [];
        foreach ($nodes as $n) {
            if (isset($n['id'])) {
                $out[$n['id']] = (int) ($n['codeDiscount']['asyncUsageCount'] ?? 0);
            }
        }

        return $out;
    }

    /** The name (for example #12345) of the newest order that used the code, null when none is found yet. */
    public function orderNameByCode(string $code): ?string
    {
        $nodes = $this->graphql(
            'query($q: String!) { orders(first: 1, sortKey: CREATED_AT, reverse: true, query: $q) { nodes { name } } }',
            ['q' => 'discount_code:"'.addcslashes($code, '"\\').'"'],
        )['orders']['nodes'] ?? [];

        return $nodes[0]['name'] ?? null;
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
        )['customers'] ?? [];

        return ['nodes' => $c['nodes'] ?? [], 'next' => ($c['pageInfo']['hasNextPage'] ?? false) ? $c['pageInfo']['endCursor'] : null];
    }

    /** The customer's Shopify ID (digits, as text) found by email, null when there is none. Never a number. */
    public function customerIdByEmail(string $email): ?string
    {
        $nodes = $this->graphql('query($q: String!) { customers(first: 5, query: $q) { nodes { id email } } }', ['q' => 'email:"'.addcslashes($email, '"\\').'"'])['customers']['nodes'] ?? [];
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
        )['discountCodeBasicCreate'] ?? [];

        if ($r['userErrors'] ?? null) {
            throw new ShopifyException('Shopify refused the code: '.mb_substr(collect($r['userErrors'])->pluck('message')->implode('; '), 0, 300));
        }

        return $r['codeDiscountNode']['id'] ?? throw new ShopifyException('Shopify answered without a code id.');
    }

    /** Delete a discount (used to clean up the live test code only). */
    public function deleteCode(string $nodeId): void
    {
        $r = $this->graphql('mutation($id: ID!) { discountCodeDelete(id: $id) { deletedCodeDiscountId userErrors { message } } }', ['id' => $nodeId])['discountCodeDelete'] ?? [];
        if ($r['userErrors'] ?? null) {
            throw new ShopifyException('Shopify refused the delete: '.collect($r['userErrors'])->pluck('message')->implode('; '));
        }
    }
}
