<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\IssueType;
use App\Models\ReturnReason;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReferenceDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class]);
    }

    /** Signed in the way a real browser is (a user id in the session), with the role cache warm. */
    private function as(string $role): static
    {
        $roleId = Role::where('code', $role)->value('id');
        $user = User::factory()->create(['role_id' => $roleId]);
        Role::cached($roleId);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function admin(): static
    {
        return $this->as('admin');
    }

    /** @return array<string, array{string, class-string}> */
    public static function kinds(): array
    {
        return ['issue types' => ['issue-types', IssueType::class], 'return reasons' => ['return-reasons', ReturnReason::class]];
    }

    // ----- pages -----

    public function test_the_pages_are_one_query_shells_for_a_person_who_can_manage_reference_data(): void
    {
        foreach (['/issues' => 'Issue types', '/reasons' => 'Return reasons'] as $url => $title) {
            $admin = $this->admin();
            $this->assertMaxQueries(1, fn () => $admin->get($url)->assertOk()->assertSee($title)->assertSee('x-data="ref"', false));
        }
    }

    public function test_the_page_shows_no_list_data(): void
    {
        $this->admin()->get('/issues')->assertOk()->assertDontSee('Returned breakages');
    }

    public function test_others_get_403_on_the_pages_and_the_api_and_guests_are_turned_away(): void
    {
        $this->as('account_specialist')->get('/issues')->assertForbidden();
        $this->as('logistics')->getJson('/api/issue-types')->assertForbidden();
        $this->as('account_specialist')->postJson('/api/return-reasons', ['name' => 'x'])->assertForbidden();
        $this->assertSame(0, ReturnReason::count());
    }

    public function test_guests_are_turned_away(): void
    {
        $this->get('/issues')->assertRedirect('/login');
        $this->getJson('/api/issue-types')->assertUnauthorized();
        $this->postJson('/api/issue-types', ['name' => 'x'])->assertUnauthorized();
    }

    public function test_the_pages_join_the_nav_for_admin(): void
    {
        $pages = $this->admin()->getJson('/api/me')->json('pages');

        $this->assertSame(['Dashboard', 'Requests', 'Vouchers', 'Customers', 'RA records', 'File a request', 'Items', 'Issue types', 'Return reasons', 'Users', 'Roles', 'Settings', 'Audit logs', 'API logs'], array_column($pages, 'label'));
    }

    // ----- list -----

    #[DataProvider('kinds')]
    public function test_the_list_is_one_query_warm_and_two_cold(string $kind, string $model): void
    {
        $model::cached();
        $admin = $this->admin();
        $this->assertMaxQueries(1, fn () => $admin->getJson("/api/{$kind}")->assertOk());

        $model::forgetCached();
        $admin = $this->admin();
        $response = $this->assertMaxQueries(2, fn () => $admin->getJson("/api/{$kind}"));
        $this->assertCount($model::count(), $response->json('items'));
    }

    public function test_the_list_has_inactive_rows_too_and_return_reasons_start_empty(): void
    {
        IssueType::where('code', 'others')->update(['is_active' => false]);
        IssueType::forgetCached();

        $items = $this->admin()->getJson('/api/issue-types')->json('items');
        $this->assertSame(['returned_breakages', 'un_served', 'wrong_sku_delivered', 'underweight', 'others'], array_column($items, 'code'));
        $this->assertFalse($items[4]['is_active']);
        $this->assertSame([], $this->admin()->getJson('/api/return-reasons')->json('items'));
    }

    // ----- create -----

    #[DataProvider('kinds')]
    public function test_creating_costs_three_queries_makes_a_code_and_logs_it(string $kind, string $model): void
    {
        $model::cached();
        $admin = $this->admin();

        $response = $this->assertMaxQueries(3, fn () => $admin->postJson("/api/{$kind}", ['name' => '  Wrong   size  ']));

        $response->assertCreated()->assertJsonPath('item.name', 'Wrong size')->assertJsonPath('item.code', 'wrong_size')->assertJsonPath('item.is_active', true);
        $row = $model::where('code', 'wrong_size')->sole();
        $this->assertTrue($row->is_active);
        $this->assertContains('wrong_size', array_column($model::cached(), 'code')); // the cache already has it
        $log = ActivityLog::where('action', 'like', '%.created')->sole();
        $this->assertSame([$row->id, 'user'], [$log->subject_id, $log->actor_type]);
        $this->assertSame('Wrong size', $log->meta['after']['name']);
    }

    #[DataProvider('kinds')]
    public function test_a_name_that_is_empty_too_long_or_already_there_is_refused(string $kind, string $model): void
    {
        $model::cached();
        $model::create(['code' => 'blurred_photo', 'name' => 'Blurred photo']);
        $model::forgetCached();
        $model::cached();

        foreach ([['name' => ''], ['name' => str_repeat('a', 61)], ['name' => 'blurred PHOTO'], ['name' => 'Blurred-photo'], ['name' => '!!!']] as $body) {
            $admin = $this->admin();
            $this->assertMaxQueries(1, fn () => $admin->postJson("/api/{$kind}", $body)->assertStatus(422)->assertJsonStructure(['message']));
        }
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_a_code_clash_the_cache_missed_is_refused_and_the_list_is_dropped(): void
    {
        IssueType::cached();
        IssueType::create(['code' => 'sneaky', 'name' => 'Sneaky']); // added behind the cache's back

        $this->admin()->postJson('/api/issue-types', ['name' => 'Sneaky'])->assertStatus(422);

        $this->assertNull(IssueType::cachedOrNull());
    }

    // ----- update -----

    #[DataProvider('kinds')]
    public function test_renaming_costs_three_queries_and_logs_before_and_after(string $kind, string $model): void
    {
        $id = $model::create(['code' => 'old', 'name' => 'Old name'])->id;
        $model::forgetCached();
        $model::cached();
        $admin = $this->admin();

        $response = $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/{$kind}/{$id}", ['name' => 'New name']));

        $response->assertOk()->assertJsonPath('item.name', 'New name')->assertJsonPath('item.code', 'old');
        $this->assertSame('New name', $model::find($id)->name);
        $this->assertSame('New name', collect($model::cached())->firstWhere('id', $id)['name']);
        $log = ActivityLog::where('action', 'like', '%.updated')->sole();
        $this->assertSame([$id, ['name' => 'Old name'], ['name' => 'New name']], [$log->subject_id, $log->meta['before'], $log->meta['after']]);
    }

    public function test_switching_off_and_on_keeps_the_row_and_logs_it(): void
    {
        IssueType::cached();
        $id = IssueType::where('code', 'others')->value('id');

        $admin = $this->admin();
        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/issue-types/{$id}", ['is_active' => false])->assertOk()->assertJsonPath('item.is_active', false));
        $this->assertFalse(IssueType::find($id)->is_active);
        $admin = $this->admin();
        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/issue-types/{$id}", ['is_active' => true])->assertOk());
        $this->assertTrue(IssueType::find($id)->is_active);
        $this->assertSame(2, ActivityLog::where('action', 'issue_type.updated')->count());
    }

    public function test_the_last_issue_type_in_use_cannot_be_turned_off_but_the_last_return_reason_can(): void
    {
        IssueType::where('code', '!=', 'others')->update(['is_active' => false]);
        IssueType::forgetCached();
        IssueType::cached();
        $id = IssueType::where('code', 'others')->value('id');

        $this->admin()->patchJson("/api/issue-types/{$id}", ['is_active' => false])->assertStatus(422)->assertJsonPath('message', 'Keep at least one issue type on.');
        $this->assertTrue(IssueType::find($id)->is_active);

        $reason = ReturnReason::create(['code' => 'blurred', 'name' => 'Blurred']);
        ReturnReason::cached();
        $this->admin()->patchJson("/api/return-reasons/{$reason->id}", ['is_active' => false])->assertOk();
    }

    public function test_a_rename_to_another_rows_name_is_refused_and_no_change_is_free(): void
    {
        IssueType::cached();
        $id = IssueType::where('code', 'others')->value('id');

        $this->admin()->patchJson("/api/issue-types/{$id}", ['name' => 'UN-SERVED'])->assertStatus(422);

        $admin = $this->admin();
        $this->assertMaxQueries(1, fn () => $admin->patchJson("/api/issue-types/{$id}", ['name' => 'Others', 'is_active' => true])->assertOk());
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_an_unknown_row_is_404_and_a_row_deleted_behind_the_cache_is_too(): void
    {
        IssueType::cached();
        $this->admin()->patchJson('/api/issue-types/999', ['name' => 'x'])->assertNotFound();

        $id = IssueType::where('code', 'others')->value('id');
        IssueType::whereKey($id)->delete();
        $this->admin()->patchJson("/api/issue-types/{$id}", ['name' => 'Moved'])->assertNotFound();
        $this->assertNull(IssueType::cachedOrNull());
    }

    #[DataProvider('kinds')]
    public function test_a_write_on_a_cold_list_gets_409_and_reload_without_touching_data(string $kind, string $model): void
    {
        $model::forgetCached();
        $admin = $this->admin();

        $this->assertMaxQueries(1, fn () => $admin->postJson("/api/{$kind}", ['name' => 'New'])->assertStatus(409)->assertJsonPath('reload', true));
        $admin = $this->admin();
        $this->assertMaxQueries(1, fn () => $admin->patchJson("/api/{$kind}/1", ['name' => 'New'])->assertStatus(409));
        $this->assertSame(0, ActivityLog::count());
    }
}
