<?php

namespace Tests\Feature;

use App\Jobs\SyncSheetRequests;
use App\Models\ActivityLog;
use App\Models\RequestEvent;
use App\Models\Setting;
use App\Models\SyncRun;
use App\Models\Voucher;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SyncSheetRequestsTest extends TestCase
{
    use RefreshDatabase;

    private const HEAD = ['ticket_number', 'submission_date', 'email', 'name', 'customer_id', 'type_of_concern', 'si_number', 'si_date', 'checker_status',
        'approval_status', 'account_specialist', 'total_egg_in_pcs', 'approved_amount', 'voucher_code', 'discount_codeid'];

    /** @var list<list<string>> */
    private array $rows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class, SettingSeeder::class]);
        $this->rows = [
            ['RTV-1', '2026-12-01 1:00:00', 'a@x.com', 'A', '', 'RETURNED BREAKAGES', 'VICBDR0000000001', '12/1/2026', 'Endorse', 'Approved', 'as@x.com', '10', '100.00', 'VIC000001', 'gid://shopify/DiscountCodeNode/1'],
            ['RTV-2', '2026-12-01 2:00:00', 'a@x.com', 'A', '', 'RETURNED BREAKAGES', 'VICBDR0000000002', '12/1/2026', 'Pending', 'Pending', 'as@x.com', '5', '', '', ''],
        ];
        config(['sheets.id' => 'abc', 'sheets.key_file' => $this->fakeKey()]);
        Mail::fake();
    }

    /** The sheet as Google returns it. */
    private function sheet(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
            'sheets.googleapis.com/*' => fn () => Http::response(['values' => [self::HEAD, ...$this->rows]]), // read at call time
        ]);
    }

    private function run_(): void
    {
        app()->call([new SyncSheetRequests, 'handle']);
    }

    private function on(): void
    {
        Setting::find('sheet_sync_on')->update(['value' => true]);
    }

    public function test_it_does_nothing_while_the_switch_is_off(): void
    {
        $this->sheet();

        $this->assertMaxQueries(1, fn () => $this->run_());

        $this->assertSame(0, VoucherRequest::count());
        Http::assertNothingSent();
    }

    public function test_it_imports_new_rows_and_changes_and_a_quiet_run_writes_nothing(): void
    {
        $this->on();
        $this->sheet();
        $this->run_();

        $this->assertSame(['issued', 'filed'], VoucherRequest::orderBy('id')->pluck('stage')->all());
        $this->assertSame(1, SyncRun::where('type', 'sheet_import')->where('status', 'done')->count());

        // nothing changed: no run row, no writes, no more than the reads
        $before = [VoucherRequest::count(), RequestEvent::count(), SyncRun::count()];
        $this->assertMaxQueries(7, fn () => $this->run_());
        $this->assertSame($before, [VoucherRequest::count(), RequestEvent::count(), SyncRun::count()]);

        // the old form adds a row and endorses RTV-2
        $this->rows[1][8] = 'Endorse';
        $this->rows[] = ['RTV-3', '2026-12-01 3:00:00', 'b@x.com', 'B', '', 'UNDERWEIGHT', 'VICBDR0000000003', '12/1/2026', 'Pending', 'Pending', '', '1', '', '', ''];
        $this->run_();

        $this->assertSame(['issued', 'endorsed', 'filed'], VoucherRequest::orderBy('id')->pluck('stage')->all());
        $this->assertSame(2, SyncRun::where('type', 'sheet_import')->count());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'shopify'));
        Mail::assertNothingSent();
    }

    public function test_a_used_request_never_goes_back(): void
    {
        $this->on();
        $this->sheet();
        $this->run_();
        $r = VoucherRequest::where('ticket_no', 'RTV-1')->first();
        $r->update(['stage' => 'used']); // what the usage sync does
        Voucher::where('request_id', $r->id)->update(['status' => 'used']);

        $this->rows[0][12] = '120.00'; // the old form edits the amount
        $this->run_();

        $this->assertSame(['used', '120.00'], [$r->fresh()->stage, $r->fresh()->amount_approved]);
        $this->assertSame('used', Voucher::where('request_id', $r->id)->value('status'));
    }

    public function test_a_google_failure_is_one_failed_run_and_changes_nothing(): void
    {
        $this->on();
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok']),
            'sheets.googleapis.com/*' => Http::response([], 403),
        ]);

        $this->run_();

        $run = SyncRun::where('type', 'sheet_import')->first();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('403', $run->error);
        $this->assertStringNotContainsString('PRIVATE KEY', $run->error);
        $this->assertSame(0, VoucherRequest::count());
    }

    public function test_the_switch_is_set_by_command_and_logged(): void
    {
        $this->artisan('vouchify:set-setting', ['key' => 'sheet_sync_on', 'value' => 'on'])->assertSuccessful();

        $this->assertTrue(Setting::find('sheet_sync_on')->value);
        $this->assertSame(['key' => 'sheet_sync_on', 'before' => false, 'after' => true], ActivityLog::where('action', 'setting.changed')->first()->meta);
        $this->artisan('vouchify:set-setting', ['key' => 'sheet_sync_on', 'value' => 'maybe'])->assertFailed();
    }

    public function test_it_is_scheduled_every_fifteen_minutes(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'sync-sheet-requests');

        $this->assertSame('*/15 * * * *', $event->expression);
    }

    private function fakeKey(): string
    {
        $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf'; // Windows PHP cannot find its config by itself
        $opts = is_file($cnf) ? ['config' => $cnf] : [];
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048] + $opts), $pem, null, $opts);
        $path = tempnam(sys_get_temp_dir(), 'key');
        file_put_contents($path, json_encode(['client_email' => 'x@y.iam', 'private_key' => $pem]));

        return $path;
    }
}
