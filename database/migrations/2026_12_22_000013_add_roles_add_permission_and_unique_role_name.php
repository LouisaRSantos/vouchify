<?php

use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Role CRUD (slice 22b-1): `roles.add` (an extra action of the Roles page, given to Admin only; a fresh install gets the same from the
 * seeder) and a unique role name. Roles are never deleted, so a name is never freed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->unique('name');
        });

        DB::table('permissions')->insertOrIgnore(['code' => 'roles.add', 'name' => 'Add roles', 'group' => 'System']);

        $permission = DB::table('permissions')->where('code', 'roles.add')->value('id');
        foreach (DB::table('roles')->where('code', 'admin')->pluck('id') as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permission]);
        }

        Role::forgetCache();
    }

    public function down(): void
    {
        $permission = DB::table('permissions')->where('code', 'roles.add')->value('id');
        if ($permission) {
            DB::table('role_permissions')->where('permission_id', $permission)->delete();
            DB::table('permissions')->where('id', $permission)->delete();
        }

        Schema::table('roles', function (Blueprint $table) {
            $table->dropUnique(['name']);
        });

        Role::forgetCache();
    }
};
