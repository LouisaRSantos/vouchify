<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Role CRUD (slice 22b-1): POST /api/roles, PATCH /api/roles/{id}, the unique name, and the rule that a role turned off cannot be given. */
class RoleCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Cache::flush();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    private function roleId(string $code): int
    {
        return Role::where('code', $code)->value('id');
    }

    private function signedIn(User $user): static
    {
        Role::cached($user->role_id);
        app('auth')->forgetGuards();

        return $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);
    }

    private function admin(): static
    {
        return $this->signedIn(User::factory()->create(['role_id' => $this->roleId('admin')]));
    }

    /** A person whose role holds exactly these codes. */
    private function holding(string ...$codes): static
    {
        $role = Role::create(['code' => 'r'.uniqid(), 'name' => 'Holder '.uniqid(), 'is_system' => false]);
        $role->permissions()->attach(DB::table('permissions')->whereIn('code', $codes)->pluck('id'));

        return $this->signedIn(User::factory()->create(['role_id' => $role->id]));
    }

    private function make(string $name = 'Senior Specialist', ?string $description = 'Checks the hard ones.'): Role
    {
        return Role::create(['code' => str_replace(' ', '_', strtolower($name)), 'name' => $name, 'description' => $description, 'is_system' => false]);
    }

    // ---- POST /api/roles

    public function test_an_admin_adds_a_role_in_3_queries(): void
    {
        $admin = $this->admin();

        $r = $this->assertMaxQueries(3, fn () => $admin->postJson('/api/roles', ['name' => 'Senior Specialist', 'description' => 'Checks the hard ones.'])->assertCreated());

        $role = Role::where('code', 'senior_specialist')->firstOrFail();
        $this->assertSame($role->id, $r->json('item.id'));
        $this->assertEquals([0, 1, 1], [$role->is_system, $role->is_active, $role->is_staff]);
        $this->assertSame('Checks the hard ones.', $role->description);
        $this->assertSame(0, $role->permissions()->count()); // it starts with nothing
        $this->assertSame([], $r->json('item.grants'));
        $this->assertSame(0, $r->json('item.people'));
        $log = ActivityLog::where('action', 'role.created')->firstOrFail();
        $this->assertSame($role->id, $log->subject_id);
        $this->assertSame(['name' => 'Senior Specialist', 'description' => 'Checks the hard ones.', 'code' => 'senior_specialist'], $log->meta['after']);
    }

    public function test_the_name_is_tidied_and_an_empty_description_is_null(): void
    {
        $this->admin()->postJson('/api/roles', ['name' => "  Finance \n  Team ", 'description' => '   '])->assertCreated()->assertJsonPath('item.name', 'Finance Team')->assertJsonPath('item.description', null);

        $this->assertSame('finance_team', Role::where('name', 'Finance Team')->value('code'));
    }

    public function test_a_name_that_is_taken_is_refused_whatever_its_capitals(): void
    {
        $admin = $this->admin();
        $admin->postJson('/api/roles', ['name' => 'Finance Team'])->assertCreated();
        $before = [Role::count(), ActivityLog::where('action', 'role.created')->count()];

        $this->assertMaxQueries(3, fn () => $admin->postJson('/api/roles', ['name' => 'Finance Team'])->assertStatus(422)->assertJsonPath('errors.name.0', 'A role with that name already exists.'));
        $admin->postJson('/api/roles', ['name' => 'finance   team'])->assertStatus(422)->assertJsonPath('errors.name.0', 'A role with that name already exists.');
        $admin->postJson('/api/roles', ['name' => 'Admin'])->assertStatus(422);
        $admin->postJson('/api/roles', ['name' => 'customer'])->assertStatus(422);

        $this->assertSame($before, [Role::count(), ActivityLog::where('action', 'role.created')->count()]);
    }

    public function test_the_database_itself_keeps_a_role_name_unique(): void
    {
        $this->make('Finance Team');

        $this->expectException(UniqueConstraintViolationException::class);
        Role::create(['code' => 'other_code', 'name' => 'Finance Team', 'is_system' => false]);
    }

    public function test_a_bad_name_or_description_is_refused(): void
    {
        $admin = $this->admin();

        $admin->postJson('/api/roles', [])->assertStatus(422)->assertJsonPath('errors.name.0', 'Enter a name.');
        $admin->postJson('/api/roles', ['name' => '   '])->assertStatus(422);
        $admin->postJson('/api/roles', ['name' => '!!!'])->assertStatus(422)->assertJsonPath('errors.name.0', 'The name needs a letter or a number.');
        $admin->postJson('/api/roles', ['name' => str_repeat('a', 61)])->assertStatus(422);
        $admin->postJson('/api/roles', ['name' => 'Fine', 'description' => str_repeat('a', 201)])->assertStatus(422);

        $this->assertSame(4, Role::count());
    }

    public function test_adding_a_role_needs_roles_add_and_editing_needs_roles_edit(): void
    {
        $role = $this->make();

        $this->holding('roles.view', 'roles.edit')->postJson('/api/roles', ['name' => 'Nope'])->assertForbidden();
        $this->holding('roles.view', 'roles.add')->patchJson("/api/roles/{$role->id}", ['name' => 'Nope'])->assertForbidden();
        $this->holding('roles.view')->postJson('/api/roles', ['name' => 'Nope'])->assertForbidden();
        $this->holding('roles.view', 'roles.add')->postJson('/api/roles', ['name' => 'Yes'])->assertCreated();
        $this->assertSame('Senior Specialist', $role->fresh()->name);
    }

    public function test_a_new_role_shows_with_nothing_and_its_view_box_can_be_switched_on(): void
    {
        $admin = $this->admin();
        $id = $admin->postJson('/api/roles', ['name' => 'Auditor'])->json('item.id');

        $list = collect($admin->getJson('/api/roles')->json('roles'))->firstWhere('id', $id);
        $this->assertSame([], $list['grants']);
        $this->assertSame([], $list['locked']); // nothing held, so nothing is locked yet
        $this->assertTrue($list['active']);

        $admin->putJson("/api/roles/{$id}/permissions/requests.view", ['allowed' => true])->assertOk()->assertJsonPath('changed', true);

        $list = collect($admin->getJson('/api/roles')->json('roles'))->firstWhere('id', $id);
        $this->assertSame(['requests.view'], $list['grants']);
        $this->assertSame(['requests.view'], $list['locked']); // once held, it stays (everyone keeps their own requests)
        $admin->putJson("/api/roles/{$id}/permissions/requests.view", ['allowed' => false])->assertStatus(422);
    }

    // ---- PATCH /api/roles/{id}

    public function test_a_role_is_renamed_in_3_queries_and_its_code_stays(): void
    {
        $role = $this->make();
        $admin = $this->admin();
        Role::cached($role->id); // warm: the rename must clear it

        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/roles/{$role->id}", ['name' => 'Lead Specialist', 'description' => 'Leads.'])->assertOk()->assertJsonPath('ok', true));

        $role->refresh();
        $this->assertSame(['senior_specialist', 'Lead Specialist', 'Leads.'], [$role->code, $role->name, $role->description]);
        $this->assertSame('Lead Specialist', Role::cached($role->id)['name']);
        $log = ActivityLog::where('action', 'role.updated')->firstOrFail();
        $this->assertSame($role->id, $log->subject_id);
        $this->assertSame('Senior Specialist', $log->meta['before']['name']);
        $this->assertSame('Lead Specialist', $log->meta['after']['name']);
        $this->assertEquals(1, $log->meta['after']['is_active']); // not sent: the column itself
    }

    public function test_a_built_in_role_can_be_renamed_and_redescribed(): void
    {
        $id = $this->roleId('logistics');

        $this->admin()->patchJson("/api/roles/{$id}", ['name' => 'Logistics team', 'description' => ''])->assertOk();

        $role = Role::find($id);
        $this->assertSame(['logistics', 'Logistics team', null], [$role->code, $role->name, $role->description]);
    }

    public function test_a_taken_name_is_refused_and_logs_nothing(): void
    {
        $role = $this->make('Senior Specialist');
        $this->make('Finance Team');
        $admin = $this->admin();

        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/roles/{$role->id}", ['name' => 'Finance Team'])->assertStatus(422)->assertJsonPath('errors.name.0', 'A role with that name already exists.'));

        $this->assertSame('Senior Specialist', $role->fresh()->name);
        $this->assertSame(0, ActivityLog::where('action', 'role.updated')->count()); // the log row was rolled back with the update
    }

    public function test_a_role_with_nobody_in_it_is_turned_off_and_on(): void
    {
        $role = $this->make();
        $admin = $this->admin();

        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/roles/{$role->id}", ['is_active' => false])->assertOk());
        $this->assertFalse($role->fresh()->is_active);
        $this->assertSame(['is_active' => 1], array_intersect_key(ActivityLog::where('action', 'role.updated')->firstOrFail()->meta['before'], ['is_active' => 1]));

        $admin->patchJson("/api/roles/{$role->id}", ['is_active' => true])->assertOk();
        $this->assertTrue($role->fresh()->is_active);
    }

    public function test_a_role_an_active_person_has_stays_on_and_nothing_is_logged(): void
    {
        $role = $this->make();
        User::factory()->create(['role_id' => $role->id]);
        $admin = $this->admin();

        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/roles/{$role->id}", ['is_active' => false])
            ->assertStatus(422)->assertJsonPath('errors.is_active.0', '1 person still has this role. Move them to another role first.'));

        $this->assertTrue($role->fresh()->is_active);
        $this->assertSame(0, ActivityLog::where('action', 'role.updated')->count());

        User::factory()->create(['role_id' => $role->id]);
        $admin->patchJson("/api/roles/{$role->id}", ['is_active' => false])->assertStatus(422)->assertJsonPath('errors.is_active.0', '2 people still have this role. Move them to another role first.');
    }

    public function test_a_turned_off_person_does_not_hold_a_role_on(): void
    {
        $role = $this->make();
        User::factory()->create(['role_id' => $role->id, 'is_active' => false]);

        $this->admin()->patchJson("/api/roles/{$role->id}", ['is_active' => false])->assertOk();

        $this->assertFalse($role->fresh()->is_active);
    }

    public function test_the_built_in_roles_cannot_be_turned_off_but_a_rename_in_the_same_call_is_not_applied_either(): void
    {
        $admin = $this->admin();

        foreach (['admin', 'account_specialist', 'logistics', 'customer'] as $code) {
            $id = $this->roleId($code);
            $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/roles/{$id}", ['is_active' => false, 'name' => 'Renamed '.$code])
                ->assertStatus(422)->assertJsonPath('errors.is_active.0', 'A built-in role stays on.'));
            $this->assertTrue(Role::find($id)->is_active);
            $this->assertNotSame('Renamed '.$code, Role::find($id)->name);
        }
        $this->assertSame(0, ActivityLog::where('action', 'role.updated')->count());
    }

    public function test_an_unknown_role_is_a_404_and_an_empty_change_is_refused(): void
    {
        $admin = $this->admin();

        $this->assertMaxQueries(3, fn () => $admin->patchJson('/api/roles/9999', ['name' => 'X'])->assertNotFound());
        $this->assertMaxQueries(3, fn () => $admin->patchJson('/api/roles/9999', ['is_active' => false])->assertNotFound());
        $admin->patchJson('/api/roles/'.$this->roleId('logistics'), [])->assertStatus(422)->assertJsonPath('message', 'Nothing to change.');
        $admin->patchJson('/api/roles/'.$this->roleId('logistics'), ['name' => ''])->assertStatus(422);
        $this->assertSame(0, ActivityLog::where('action', 'role.updated')->count());
    }

    // ---- who may be given a role

    public function test_a_role_turned_off_cannot_be_given_to_a_person(): void
    {
        $role = $this->make();
        $role->forceFill(['is_active' => false])->save();
        $admin = $this->admin();
        $ana = User::factory()->create(['role_id' => $this->roleId('logistics')]);

        $this->assertMaxQueries(3, fn () => $admin->postJson('/api/users', ['name' => 'Eve', 'email' => 'eve@example.test', 'role_id' => $role->id, 'invite' => true])
            ->assertStatus(422)->assertJsonPath('errors.role_id.0', 'Pick a role.'));
        $this->assertDatabaseMissing('users', ['email' => 'eve@example.test']);
        $this->assertMaxQueries(3, fn () => $admin->patchJson("/api/users/{$ana->id}", ['role_id' => $role->id])->assertStatus(422));
        $this->assertSame($this->roleId('logistics'), $ana->fresh()->role_id);

        $role->forceFill(['is_active' => true])->save();
        $admin->patchJson("/api/users/{$ana->id}", ['role_id' => $role->id])->assertOk();
        $this->assertSame($role->id, $ana->fresh()->role_id);
    }

    public function test_the_users_list_tells_which_roles_are_on(): void
    {
        $this->make('Auditor')->forceFill(['is_active' => false])->save();

        $roles = collect($this->admin()->getJson('/api/users')->json('roles'))->keyBy('name');

        $this->assertEquals(0, $roles['Auditor']['active']);
        $this->assertEquals(1, $roles['Admin']['active']);
        $this->assertArrayNotHasKey('Customer', $roles->all());
    }
}
