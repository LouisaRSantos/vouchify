<?php

namespace Tests\Feature;

use App\Mail\PasswordCodeMail;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\SettingRules;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/** Test email (docs/rules.md): while on, every email goes to one address instead. Mail is really sent, to the array transport. */
class TestMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    private function set(bool $on, string $to): void
    {
        Setting::updateOrCreate(['key' => 'test_mail_on'], ['value' => $on]);
        Setting::updateOrCreate(['key' => 'test_mail_to'], ['value' => $to]);
        SettingRules::forget(); // a cold cache must still read the real value
    }

    private function send(): void
    {
        Mail::to('ben@example.com')->send(new PasswordCodeMail('123456', 10));
    }

    private function sent(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => [
            array_map(fn ($a) => $a->getAddress(), $m->getOriginalMessage()->getTo()),
            $m->getOriginalMessage()->getSubject(),
        ])->all();
    }

    public function test_off_mails_the_real_person_and_on_mails_only_the_test_address(): void
    {
        $this->set(false, 'tester@example.com');
        $this->send();
        $this->set(true, 'tester@example.com');
        $this->send();

        [[$real, $plain], [$redirected, $marked]] = $this->sent();
        $this->assertSame(['ben@example.com'], $real);
        $this->assertSame(['tester@example.com'], $redirected);
        $this->assertSame("[TEST, for ben@example.com] {$plain}", $marked);
    }

    public function test_on_with_no_address_sends_nothing(): void
    {
        $this->set(true, '');

        try {
            $this->send();
            $this->fail('It sent.');
        } catch (RuntimeException) {
            $this->assertSame([], $this->sent());
        }
    }

    public function test_it_is_not_turned_on_without_an_address(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
        Role::cached($admin->role_id);
        $this->withSession(['login_web_'.sha1(SessionGuard::class) => $admin->id]);
        $this->getJson('/api/settings'); // warm

        $this->putJson('/api/settings/test_mail_on', ['value' => true])->assertStatus(422)->assertJsonPath('message', 'Enter the test address first.');
        $this->putJson('/api/settings/test_mail_to', ['value' => 'Tester@Example.com'])->assertOk()->assertJsonPath('value', 'tester@example.com');
        $this->assertMaxQueries(3, fn () => $this->putJson('/api/settings/test_mail_on', ['value' => true])->assertOk());
        $this->putJson('/api/settings/test_mail_to', ['value' => ''])->assertStatus(422);
    }
}
