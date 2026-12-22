<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Items (slice 19a): a read-only copy of the BOS item master (view `vw_items_dbase`), so the Items screen never reads BOS.
 * `code` is the BOS item code, the same one `request_lines.item_code` holds. Plus the permission `items.view`, given to
 * Admin only (a fresh install gets the same result from the seeder).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name', 255);
            $table->string('type', 40)->nullable(); // BOS class without "TE_": White, Brown, Quail...
            $table->string('unit', 20)->nullable();
            $table->decimal('pcs_per_unit', 12, 3)->nullable(); // from BOS, never assumed
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        DB::table('permissions')->insertOrIgnore(['code' => 'items.view', 'name' => 'View items', 'group' => 'Reference data']);
        $permission = DB::table('permissions')->where('code', 'items.view')->value('id');
        foreach (DB::table('roles')->where('code', 'admin')->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permission]);
        }

        Role::forgetCache();
    }

    public function down(): void
    {
        $permission = DB::table('permissions')->where('code', 'items.view')->value('id');
        if ($permission) {
            DB::table('role_permissions')->where('permission_id', $permission)->delete();
            DB::table('permissions')->where('id', $permission)->delete();
        }

        Schema::dropIfExists('items');
        Role::forgetCache();
    }
};
