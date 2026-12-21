<?php

namespace Tests\Feature;

use App\Jobs\RefreshShopifyCustomers;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\SyncRun;
use App\Support\Shopify;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Tests never reach Shopify: every call is faked, and a stray call fails the test (docs/shopify.md). */
class RefreshShopifyCustomersTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> the variables of every customers call */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shopify' => ['shop' => 'test-shop', 'client_id' => 'id', 'client_secret' => 'secret', 'api_version' => '2026-10']]);
        Http::preventStrayRequests();
    }

    private function node(string $id, ?string $email, string $first = 'Ana', string $last = 'Cruz', string $at = '2026-12-01T00:00:00Z', ?string $company = null): array
    {
        return ['id' => "gid://shopify/Customer/{$id}", 'email' => $email, 'firstName' => $first, 'lastName' => $last,
            'updatedAt' => $at, 'defaultAddress' => $company ? ['company' => $company] : null];
    }

    /** @param list<list<array<string, mixed>>> $pages one list of customers per call; every page but the last has a next page */
    private function fakeShopify(array $pages, int $status = 200): void
    {
        $i = 0;
        Http::fake(function (Request $req) use ($pages, $status, &$i) {
            if (str_contains($req->url(), 'oauth/access_token')) {
                return Http::response(['access_token' => 'tok']);
            }
            $this->calls[] = $req->data()['variables'];
            if ($status !== 200) {
                return Http::response([], $status);
            }
            $nodes = $pages[min($i, count($pages) - 1)];
            $more = $i < count($pages) - 1;
            $i++;

            return Http::response(['data' => ['customers' => ['nodes' => $nodes, 'pageInfo' => ['hasNextPage' => $more, 'endCursor' => "c{$i}"]]]]);
        });
    }

    private function refresh(): bool
    {
        return app(RefreshShopifyCustomers::class)->handle(app(Shopify::class));
    }

    public function test_adds_a_new_customer_with_the_id_as_text(): void
    {
        $this->fakeShopify([[$this->node('9929405431999', 'Ana@Shop.PH', company: 'STORE-12')]]);

        $this->refresh();

        $c = Customer::sole();
        $this->assertSame('9929405431999', $c->shopify_customer_id);
        $this->assertSame('ana@shop.ph', $c->email);
        $this->assertSame(['Ana Cruz', 'Ana', 'Cruz', 'STORE-12'], [$c->name, $c->first_name, $c->last_name, $c->store_code]);
        $this->assertNotNull($c->synced_at);
        $this->assertSame(['seen' => 1, 'added' => 1, 'linked' => 0, 'updated' => 0, 'unchanged' => 0, 'no_email' => 0, 'conflicts' => 0, 'pages' => 1], SyncRun::sole()->counts);
    }

    public function test_links_a_customer_staff_filed_earlier_by_email(): void
    {
        Customer::create(['email' => 'ana@shop.ph', 'name' => 'Typed Name']);
        $this->fakeShopify([[$this->node('11', 'ana@shop.ph')]]);

        $this->refresh();

        $c = Customer::sole();
        $this->assertSame('11', $c->shopify_customer_id);
        $this->assertSame(['Ana Cruz', 'Ana', 'Cruz'], [$c->name, $c->first_name, $c->last_name]); // Shopify's name replaces the typed one
    }

    public function test_updates_a_row_that_has_the_id_and_does_not_duplicate(): void
    {
        Customer::forceCreate(['email' => 'old@shop.ph', 'name' => 'Old', 'shopify_customer_id' => '11']);
        $this->fakeShopify([[$this->node('11', 'new@shop.ph', 'Ana', 'Reyes')]]);

        $this->refresh();

        $c = Customer::sole();
        $this->assertSame(['new@shop.ph', 'Ana Reyes'], [$c->email, $c->name]);
    }

    public function test_name_falls_back_to_email_and_store_code_is_null_without_a_company(): void
    {
        $this->fakeShopify([[$this->node('1', 'a@x.ph', '', '')]]);

        $this->refresh();

        $c = Customer::sole();
        $this->assertSame('a@x.ph', $c->name);
        $this->assertNull($c->first_name);
        $this->assertNull($c->store_code);
    }

    public function test_a_changed_store_code_updates_the_row(): void
    {
        Customer::forceCreate(['email' => 'a@x.ph', 'name' => 'Ana Cruz', 'first_name' => 'Ana', 'last_name' => 'Cruz', 'shopify_customer_id' => '1']);
        $this->fakeShopify([[$this->node('1', 'a@x.ph', company: 'MAD-7')]]);

        $this->refresh();

        $this->assertSame('MAD-7', Customer::sole()->store_code);
        $this->assertSame(1, SyncRun::sole()->counts['updated']);
    }

    public function test_skips_no_email_and_counts_a_clash_without_failing(): void
    {
        Customer::forceCreate(['email' => 'taken@x.ph', 'name' => 'Other', 'shopify_customer_id' => '99']);
        $this->fakeShopify([[$this->node('1', null), $this->node('2', 'taken@x.ph')]]);

        $this->refresh();

        $this->assertSame(1, Customer::count());
        $this->assertSame('99', Customer::sole()->shopify_customer_id);
        $run = SyncRun::sole();
        $this->assertSame('done', $run->status);
        $this->assertSame([1, 1], [$run->counts['no_email'], $run->counts['conflicts']]);
    }

    public function test_running_twice_changes_nothing_the_second_time(): void
    {
        $this->fakeShopify([[$this->node('1', 'a@x.ph')]]);

        $this->refresh();
        $this->refresh();

        $this->assertSame(1, Customer::count());
        $this->assertSame(1, SyncRun::latest('id')->first()->counts['unchanged']);
    }

    public function test_the_watermark_moves_and_the_next_run_asks_only_for_newer_changes(): void
    {
        $this->fakeShopify([[$this->node('1', 'a@x.ph', at: '2026-12-02T03:04:05Z')]]);

        $this->refresh();
        $this->refresh();

        $this->assertSame('2026-12-02T03:04:05Z', Setting::find('shopify_customers_since')->value);
        $this->assertNull($this->calls[0]['q']);
        $this->assertSame("updated_at:>='2026-12-02T03:04:05Z'", $this->calls[1]['q']);
    }

    public function test_stops_at_the_page_cap_and_says_more_is_waiting(): void
    {
        $pages = [];
        for ($i = 1; $i <= 12; $i++) {
            $pages[] = [$this->node((string) $i, "c{$i}@x.ph", at: sprintf('2026-12-01T00:00:%02dZ', $i))];
        }
        $this->fakeShopify($pages);

        $more = $this->refresh();

        $this->assertTrue($more);
        $this->assertSame(RefreshShopifyCustomers::PAGES, Customer::count());
        $this->assertSame('2026-12-01T00:00:10Z', Setting::find('shopify_customers_since')->value);
    }

    public function test_a_shopify_failure_is_recorded_and_changes_nothing(): void
    {
        $this->fakeShopify([[]], status: 500);

        $this->assertFalse($this->refresh());

        $run = SyncRun::sole();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('500', $run->error);
        $this->assertSame(0, Customer::count());
        $this->assertNull(Setting::find('shopify_customers_since'));
    }
}
