<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerBosCode;
use App\Models\IssueType;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BackfillBosCodesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IssueTypeSeeder::class);
        Schema::connection('erp')->create('net_delivered', function (Blueprint $t) {
            $t->id();
            $t->string('dr_no', 50);
            $t->string('dr_cust_no', 50)->nullable();
        });
    }

    private function bos(string $dr, ?string $code): void
    {
        DB::connection('erp')->table('net_delivered')->insert(['dr_no' => $dr, 'dr_cust_no' => $code]);
    }

    private function imported(string $email, string $dr, string $source = 'import'): Customer
    {
        $c = Customer::firstOrCreate(['email' => $email], ['name' => $email]);
        VoucherRequest::create([
            'ticket_no' => 'T-'.$dr.$c->id, 'customer_id' => $c->id, 'dr_no' => $dr, 'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-18',
            'pcs_claimed' => 1, 'source' => $source, 'stage' => 'filed',
            'issue_type_id' => IssueType::where('code', 'returned_breakages')->value('id'),
        ]);

        return $c;
    }

    public function test_codes_come_from_the_imported_drs_and_a_second_run_changes_nothing(): void
    {
        $maria = $this->imported('maria@example.com', 'MADBDR1');
        $this->imported('maria@example.com', 'MADBDR2');
        $this->bos('MADBDR1', 'CUST1');
        $this->bos('MADBDR1', 'CUST1'); // a second SKU line of the same DR
        $this->bos('MADBDR2', 'CUST2'); // a second branch of the same customer
        $this->imported('lost@example.com', '273638'); // an SI number, not in BOS
        $this->imported('new@example.com', 'MADBDR9', 'customer'); // not imported: ignored
        $this->bos('MADBDR9', 'CUST9');

        $this->assertMaxQueries(5, fn () => $this->artisan('vouchify:backfill-bos-codes')->assertSuccessful());

        $this->assertSame(['CUST1', 'CUST2'], CustomerBosCode::orderBy('bos_cust_no')->pluck('bos_cust_no')->all());
        $code = CustomerBosCode::firstWhere('bos_cust_no', 'CUST1');
        $this->assertSame([$maria->id, 'history', null, false], [$code->customer_id, $code->source, $code->confirmed_at, $code->is_mother]);

        $this->artisan('vouchify:backfill-bos-codes')->assertSuccessful();
        $this->assertSame(2, CustomerBosCode::count());
    }

    public function test_a_clash_and_a_dr_with_two_codes_are_not_written(): void
    {
        $this->imported('a@example.com', 'MADBDR1');
        $this->imported('b@example.com', 'MADBDR2');
        $this->bos('MADBDR1', 'SHARED');
        $this->bos('MADBDR2', 'SHARED'); // one code, two customers
        $this->imported('c@example.com', 'MADBDR3');
        $this->bos('MADBDR3', 'X1');
        $this->bos('MADBDR3', 'X2'); // one DR, two codes

        $this->artisan('vouchify:backfill-bos-codes')->assertSuccessful();

        $this->assertSame(0, CustomerBosCode::count());
    }

    public function test_a_code_an_admin_already_set_is_kept(): void
    {
        $maria = $this->imported('maria@example.com', 'MADBDR1');
        $other = Customer::create(['email' => 'o@example.com', 'name' => 'O']);
        CustomerBosCode::create(['customer_id' => $other->id, 'bos_cust_no' => 'CUST1', 'source' => 'manual', 'confirmed_at' => now()]);
        $this->bos('MADBDR1', 'CUST1');

        $this->artisan('vouchify:backfill-bos-codes')->assertSuccessful();

        $this->assertSame([$other->id, 'manual'], [CustomerBosCode::sole()->customer_id, CustomerBosCode::sole()->source]);
    }
}
