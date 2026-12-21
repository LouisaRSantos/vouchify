<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MakeAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    private function makeAdmin(string $email, string $password = 'secret-pass', string $again = 'secret-pass')
    {
        return $this->artisan('vouchify:make-admin')
            ->expectsQuestion('Name', 'Louisa')
            ->expectsQuestion('Email', $email)
            ->expectsQuestion('Password (at least 8 characters)', $password)
            ->expectsQuestion('Password again', $again);
    }

    public function test_it_creates_an_active_admin_and_logs_it_without_the_password(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $this->makeAdmin('Admin@Example.com')->assertSuccessful();

        $user = User::sole();
        $this->assertSame(['admin@example.com', 'admin', true], [$user->email, $user->role->code, $user->is_active]);
        $this->assertTrue(Hash::check('secret-pass', $user->password));

        $log = ActivityLog::sole();
        $this->assertSame(['user.created', 'system', 'user', $user->id], [$log->action, $log->actor_type, $log->subject_type, $log->subject_id]);
        $this->assertStringNotContainsString('secret-pass', json_encode($log->meta));
    }

    public function test_it_refuses_a_used_email_and_a_mismatched_password(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $this->makeAdmin('admin@example.com')->assertSuccessful();

        $this->makeAdmin('admin@example.com')->assertFailed();
        $this->makeAdmin('other@example.com', 'secret-pass', 'different')->assertFailed();

        $this->assertSame(1, User::count());
    }

    public function test_it_needs_the_seeded_roles(): void
    {
        $this->artisan('vouchify:make-admin')->assertFailed();
    }
}
