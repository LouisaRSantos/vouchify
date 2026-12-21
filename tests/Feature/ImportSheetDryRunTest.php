<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\User;
use App\Models\VoucherRequest;
use App\Support\GoogleSheet;
use Database\Seeders\IssueTypeSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ImportSheetDryRunTest extends TestCase
{
    use RefreshDatabase;

    private string $csv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IssueTypeSeeder::class);

        Schema::connection('erp')->create('net_delivered', function (Blueprint $t) {
            $t->id();
            $t->string('dr_no', 50);
            $t->decimal('dr_ret_pcs', 18, 6)->nullable();
            $t->decimal('dr_ret_amount', 18, 6)->nullable();
        });
        // VICBDR0000029531: two SKUs, 126 + 24 = 150 pieces, amounts added together.
        DB::connection('erp')->table('net_delivered')->insert([
            ['dr_no' => 'VICBDR0000029531', 'dr_ret_pcs' => 126, 'dr_ret_amount' => '1000.50'],
            ['dr_no' => 'VICBDR0000029531', 'dr_ret_pcs' => 24, 'dr_ret_amount' => '200.25'],
            ['dr_no' => 'MADBDR0000004902', 'dr_ret_pcs' => 10, 'dr_ret_amount' => '99.00'],
            ['dr_no' => 'DDSDR0000024662', 'dr_ret_pcs' => 0, 'dr_ret_amount' => '0'],
        ]);

        Customer::create(['email' => 'known@example.com', 'name' => 'Known']);
        User::factory()->create(['email' => 'as@example.com']);

        $head = 'Ticket Number,Email,Type of Concern,SI Number,Total Egg in Pcs,Unit,Checker Status,Approval Status,Approved Amount,Account Specialist';
        $rows = [
            'RTV-1,known@example.com,RETURNED BREAKAGES,VICBDR0000029531,150,PC,Endorse,Approved,"1,200.75",as@example.com', // all fine
            'RTV-2,known@example.com,Breakages,MADBDR0000004902,9,PC,Endorse,Approved,50.00,ghost@example.com',            // pieces, amount, AS
            'RTV-3,stranger@example.com,MYSTERY,MADBDR0000099999,1,PC,,,,',                                                      // email, type, DR not in BOS
            'RTV-4,known@example.com,Others,DDSDR0000024662,1,PC,,,,',                                                    // no returns
            'RTV-5,known@example.com,Others,MADBDR0000004902,10,PC,,,,',                                                  // DR on two rows
            'RTV-6,known@example.com,Others,273638,1,PC,,,,',                                                             // an old plain SI number
        ];
        $this->csv = tempnam(sys_get_temp_dir(), 'sheet');
        config(['sheets.report' => $this->csv.'.report']);
        file_put_contents($this->csv, $head."\n".implode("\n", $rows)."\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->csv);
        @unlink($this->csv.'.report');
        parent::tearDown();
    }

    public function test_reports_every_problem_and_writes_nothing(): void
    {
        Http::fake();
        $before = [Customer::count(), User::count(), VoucherRequest::count(), IssueType::count()];

        $this->assertMaxQueries(4, fn () => $this->artisan('vouchify:import-sheet', ['--dry-run' => true, '--file' => $this->csv])
            ->expectsOutputToContain('6 rows read.')
            ->assertSuccessful());

        $h = fopen(config('sheets.report'), 'r');
        $report = [];
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) {
            $report[] = implode('|', $r);
        }
        fclose($h);
        foreach ([
            'pieces differ from BOS|3|RTV-2|MADBDR0000004902|sheet 9, BOS 10',
            'approved amount differs from BOS by over 1 peso|3|RTV-2|MADBDR0000004902|sheet 50.00, BOS 99.00',
            'si_number is not a DR number|7|RTV-6|273638|273638',
            'account specialist matches no user|3|RTV-2',
            'email not in customers|4|RTV-3',
            'type_of_concern matches no issue type|4|RTV-3',
            'DR not in BOS|4|RTV-3',
            'DR has no returns in BOS|5|RTV-4',
            'DR on more than one row|3|RTV-2',
            'DR on more than one row|6|RTV-5',
        ] as $line) {
            $this->assertContains(true, array_map(fn ($l) => str_starts_with($l, $line), $report), $line);
        }
        // The two-SKU DR is clean: 126 + 24 = 150 pieces and 1,200.75 in amount.
        $this->assertSame([], array_filter($report, fn ($l) => str_contains($l, '|RTV-1|')));
        $this->assertSame($before, [Customer::count(), User::count(), VoucherRequest::count(), IssueType::count()]);
        Http::assertNothingSent();
    }

    public function test_reads_the_live_sheet_through_the_service_account(): void
    {
        config(['sheets.id' => 'abc', 'sheets.key_file' => $this->fakeKey()]);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
            'sheets.googleapis.com/*' => Http::response(['values' => [['Ticket Number', 'Customer ID'], ['RTV-9', '917283645102']]]),
        ]);

        $this->assertSame([['ticket_number' => 'RTV-9', 'customer_id' => '917283645102']], (new GoogleSheet)->rows());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'sheets.googleapis.com') && str_contains($r->url(), 'Form%20Responses') && $r->hasHeader('Authorization', 'Bearer tok'));
    }

    private function fakeKey(): string
    {
        $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf'; // Windows PHP cannot find its config by itself
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048] + (is_file($cnf) ? ['config' => $cnf] : [])), $pem, null, is_file($cnf) ? ['config' => $cnf] : []);
        $path = tempnam(sys_get_temp_dir(), 'key');
        file_put_contents($path, json_encode(['client_email' => 'x@y.iam', 'private_key' => $pem]));

        return $path;
    }
}
