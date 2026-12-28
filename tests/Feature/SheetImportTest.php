<?php

namespace Tests\Feature;

use App\Jobs\CheckDrInErp;
use App\Jobs\CreateShopifyVoucher;
use App\Models\Customer;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use App\Support\SheetImporter;
use App\Support\Shopify;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SheetImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEAD = ['ticket_number', 'submission_date', 'email', 'name', 'customer_id', 'type_of_concern', 'order_reference', 'si_number', 'si_date',
        'checker_status', 'approval_status', 'account_specialist', 'approver_email', 'total_egg_in_pcs', 'approved_amount', 'voucher_code', 'discount_codeid',
        'discount_created_at', 'approval_date', 'endorsement_date', 'rtm_remarks', 'last_sync_check'];

    private string $csv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
        config(['sheets.report' => sys_get_temp_dir().'/unused.csv']);
        $this->csv = tempnam(sys_get_temp_dir(), 'sheet');
        $this->write([
            // approved, with a Shopify code: issued, one voucher, new customer, two new inactive users
            ['RTV-A', '2026-11-16 3:46:23', 'new@example.com', 'New One', '917283645102', 'RETURNED BREAKAGES', 'CRS1', 'VICBDR0000029531', '11/16/2026', 'Endorse', 'Approved', 'as@x.com', 'lg@x.com', '150', '1,200.75', 'VIC029531', 'gid://shopify/DiscountCodeNode/1', '2026-11-20 10:00:00', '2026-11-20 09:00:00', '2026-11-17 09:00:00', '', 'a'],
            // approved but no Shopify code: stays approved, no voucher
            ['RTV-B', '2026-11-16 4:00:00', 'new@example.com', 'New One', '917283645102', 'UN-SERVED', 'CRS2', 'MADBDR0000004902', '11/16/2026', 'Endorse', 'Approved', 'as@x.com', 'lg@x.com', '10', '99.00', 'MAD004902', '', '', '', '', '', 'a'],
            // the AS returned it to the customer
            ['RTV-C', '2026-11-17 1:00:00', 'new@example.com', '', '', 'UNDERWEIGHT', '', 'DDSDR0000000001', '11/17/2026', 'Return To Maker', 'Pending', 'as@x.com', '', '5', '', '', '', '', '', '', 'Wrong DR', 'a'],
            // Logistics sent it back to the AS
            ['RTV-D', '2026-11-17 2:00:00', 'new@example.com', '', '', 'WRONG SKU DELIVERED', '', 'DDSDR0000000002', '11/17/2026', 'Pending', 'Return to Maker', 'as@x.com', '', '5', '', '', '', '', '', '', '', 'a'],
            // pending at the AS, and endorsed waiting for Logistics
            ['RTV-E', '2026-11-18 1:00:00', 'new@example.com', '', '', 'RETURNED BREAKAGES', '', 'DDSDR0000000003', '11/18/2026', 'Pending', 'Pending', '', '', '5', '', '', '', '', '', '', '', 'a'],
            ['RTV-F', '2026-11-18 2:00:00', 'new@example.com', '', '', 'RETURNED BREAKAGES', '', 'DDSDR0000000004', '11/18/2026', 'Endorse', 'Pending', 'as@x.com', '', '5', '', '', '', '', '', '', '', 'a'],
            // an old row with a plain SI number, approved with a code
            ['RTV-G', '2024-11-16 3:46:23', 'new@example.com', '', '', 'RETURNED BREAKAGES', '', '273638', '11/16/2024', 'Endorse', 'Approved', 'as@x.com', 'lg@x.com', '20', '1113.65', 'SDQ273638', 'gid://shopify/DiscountCodeNode/2', '2024-11-21 15:53:14', '', '', '', 'a'],
            // the same DR as RTV-A: its own request, but no second voucher
            ['RTV-H', '2026-11-19 1:00:00', 'new@example.com', '', '', 'RETURNED BREAKAGES', '', 'VICBDR0000029531', '11/19/2026', 'Endorse', 'Approved', 'as@x.com', 'lg@x.com', '150', '1200.75', 'VIC029531X', 'gid://shopify/DiscountCodeNode/3', '', '', '', '', 'a'],
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->csv);
        parent::tearDown();
    }

    private function write(array $rows, array $head = self::HEAD): void
    {
        $h = fopen($this->csv, 'w');
        fputcsv($h, $head, ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($h, $r, ',', '"', '');
        }
        fclose($h);
    }

    private function run_(): void
    {
        $this->artisan('vouchify:import-sheet', ['--file' => $this->csv])->assertSuccessful();
    }

    public function test_maps_stages_vouchers_customers_and_users(): void
    {
        Http::fake();
        Mail::fake();
        $this->run_();

        $stage = VoucherRequest::pluck('stage', 'ticket_no')->all();
        $this->assertSame(['RTV-A' => 'issued', 'RTV-B' => 'approved', 'RTV-C' => 'returned', 'RTV-D' => 'filed',
            'RTV-E' => 'filed', 'RTV-F' => 'endorsed', 'RTV-G' => 'issued', 'RTV-H' => 'approved'], $stage);

        $a = VoucherRequest::where('ticket_no', 'RTV-A')->first();
        $this->assertSame('import', $a->source);
        $this->assertSame('1200.75', $a->amount_approved);
        $this->assertSame(150, $a->pcs_claimed);
        $this->assertSame('2026-11-16', $a->dr_date->toDateString());
        $this->assertSame('2026-11-16 11:46:23', $a->created_at->format('Y-m-d H:i:s'));
        $this->assertSame(IssueType::where('code', 'returned_breakages')->value('id'), $a->issue_type_id);
        $this->assertSame(IssueType::where('code', 'underweight')->value('id'), VoucherRequest::where('ticket_no', 'RTV-C')->value('issue_type_id'));
        $this->assertSame('Wrong DR', VoucherRequest::where('ticket_no', 'RTV-C')->value('remarks'));

        // vouchers: A and G only. H shares A's DR, B has no Shopify code.
        $this->assertSame(['SDQ273638', 'VIC029531'], Voucher::orderBy('code')->pluck('code')->all());
        $v = Voucher::where('code', 'VIC029531')->first();
        $this->assertSame(['active', '1200.75', 'gid://shopify/DiscountCodeNode/1'], [$v->status, $v->amount, $v->shopify_discount_id]);
        $this->assertNull($v->emailed_at);

        // the customer is made once, the Shopify ID kept as text
        $this->assertSame(1, Customer::count());
        $this->assertSame('917283645102', Customer::first()->shopify_customer_id);

        // the people are inactive users with a role
        $as = User::where('email', 'as@x.com')->first();
        $this->assertFalse($as->is_active);
        $this->assertSame('account_specialist', DB::table('roles')->where('id', $as->role_id)->value('code'));
        $this->assertSame('logistics', DB::table('roles')->where('id', User::where('email', 'lg@x.com')->value('role_id'))->value('code'));
        $this->assertSame($as->id, $a->account_specialist_id);
        $this->assertSame($as->id, $a->endorsed_by);

        // one imported event each, nothing mailed, no Shopify call
        $this->assertSame(8, RequestEvent::where('action', 'imported')->count());
        $this->assertStringContainsString('no_dr', (string) RequestEvent::where('request_id', VoucherRequest::where('ticket_no', 'RTV-G')->value('id'))->value('note'));
        $this->assertStringContainsString('voucher_not_created', (string) RequestEvent::where('request_id', VoucherRequest::where('ticket_no', 'RTV-H')->value('id'))->value('note'));
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_a_disapproved_row_is_rejected_never_approved(): void
    {
        // with an amount, a code and a discount id in the row, as if it had been approved
        $this->write([['RTV-X', '2026-11-16 3:46:23', 'new@example.com', 'New One', '', 'RETURNED BREAKAGES', 'CRS1', 'VICBDR0000029531', '11/16/2026',
            'Endorse', 'Disapproved', 'as@x.com', 'lg@x.com', '150', '1200.75', 'VIC029531', 'gid://shopify/DiscountCodeNode/1', '', '2026-11-20 09:00:00', '', '', 'a']]);
        $this->run_();

        $r = VoucherRequest::where('ticket_no', 'RTV-X')->first();
        $this->assertSame(['rejected', null, null, null], [$r->stage, $r->approved_by, $r->approved_at, $r->amount_approved]);
        $this->assertSame(0, Voucher::count());
    }

    /** Rewrites cells of the sheet, by ticket. */
    private function edit(array $changes): void
    {
        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), file($this->csv, FILE_IGNORE_NEW_LINES));
        $col = array_flip($rows[0]);
        foreach (array_slice($rows, 1, preserve_keys: true) as $i => $r) {
            foreach ($changes[$r[$col['ticket_number']]] ?? [] as $name => $value) {
                $rows[$i][$col[$name]] = $value;
            }
        }
        $this->write(array_slice($rows, 1), $rows[0]);
    }

    public function test_the_sheet_never_takes_a_request_backwards(): void
    {
        $this->run_();
        $amounts = fn () => VoucherRequest::orderBy('ticket_no')->pluck('amount_approved', 'ticket_no')->all();
        $before = [VoucherRequest::orderBy('ticket_no')->pluck('stage', 'ticket_no')->all(), $amounts(), Voucher::orderBy('id')->pluck('amount')->all()];

        // an approval and its voucher, an approval with no code, an endorsement and a return are all set back to pending
        $pending = ['checker_status' => 'Pending', 'approval_status' => 'Pending', 'approved_amount' => ''];
        $this->edit(['RTV-A' => $pending, 'RTV-B' => $pending, 'RTV-C' => $pending, 'RTV-F' => $pending, 'RTV-G' => ['approved_amount' => '']]);
        $this->run_();

        $this->assertSame($before, [VoucherRequest::orderBy('ticket_no')->pluck('stage', 'ticket_no')->all(), $amounts(), Voucher::orderBy('id')->pluck('amount')->all()]);
        $f = VoucherRequest::where('ticket_no', 'RTV-F')->first();
        $this->assertNotNull($f->endorsed_by);
        $this->assertSame('Updated from the old sheet (it says To verify; kept as Logistics)', RequestEvent::where('request_id', $f->id)->where('action', 'sheet_updated')->value('note'));

        // Logistics sending it back is a real step, not a slip
        $this->edit(['RTV-F' => ['checker_status' => 'Endorse', 'approval_status' => 'Return to Maker']]);
        $this->run_();
        $this->assertSame('filed', $f->fresh()->stage);
    }

    public function test_keeps_the_code_of_the_row_and_the_bos_amount(): void
    {
        $this->run_();
        $this->assertSame('MAD004902', DB::table('voucher_requests')->where('ticket_no', 'RTV-B')->value('sheet_code'));

        // copied before the code was kept: filled on the next run, with no history line and no other change
        DB::table('voucher_requests')->update(['sheet_code' => null]);
        $events = RequestEvent::count();
        $this->run_();
        $this->assertSame('MAD004902', DB::table('voucher_requests')->where('ticket_no', 'RTV-B')->value('sheet_code'));
        $this->assertNull(DB::table('voucher_requests')->where('ticket_no', 'RTV-E')->value('sheet_code'));
        $this->assertSame($events, RequestEvent::count());

        DB::table('voucher_requests')->where('ticket_no', 'RTV-E')->update(['erp_status' => 'ok', 'amount_computed' => '99.50']);
        $this->edit(['RTV-E' => ['checker_status' => 'Endorse']]);
        $this->run_();
        $this->assertSame(['endorsed', '99.50'], array_values(VoucherRequest::where('ticket_no', 'RTV-E')->first()->only('stage', 'amount_computed')));
    }

    public function test_the_filing_time_is_gmt_in_the_sheet_and_manila_here(): void
    {
        $this->write([['RTV-T', '2026-11-16 18:30:00', 'new@example.com', 'New One', '', 'RETURNED BREAKAGES', '', 'DDSDR0000000009', '11/16/2026', 'Endorse', 'Pending', 'as@x.com', '', '5', '', '', '', '', '', '2026-11-17 09:00:00', '', 'a']]);
        $this->run_();
        $r = VoucherRequest::where('ticket_no', 'RTV-T')->sole();
        $this->assertSame(['2026-11-17 02:30:00', '2026-11-17 09:00:00'], [$r->created_at->format('Y-m-d H:i:s'), (string) $r->endorsed_at]);

        // the requests copied before this was known are moved once; Vouchify's own are not
        $own = $r->replicate()->forceFill(['ticket_no' => 'RTV-OWN', 'source' => 'customer', 'created_at' => '2026-11-16 18:30:00']);
        $own->save();
        VoucherRequest::whereKey($r->id)->update(['created_at' => '2026-11-16 18:30:00']);
        $migration = require database_path('migrations/2026_12_28_000001_move_imported_requests_to_manila_time.php');
        $migration->up();
        $this->assertSame('2026-11-17 02:30:00', $r->refresh()->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-16 18:30:00', $own->refresh()->created_at->format('Y-m-d H:i:s'));
        $migration->down();
        $this->assertSame('2026-11-16 18:30:00', $r->refresh()->created_at->format('Y-m-d H:i:s'));
    }

    public function test_a_second_run_changes_nothing_and_a_changed_row_updates(): void
    {
        $this->run_();
        $counts = [VoucherRequest::count(), RequestEvent::count(), Voucher::count(), User::count(), Customer::count()];
        $stamp = VoucherRequest::where('ticket_no', 'RTV-E')->value('updated_at');

        Carbon::setTestNow(now()->addHour());
        try {
            $this->assertMaxQueries(7, fn () => $this->run_()); // reads 5, the run's row 2

            $this->assertSame($counts, [VoucherRequest::count(), RequestEvent::count(), Voucher::count(), User::count(), Customer::count()]);
            $this->assertEquals($stamp, VoucherRequest::where('ticket_no', 'RTV-E')->value('updated_at'));

            // the old script only rewrote its sync stamp: still nothing. Then the AS endorses RTV-E in the old form.
            $rows = array_map('str_getcsv', file($this->csv, FILE_IGNORE_NEW_LINES));
            $col = array_flip($rows[0]);
            foreach ($rows as $i => &$r) {
                if ($r[$col['ticket_number']] === 'RTV-E') {
                    $r[$col['last_sync_check']] = 'later';
                }
            }
            unset($r);
            $this->write(array_slice($rows, 1));
            $this->run_();
            $this->assertSame($counts, [VoucherRequest::count(), RequestEvent::count(), Voucher::count(), User::count(), Customer::count()]);

            foreach ($rows as $i => &$r) {
                if ($r[$col['ticket_number']] === 'RTV-E') {
                    $r[$col['checker_status']] = 'Endorse';
                }
            }
            unset($r);
            $this->write(array_slice($rows, 1));
            $this->run_();
        } finally {
            Carbon::setTestNow();
        }

        $e = VoucherRequest::where('ticket_no', 'RTV-E')->first();
        $this->assertSame('endorsed', $e->stage);
        $ev = RequestEvent::where('request_id', $e->id)->where('action', 'sheet_updated')->first();
        $this->assertSame(['filed', 'endorsed'], [$ev->from_stage, $ev->to_stage]);
        $this->assertSame(count(array_slice($rows, 1)), VoucherRequest::count());
    }

    public function test_a_vouchify_request_with_the_same_ticket_is_never_touched(): void
    {
        $this->run_();
        VoucherRequest::where('ticket_no', 'RTV-E')->update(['source' => 'customer', 'stage' => 'rejected']);
        $this->write([['RTV-E', '2026-11-18 1:00:00', 'new@example.com', '', '', 'RETURNED BREAKAGES', '', 'DDSDR0000000003', '11/18/2026', 'Endorse', 'Approved', '', '', '5', '', '', '', '', '', '', '', 'a']]);
        $this->run_();

        $this->assertSame('rejected', VoucherRequest::where('ticket_no', 'RTV-E')->value('stage'));
    }

    public function test_imported_requests_are_not_checked_in_bos_or_given_a_code(): void
    {
        Http::fake();
        $this->run_();
        VoucherRequest::query()->update(['stage' => 'filed']);
        DB::table('voucher_requests')->where('ticket_no', 'RTV-B')->update(['stage' => 'approved']);

        (new CheckDrInErp)->handle();
        (new CreateShopifyVoucher)->handle(new Shopify);

        $this->assertSame(['pending'], VoucherRequest::distinct()->pluck('erp_status')->all());
        $this->assertSame(2, Voucher::count());
        Http::assertNothingSent();
    }

    /** Slice 12c: the form's photo stays in Google Drive; a new imported row gets one `drive` photo per DocId, an AppSheet path none. */
    public function test_a_new_row_links_its_drive_photo_once(): void
    {
        $row = fn ($t, $images) => [$t, '2026-11-18 1:00:00', 'new@example.com', '', '', 'RETURNED BREAKAGES', '', 'DDSDR0000000009', '11/18/2026',
            'Pending', 'Pending', '', '', '5', '', '', '', '', '', '', '', 'a', $images];
        $this->write([$row('RTV-P', 'DocId=1R8znac6aeBQb5JnPwuNFU2lcuI57e-tL'), $row('RTV-Q', 'voucher_request_Images/RTVAC2D0AE6.images.063257.jpg')],
            [...self::HEAD, 'images']);
        $this->run_();
        $this->run_(); // nothing changed: no second row

        $p = DB::table('request_photos')->get();
        $this->assertCount(1, $p);
        $this->assertSame(['drive', '1R8znac6aeBQb5JnPwuNFU2lcuI57e-tL', 'image/jpeg'], [$p[0]->source, $p[0]->path, $p[0]->mime]);
        $this->assertSame(VoucherRequest::where('ticket_no', 'RTV-P')->value('id'), $p[0]->request_id);
    }

    /** Slice 12c-1: requests imported before 12c are linked from their `imported` event; a second run adds nothing. */
    public function test_the_link_command_fills_older_imports_once(): void
    {
        Http::fake();
        $this->run_(); // the setUp rows have no images column
        $ids = VoucherRequest::orderBy('id')->limit(3)->pluck('id');
        $set = fn ($id, $images) => RequestEvent::where('request_id', $id)->where('action', 'imported')->update(['meta' => json_encode(['sheet' => ['images' => $images]])]);
        $set($ids[0], 'DocId=AAA');
        $set($ids[1], 'voucher_request_Images/RTV1.images.1.jpg');
        $set($ids[2], 'DocId=BBB');
        DB::table('request_photos')->insert(SheetImporter::driveRows($ids[2], 'DocId=BBB')); // already linked: skipped

        $this->artisan('vouchify:link-drive-photos')->expectsOutput('Linked 1 Drive photos to 1 requests.')->assertSuccessful();
        $this->artisan('vouchify:link-drive-photos')->expectsOutput('Linked 0 Drive photos to 0 requests.')->assertSuccessful();

        $this->assertSame([[$ids[0], 'AAA'], [$ids[2], 'BBB']], DB::table('request_photos')->orderBy('request_id')->get()->map(fn ($p) => [$p->request_id, $p->path])->all());
        Http::assertNothingSent();
    }
}
