<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('name', 120)->change();
            $table->string('email', 190)->change();
            $table->unsignedInteger('role_id')->nullable()->after('password');
            $table->boolean('is_active')->default(true)->after('role_id');
            $table->timestamp('last_login_at')->nullable()->after('is_active');
            $table->foreign('role_id')->references('id')->on('roles');
        });

        // Two steps so SQLite (tests) accepts the new column; users is empty when this runs.
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('role_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['role_id']);
            $table->dropColumn(['role_id', 'is_active', 'last_login_at']);
            $table->string('name')->change();
            $table->string('email')->change();
        });
    }
};
