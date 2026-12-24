<?php

namespace Tests\Feature;

use App\Support\ApiLog;
use App\Support\Shopify;
use App\Support\ShopifyException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The API log (slice 24a): one row per call, masked, summarised, and never able to break the call. Shopify is always faked. */
class ApiLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopify' => ['shop' => 'test-shop', 'client_id' => 'my-client-id', 'client_secret' => 'my-client-secret', 'api_version' => '2026-10']]);
        Http::preventStrayRequests();
    }

    private function fake(array $graphql, int $status = 200): void
    {
        Http::fake(fn (Request $r) => str_contains($r->url(), 'oauth/access_token')
            ? Http::response(['access_token' => 'shpat_supersecret', 'expires_in' => 86399])
            : Http::response($graphql, $status));
    }

    public function test_a_call_and_its_token_are_logged_without_secrets(): void
    {
        $this->fake(['data' => ['codeDiscountNodeByCode' => ['id' => 'gid://shopify/DiscountCodeNode/9']]]);

        $this->assertSame('gid://shopify/DiscountCodeNode/9', app(Shopify::class)->about(42)->findCode('MAD004902')['id']);

        $rows = DB::table('api_logs')->orderBy('id')->get();
        $this->assertSame(['Get access key', 'Find voucher code'], $rows->pluck('call')->all());
        $this->assertSame(['shopify', 'shopify'], $rows->pluck('system')->all());
        $this->assertTrue($rows->every(fn ($r) => $r->ok && $r->status_code === 200));
        $this->assertSame(42, $rows[1]->request_id);
        $this->assertNull($rows[0]->request_id);
        $this->assertStringContainsString('POST /admin/api/2026-10/graphql.json', $rows[1]->endpoint);

        $all = $rows->map(fn ($r) => $r->request.$r->response)->implode('');
        foreach (['my-client-id', 'my-client-secret', 'shpat_supersecret'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        $this->assertStringContainsString('"client_secret":"•••"', $rows[0]->request);
    }

    public function test_a_200_with_user_errors_counts_as_failed_and_the_customer_id_is_masked(): void
    {
        $this->fake(['data' => ['discountCodeBasicCreate' => ['codeDiscountNode' => null, 'userErrors' => [['field' => ['x'], 'message' => 'Customer selection contains invalid customer ids']]]]]);

        try {
            app(Shopify::class)->createCode('MAD004902', '120.00', '9929405431999');
            $this->fail('A refusal must throw.');
        } catch (ShopifyException) {
        }

        $row = DB::table('api_logs')->where('call', 'Create voucher')->first();
        $this->assertSame(200, $row->status_code);
        $this->assertFalse((bool) $row->ok);
        $this->assertStringContainsString('invalid customer ids', $row->response);
        $this->assertStringContainsString('gid://shopify/Customer/•••', $row->request);
        $this->assertStringNotContainsString('9929405431999', $row->request);
    }

    public function test_an_unreachable_shopify_is_a_failed_row_with_no_secret(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host test-shop.myshopify.com'));

        try {
            app(Shopify::class)->findCode('X');
            $this->fail('An unreachable Shopify must throw.');
        } catch (ShopifyException) {
        }

        $row = DB::table('api_logs')->first();
        $this->assertSame('Get access key', $row->call);
        $this->assertFalse((bool) $row->ok);
        $this->assertNull($row->status_code);
        $this->assertStringNotContainsString('my-client-secret', $row->request);
        $this->assertStringNotContainsString('myshopify.com', (string) $row->response);
    }

    public function test_a_customers_page_keeps_a_row_count_never_the_customers(): void
    {
        $this->fake(['data' => ['customers' => ['nodes' => [['id' => 'gid://shopify/Customer/1', 'email' => 'ana@example.com'], ['id' => 'gid://shopify/Customer/2', 'email' => 'bo@example.com']], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'c']]]]);

        app(Shopify::class)->customersPage();

        $row = DB::table('api_logs')->where('call', 'Refresh customers')->first();
        $this->assertStringContainsString('2 rows', $row->response);
        $this->assertStringNotContainsString('ana@example.com', $row->response);
    }

    public function test_an_http_error_is_a_failed_row_and_still_throws(): void
    {
        $this->fake(['errors' => 'Throttled'], 429);

        $this->expectException(ShopifyException::class);
        try {
            app(Shopify::class)->findCode('X');
        } finally {
            $row = DB::table('api_logs')->where('call', 'Find voucher code')->first();
            $this->assertSame(429, $row->status_code);
            $this->assertFalse((bool) $row->ok);
        }
    }

    public function test_a_logged_call_costs_one_insert(): void
    {
        $this->fake(['data' => ['codeDiscountNodeByCode' => null]]);
        Cache::put('shopify:token', 'tok', now()->addHour());

        $this->assertMaxQueries(1, fn () => app(Shopify::class)->findCode('X'));
        $this->assertSame(1, DB::table('api_logs')->count());
    }

    public function test_a_log_that_cannot_be_written_never_breaks_the_call(): void
    {
        $this->fake(['data' => ['codeDiscountNodeByCode' => ['id' => 'n1']]]);
        Schema::drop('api_logs');

        $this->assertSame('n1', app(Shopify::class)->findCode('X')['id']);
    }

    public function test_run_logs_a_success_and_a_failure_with_only_the_class(): void
    {
        $this->assertSame(7, ApiLog::run('erp', 'Check DR', 'SELECT 1', ['dr_count' => 1], fn () => 7, fn ($n) => ['rows' => $n], 5));
        $ok = DB::table('api_logs')->first();
        $this->assertSame(['erp', 'Check DR', 5, 1], [$ok->system, $ok->call, $ok->request_id, $ok->ok]);
        $this->assertNull($ok->status_code);
        $this->assertSame('{"rows":7}', $ok->response);

        try {
            ApiLog::run('email', 'Send voucher email', 'SMTP', null, fn () => throw new \RuntimeException('Connection to mail.example.com:465 refused'));
            $this->fail('The failure must be thrown again.');
        } catch (\RuntimeException) {
        }
        $bad = DB::table('api_logs')->where('system', 'email')->first();
        $this->assertFalse((bool) $bad->ok);
        $this->assertSame('{"error":"RuntimeException"}', $bad->response);
    }

    public function test_mask_and_the_4kb_cut(): void
    {
        $this->assertSame(
            ['client_secret' => '•••', 'nested' => ['Authorization' => '•••', 'to' => 'a@b.c'], 'gid' => 'gid://shopify/Customer/•••', 'n' => 3],
            ApiLog::mask(['client_secret' => 'abc', 'nested' => ['Authorization' => 'Bearer x', 'to' => 'a@b.c'], 'gid' => 'gid://shopify/Customer/123', 'n' => 3]),
        );

        ApiLog::record('shopify', 'Big', '/x', 200, 1, true, ['q' => str_repeat('é', 6000)], null);
        $row = DB::table('api_logs')->first();
        $this->assertLessThanOrEqual(4200, strlen($row->request));
        $this->assertTrue(json_decode($row->request, true)['truncated']);
        $this->assertNull($row->response);
    }
}
