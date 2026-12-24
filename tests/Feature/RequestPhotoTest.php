<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\IssueType;
use App\Models\RequestEvent;
use App\Models\Role;
use App\Models\User;
use App\Models\VoucherRequest;
use Database\Seeders\IssueTypeSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/** Proof photos and PDFs: adding them (POST /api/requests/{id}/photos), listing them and sending the file (GET). */
class RequestPhotoTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('local');
        Cache::flush();
        $this->seed([RoleAndPermissionSeeder::class, IssueTypeSeeder::class, SettingSeeder::class]);
        IssueType::cached();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['role_id' => Role::where('code', $role)->value('id')]);
        Role::cached($user->role_id);

        return $user;
    }

    private function request(?User $specialist = null, string $stage = 'filed'): VoucherRequest
    {
        $this->n++;
        $c = Customer::firstOrCreate(['email' => "c{$this->n}@example.com"], ['name' => "Customer {$this->n}"]);

        return VoucherRequest::unguarded(fn () => VoucherRequest::create([
            'ticket_no' => "RTV-{$this->n}-1", 'customer_id' => $c->id, 'dr_no' => "MADBDR000000{$this->n}", 'customer_dr' => "MADBDR000000{$this->n}",
            'shopify_order_name' => 'CRS1', 'dr_date' => '2026-12-01', 'issue_type_id' => IssueType::where('code', 'wrong_sku_delivered')->value('id'),
            'pcs_claimed' => 10, 'source' => 'customer', 'stage' => $stage, 'account_specialist_id' => $specialist?->id,
        ]));
    }

    private function send(User $user, VoucherRequest $r, ?UploadedFile $file, int $queries = 2)
    {
        app('auth')->forgetGuards();
        $acting = $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]);

        return $this->assertMaxQueries($queries, fn () => $acting->postJson("/api/requests/{$r->id}/photos", $file ? ['file' => $file] : []));
    }

    /** A photo that is already saved on a request: its file on the fake disk and its row. */
    private function stored(VoucherRequest $r, string $name = 'tray.jpg', string $mime = 'image/jpeg', string $source = 'upload'): int
    {
        $path = "proofs/{$r->id}/".Str::random(12).'.jpg';
        Storage::disk('local')->put($path, self::JPEG);

        return DB::table('request_photos')->insertGetId(['request_id' => $r->id, 'source' => $source, 'path' => $path, 'name' => $name, 'mime' => $mime, 'created_at' => now()]);
    }

    private function read(?User $user, string $url, int $queries = 2)
    {
        app('auth')->forgetGuards();
        $acting = $user ? $this->withSession(['login_web_'.sha1(SessionGuard::class) => $user->id]) : $this;

        return $this->assertMaxQueries($queries, fn () => $acting->getJson($url));
    }

    private function jpg(string $name = 'tray.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::JPEG);
    }

    public function test_the_assigned_specialist_adds_a_photo_in_two_queries(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->request($as);

        $this->send($as, $r, $this->jpg('tray photo.jpg'))->assertCreated()->assertJsonPath('photo.name', 'tray photo.jpg');

        $row = DB::table('request_photos')->where('request_id', $r->id)->first();
        $this->assertSame('upload', $row->source);
        $this->assertSame('image/jpeg', $row->mime);
        $this->assertSame($as->id, $row->uploaded_by);
        $this->assertStringStartsWith("proofs/{$r->id}/", $row->path);
        Storage::disk('local')->assertExists($row->path);
        $this->assertSame(0, RequestEvent::where('request_id', $r->id)->count(), 'a photo writes no history line');
    }

    public function test_an_admin_can_add_a_pdf_to_anyones_request(): void
    {
        $r = $this->request($this->staff('account_specialist'));

        $this->send($this->staff('admin'), $r, UploadedFile::fake()->createWithContent('dr.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"))->assertCreated();

        $this->assertSame('application/pdf', DB::table('request_photos')->value('mime'));
    }

    public function test_whoever_filed_it_can_add_even_when_it_is_assigned_to_another_specialist(): void
    {
        [$filer, $owner, $other] = [$this->staff('account_specialist'), $this->staff('account_specialist'), $this->staff('account_specialist')];
        $r = $this->request($owner);
        RequestEvent::record($r->id, 'filed', 'staff', $filer->id, null, 'filed');

        $this->send($other, $r, $this->jpg(), 3)->assertStatus(409);
        $this->send($filer, $r, $this->jpg())->assertCreated();
        $this->assertSame(1, DB::table('request_photos')->count());
    }

    public function test_a_refusal_leaves_no_file_behind(): void
    {
        $r = $this->request($this->staff('account_specialist'), 'approved');

        $this->send($this->staff('admin'), $r, $this->jpg())->assertStatus(409);

        $this->assertSame(0, DB::table('request_photos')->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_nothing_is_written_for_someone_who_may_not_add_it(): void
    {
        $disk = Mockery::mock(Storage::disk('local'));
        $disk->shouldNotReceive('putFileAs');
        Storage::set('local', $disk);

        $this->send($this->staff('account_specialist'), $this->request($this->staff('account_specialist')), $this->jpg())->assertStatus(409);
    }

    public function test_a_disk_that_cannot_save_the_file_leaves_no_row(): void
    {
        $disk = Mockery::mock(Storage::disk('local'));
        $disk->shouldReceive('putFileAs')->once()->andReturnFalse();
        Storage::set('local', $disk);

        $this->send($this->staff('admin'), $this->request(), $this->jpg())->assertStatus(500);

        $this->assertSame(0, DB::table('request_photos')->count());
    }

    public function test_a_person_sends_at_most_60_files_a_minute(): void
    {
        $admin = $this->staff('admin');
        $r = $this->request(null, 'approved'); // refused each time, and still counted
        for ($i = 0; $i < 60; $i++) {
            $this->send($admin, $r, $this->jpg())->assertStatus(409);
        }

        $this->send($admin, $r, $this->jpg())->assertStatus(429);
        $this->send($this->staff('admin'), $r, $this->jpg())->assertStatus(409); // somebody else is not held up
    }

    public function test_a_request_takes_six_files_and_no_more(): void
    {
        $admin = $this->staff('admin');
        $r = $this->request();

        foreach (range(1, 6) as $i) {
            $this->send($admin, $r, $this->jpg())->assertCreated();
        }
        $this->send($admin, $r, $this->jpg())->assertStatus(409);

        $this->assertSame(6, DB::table('request_photos')->count());
    }

    /** QA-09: an imported request is view only, its files too. */
    public function test_nobody_adds_to_or_removes_from_an_imported_request(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->request($as, 'returned');
        $r->forceFill(['source' => 'import'])->save();
        $photo = $this->stored($r);

        foreach ([$as, $this->staff('admin')] as $who) {
            $this->send($who, $r, $this->jpg())->assertStatus(409);
            $this->remove($who, $r, $photo, 2)->assertNotFound();
        }
        $this->assertSame(1, DB::table('request_photos')->where('request_id', $r->id)->count());
        $this->read($as, "/api/requests/{$r->id}/photos")->assertOk()->assertJsonCount(1, 'photos');
    }

    public function test_only_photos_and_pdfs_under_2_mb_are_taken(): void
    {
        $admin = $this->staff('admin');
        $r = $this->request();

        // a real file, because the fake one takes its type from its name: this checks what is inside
        $text = tempnam(sys_get_temp_dir(), 'proof');
        file_put_contents($text, 'just some text');
        $this->send($admin, $r, new UploadedFile($text, 'notes.jpg', 'image/jpeg', null, true), 1)->assertStatus(422)->assertJsonValidationErrors('file');
        unlink($text);
        $this->send($admin, $r, UploadedFile::fake()->createWithContent('big.jpg', self::JPEG.str_repeat('a', 2100 * 1024)), 1)->assertStatus(422)->assertJsonPath('errors.file.0', 'That file is over 2 MB.');
        $this->send($admin, $r, null, 1)->assertStatus(422)->assertJsonPath('errors.file.0', 'Choose a photo or PDF.');

        $this->assertSame(0, DB::table('request_photos')->count());
    }

    public function test_someone_who_cannot_file_is_refused(): void
    {
        $r = $this->request();

        $this->send($this->staff('logistics'), $r, $this->jpg(), 1)->assertForbidden();
    }

    public function test_the_list_gives_the_files_in_upload_order_in_two_queries(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->request($as);
        $a = $this->stored($r, 'tray photo.jpg');
        $b = $this->stored($r, 'dr.pdf', 'application/pdf');
        $c = $this->stored($r, 'Old form photo', 'image/jpeg', 'drive'); // an old form photo still in Google Drive (slice 12c)

        $this->read($as, "/api/requests/{$r->id}/photos")->assertOk()->assertExactJson(['photos' => [
            ['id' => $a, 'name' => 'tray photo.jpg', 'pdf' => false, 'drive' => false, 'url' => "/api/photos/{$a}"],
            ['id' => $b, 'name' => 'dr.pdf', 'pdf' => true, 'drive' => false, 'url' => "/api/photos/{$b}"],
            ['id' => $c, 'name' => 'Old form photo', 'pdf' => false, 'drive' => true, 'url' => "/api/photos/{$c}"],
        ]]);
    }

    public function test_the_list_follows_who_may_see_the_request(): void
    {
        $r = $this->request($this->staff('account_specialist'));
        $this->stored($r);

        $this->read($this->staff('account_specialist'), "/api/requests/{$r->id}/photos")->assertOk()->assertExactJson(['photos' => []]);
        $this->assertCount(1, $this->read($this->staff('logistics'), "/api/requests/{$r->id}/photos")->json('photos'));
        $this->assertCount(1, $this->read($this->staff('admin'), "/api/requests/{$r->id}/photos")->json('photos'));
    }

    public function test_the_file_is_sent_inline_and_not_cached(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->request($as);
        $id = $this->stored($r, 'tray photo.jpg');

        $res = $this->read($as, "/api/photos/{$id}")->assertOk();

        $this->assertSame(self::JPEG, $res->streamedContent());
        $this->assertSame('image/jpeg', $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('inline', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
    }

    public function test_a_file_that_cannot_be_shown_is_a_404(): void
    {
        $r = $this->request($this->staff('account_specialist'));
        $id = $this->stored($r);
        $gone = $this->stored($r);
        Storage::disk('local')->delete(DB::table('request_photos')->where('id', $gone)->value('path'));
        $deleted = $this->request();
        $inDeleted = $this->stored($deleted);
        $deleted->delete();
        $admin = $this->staff('admin');

        $this->read($this->staff('account_specialist'), "/api/photos/{$id}")->assertNotFound(); // not their request
        $this->read($admin, "/api/photos/{$gone}")->assertNotFound();
        $this->read($admin, "/api/photos/{$inDeleted}")->assertNotFound();
        $this->read($admin, '/api/photos/99999')->assertNotFound();
        $this->read($admin, "/api/photos/{$id}")->assertOk();
    }

    public function test_a_signed_out_visitor_sees_nothing(): void
    {
        $r = $this->request();
        $id = $this->stored($r);

        $this->read(null, "/api/requests/{$r->id}/photos", 0)->assertUnauthorized();
        $this->read(null, "/api/photos/{$id}", 0)->assertUnauthorized();
    }

    // ---- removing a file while fixing (slice 4d-3) ----

    private function remove(User|Customer|null $who, VoucherRequest $r, int $photo, int $queries = 3)
    {
        app('auth')->forgetGuards();
        $acting = match (true) {
            $who instanceof Customer => $this->withSession(['login_customer_'.sha1(SessionGuard::class) => $who->id]),
            $who instanceof User => $this->withSession(['login_web_'.sha1(SessionGuard::class) => $who->id]),
            default => $this,
        };
        $url = ($who instanceof Customer ? '/api/my' : '/api')."/requests/{$r->id}/photos/{$photo}";

        return $this->assertMaxQueries($queries, fn () => $acting->deleteJson($url));
    }

    private function gone(int $id, bool $gone = true): void
    {
        $path = DB::table('request_photos')->where('id', $id)->value('path');
        $this->assertSame($gone, $path === null);
    }

    public function test_the_assigned_specialist_removes_a_file_of_a_returned_request_in_three_queries(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->request($as, 'returned');
        $id = $this->stored($r);
        $path = DB::table('request_photos')->where('id', $id)->value('path');

        $this->remove($as, $r, $id)->assertOk()->assertJsonPath('removed', $id);

        $this->gone($id);
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, RequestEvent::where('request_id', $r->id)->count(), 'a removal writes no history line');
    }

    public function test_a_file_is_removed_only_while_the_request_is_returned(): void
    {
        $as = $this->staff('account_specialist');
        foreach (['filed', 'endorsed', 'approved'] as $stage) {
            $r = $this->request($as, $stage);
            $id = $this->stored($r);
            $this->remove($as, $r, $id)->assertNotFound();
            $this->gone($id, false);
        }
    }

    public function test_a_file_of_another_request_or_a_drive_link_is_not_removed(): void
    {
        $as = $this->staff('account_specialist');
        $mine = $this->request($as, 'returned');
        $other = $this->request($as, 'returned');
        $id = $this->stored($other);
        $drive = $this->stored($mine, source: 'drive');

        $this->remove($as, $mine, $id)->assertNotFound();
        $this->remove($as, $mine, $drive)->assertNotFound();
        $this->gone($id, false);
        $this->gone($drive, false);
    }

    public function test_a_specialist_cannot_remove_from_another_specialists_request(): void
    {
        $r = $this->request($this->staff('account_specialist'), 'returned');
        $id = $this->stored($r);

        $this->remove($this->staff('account_specialist'), $r, $id)->assertNotFound();
        $this->gone($id, false);
    }

    public function test_a_customer_removes_from_their_own_returned_request_only(): void
    {
        $r = $this->request(null, 'returned');
        $own = $this->stored($r);
        $c = Customer::find($r->customer_id);
        $c->forceFill(['shopify_customer_id' => 'S1', 'is_active' => true, 'password' => 'secret-pass-1'])->save();
        Role::cached(Role::customerId()); // warm, as after the first page of a session

        $theirs = $this->request(null, 'returned');
        $other = $this->stored($theirs);

        $this->remove($c, $theirs, $other)->assertNotFound();
        $this->gone($other, false);
        $this->remove($c, $r, $own)->assertOk();
        $this->gone($own);
    }

    public function test_a_removal_makes_room_for_a_sixth_file_again(): void
    {
        $as = $this->staff('account_specialist');
        $r = $this->request($as, 'returned');
        $ids = array_map(fn () => $this->stored($r), range(1, 6));

        $this->send($as, $r, $this->jpg())->assertStatus(409);
        $this->remove($as, $r, $ids[0])->assertOk();
        $this->send($as, $r, $this->jpg())->assertCreated();
    }

    public function test_a_signed_out_visitor_cannot_remove(): void
    {
        $r = $this->request(null, 'returned');
        $id = $this->stored($r);

        $this->remove(null, $r, $id, 0)->assertUnauthorized();
        $this->gone($id, false);
    }

    /** Slice 12c: an old form photo in Google Drive. Drive's sign-in is skipped: a token sits in the cache. */
    private function drive(VoucherRequest $r, string $file = 'F1le-id_9'): int
    {
        Cache::put('google:token:drive.readonly', 'test-token', 600);

        return DB::table('request_photos')->insertGetId(['request_id' => $r->id, 'source' => 'drive', 'path' => $file, 'name' => 'Old form photo', 'mime' => 'image/jpeg', 'created_at' => now()]);
    }

    private function fakeDrive(int $status = 200, string $body = self::JPEG): void
    {
        Http::fake([
            'www.googleapis.com/drive/v3/files/*' => Http::response(['thumbnailLink' => 'https://lh3.googleusercontent.com/drive-storage/abc=s220']),
            'lh3.googleusercontent.com/*' => Http::response($body, $status, ['Content-Type' => 'image/jpeg']),
        ]);
    }

    public function test_a_drive_photo_is_fetched_after_the_first_open_and_sent_from_disk_after_that(): void
    {
        $this->fakeDrive();
        $admin = $this->staff('admin');
        $r = $this->request();
        $id = $this->drive($r);

        // 2 queries for the answer; the 3rd is the API log row written after it (defer runs inside the test call)
        $this->read($admin, "/api/photos/{$id}", 3)->assertStatus(202)->assertJson(['message' => 'Loading photo…']);
        Storage::disk('local')->assertExists("proofs/{$r->id}/drive-F1le-id_9.jpg");
        Http::assertSent(fn ($q) => $q->url() === 'https://lh3.googleusercontent.com/drive-storage/abc=s1600' && $q->hasHeader('Authorization', 'Bearer test-token'));
        $this->assertSame(['google', 1], [DB::table('api_logs')->value('system'), (int) DB::table('api_logs')->value('ok')]);

        $res = $this->read($admin, "/api/photos/{$id}")->assertOk();
        $this->assertSame(self::JPEG, $res->streamedContent());
        $this->assertSame('image/jpeg', $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
        Http::assertSentCount(2); // the details and the picture, once
    }

    public function test_a_drive_photo_that_fails_is_unavailable_for_ten_minutes(): void
    {
        $this->fakeDrive(200, '<html>not a picture</html>');
        $admin = $this->staff('admin');
        $r = $this->request();
        $id = $this->drive($r);

        $this->read($admin, "/api/photos/{$id}", 3)->assertStatus(202);
        Storage::disk('local')->assertMissing("proofs/{$r->id}/drive-F1le-id_9.jpg");
        $this->assertSame(0, (int) DB::table('api_logs')->value('ok'));

        $this->read($admin, "/api/photos/{$id}")->assertNotFound()->assertJson(['message' => 'Photo unavailable.']);
        Http::assertSentCount(2); // not asked again
        $this->travel(11)->minutes();
        Cache::put('google:token:drive.readonly', 'test-token', 600);
        $this->read($admin, "/api/photos/{$id}", 3)->assertStatus(202);
        Http::assertSentCount(4);
    }

    public function test_a_drive_photo_follows_who_may_see_the_request_and_asks_drive_nothing_otherwise(): void
    {
        $this->fakeDrive();
        $r = $this->request($this->staff('account_specialist'));
        $id = $this->drive($r);

        $this->read($this->staff('account_specialist'), "/api/photos/{$id}")->assertNotFound();
        Http::assertNothingSent();
    }
}
