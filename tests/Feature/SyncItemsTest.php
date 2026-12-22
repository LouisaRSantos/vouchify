<?php

namespace Tests\Feature;

use App\Jobs\SyncItems;
use App\Models\Item;
use App\Models\SyncRun;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The item copy reads only the faked BOS view (`bvap`, in-memory); nothing reaches BOS. */
class SyncItemsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::connection('bvap')->create('vw_items_dbase', function (Blueprint $t) {
            $t->text('i_ebtitemcode')->nullable();
            $t->text('i_ebtitemdesc');
            $t->string('i_class', 30)->nullable();
            $t->string('i_bositemcode', 30);
            $t->string('i_uom', 20)->nullable();
            $t->decimal('i_pcsperuom', 25, 6)->nullable();
        });
        DB::connection('bvap')->table('vw_items_dbase')->insert([
            ['i_bositemcode' => '14000000', 'i_ebtitemdesc' => 'CAGE FREE 10S B1T1', 'i_class' => 'TE_BROWN', 'i_uom' => 'BDL', 'i_pcsperuom' => '20.000000'],
            ['i_bositemcode' => '14000001', 'i_ebtitemdesc' => 'MIXED TRAY', 'i_class' => 'TE_WHITE_BROWN', 'i_uom' => 'TRA', 'i_pcsperuom' => '30.000000'],
            ['i_bositemcode' => '14000002', 'i_ebtitemdesc' => 'LOOSE', 'i_class' => '', 'i_uom' => '', 'i_pcsperuom' => null],
        ]);
    }

    public function test_copies_the_bos_items_with_readable_types(): void
    {
        (new SyncItems)->handle();

        $a = Item::where('code', '14000000')->sole();
        $this->assertEquals(['CAGE FREE 10S B1T1', 'Brown', 'BDL', 20], [$a->name, $a->type, $a->unit, $a->pcs_per_unit]);
        $this->assertSame('White Brown', Item::where('code', '14000001')->value('type'));
        $loose = Item::where('code', '14000002')->sole();
        $this->assertSame([null, null, null], [$loose->type, $loose->unit, $loose->pcs_per_unit]);

        $run = SyncRun::sole();
        $this->assertSame(['items', 'done', 3, 3], [$run->type, $run->status, $run->counts['seen'], $run->counts['added']]);
        $log = DB::table('api_logs')->sole(); // slice 24a
        $this->assertSame(['erp', 'Sync items', 1, '{"rows":3}'], [$log->system, $log->call, $log->ok, $log->response]);
    }

    public function test_a_second_run_updates_without_duplicating_and_keeps_items_that_left_the_view(): void
    {
        (new SyncItems)->handle();
        DB::connection('bvap')->table('vw_items_dbase')->where('i_bositemcode', '14000000')->update(['i_ebtitemdesc' => 'RENAMED', 'i_pcsperuom' => '10']);
        DB::connection('bvap')->table('vw_items_dbase')->where('i_bositemcode', '14000002')->delete();

        (new SyncItems)->handle();

        $this->assertSame(3, Item::count());
        $this->assertEquals(['RENAMED', 10], [Item::where('code', '14000000')->value('name'), Item::where('code', '14000000')->value('pcs_per_unit')]);
        $this->assertSame([2, 0], [SyncRun::latest('id')->first()->counts['seen'], SyncRun::latest('id')->first()->counts['added']]);
    }

    public function test_a_failed_read_is_one_failed_run_with_no_details(): void
    {
        Schema::connection('bvap')->drop('vw_items_dbase');

        (new SyncItems)->handle();

        $run = SyncRun::sole();
        $this->assertSame(['failed', 'QueryException'], [$run->status, $run->error]);
        $this->assertSame(0, Item::count());
    }

    public function test_the_job_stays_inside_its_query_budget(): void
    {
        // 1 run row, 1 BOS read, 1 api_logs row, 1 count, 1 upsert, 1 count, 1 run update
        $this->assertMaxQueries(7, fn () => (new SyncItems)->handle());
    }

    public function test_the_job_runs_when_it_is_dispatched_on_the_queue(): void
    {
        // phpunit uses the sync queue driver: this is what `queue:work` does with the Sync button's job
        SyncItems::dispatch();

        $this->assertSame(3, Item::count());
        $this->assertSame('done', SyncRun::sole()->status);
    }

    public function test_items_view_goes_to_admin_only_and_the_seeder_agrees(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $holders = DB::table('role_permissions as rp')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->join('roles as r', 'r.id', '=', 'rp.role_id')
            ->whereIn('p.code', ['items.view', 'items.sync'])
            ->pluck('r.code')->all();

        $this->assertSame(['admin', 'admin'], $holders); // both codes, Admin only
    }
}
