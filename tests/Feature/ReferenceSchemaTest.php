<?php

namespace Tests\Feature;

use App\Models\IssueType;
use App\Models\ReturnReason;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReferenceSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_the_five_issue_types_all_active(): void
    {
        $this->seed(IssueTypeSeeder::class);

        $this->assertSame(
            ['others', 'returned_breakages', 'un_served', 'underweight', 'wrong_sku_delivered'],
            IssueType::orderBy('code')->pluck('code')->all(),
        );
        $this->assertSame(0, IssueType::where('is_active', false)->count());
        $this->assertSame('Returned breakages', IssueType::where('code', 'returned_breakages')->value('name'));
    }

    public function test_seeder_creates_the_starting_settings(): void
    {
        $this->seed(SettingSeeder::class);

        $this->assertSame('0.00', Setting::find('auto_approve_limit')->value);
        $this->assertSame(14, Setting::find('returned_reminder_days')->value);
    }

    public function test_the_seed_adds_the_common_return_reasons_all_active_and_within_the_column(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(7, ReturnReason::count());
        $this->assertSame(7, ReturnReason::where('is_active', true)->count());
        $this->assertLessThanOrEqual(60, ReturnReason::all()->max(fn ($r) => mb_strlen($r->name)));
    }

    public function test_the_full_seed_can_run_twice_without_duplicates(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(5, IssueType::count());
        $this->assertSame(count(Setting::DEFAULTS), Setting::count());
    }

    public function test_a_reseed_keeps_what_an_admin_changed(): void
    {
        $this->seed(DatabaseSeeder::class);
        IssueType::where('code', 'others')->update(['is_active' => false, 'name' => 'Other concerns']);
        Setting::find('auto_approve_limit')->update(['value' => '500.00']);
        Setting::find('returned_reminder_days')->update(['value' => 7]);

        $this->seed(DatabaseSeeder::class);

        $others = IssueType::where('code', 'others')->firstOrFail();
        $this->assertFalse($others->is_active);
        $this->assertSame('Other concerns', $others->name);
        $this->assertSame('500.00', Setting::find('auto_approve_limit')->value);
        $this->assertSame(7, Setting::find('returned_reminder_days')->value);
    }

    public function test_issue_type_code_must_be_unique(): void
    {
        IssueType::create(['code' => 'dup', 'name' => 'A']);

        $this->expectException(UniqueConstraintViolationException::class);
        IssueType::create(['code' => 'dup', 'name' => 'B']);
    }

    public function test_return_reason_code_must_be_unique(): void
    {
        ReturnReason::create(['code' => 'dup', 'name' => 'A']);

        $this->expectException(UniqueConstraintViolationException::class);
        ReturnReason::create(['code' => 'dup', 'name' => 'B']);
    }

    public function test_setting_key_must_be_unique(): void
    {
        Setting::create(['key' => 'dup', 'value' => 1]);

        $this->expectException(UniqueConstraintViolationException::class);
        Setting::create(['key' => 'dup', 'value' => 2]);
    }

    public function test_setting_values_round_trip_as_json_and_money_stays_text(): void
    {
        Setting::create(['key' => 'text', 'value' => '1234.50']);
        Setting::create(['key' => 'list', 'value' => ['a', 'b']]);
        Setting::create(['key' => 'flag', 'value' => true]);

        $this->assertSame('1234.50', Setting::find('text')->value);
        $this->assertSame(['a', 'b'], Setting::find('list')->value);
        $this->assertTrue(Setting::find('flag')->value);
    }

    public function test_setting_tracks_who_and_when_but_has_no_created_at(): void
    {
        $setting = Setting::create(['key' => 'x', 'value' => 1]);
        $this->assertNull($setting->fresh()->updated_by);
        $this->assertNotNull($setting->fresh()->updated_at);
        $this->assertFalse(Schema::hasColumn('settings', 'created_at'));

        $user = User::factory()->create();
        $setting->update(['value' => 2, 'updated_by' => $user->id]);

        $this->assertSame($user->id, $setting->fresh()->updated_by);
    }
}
