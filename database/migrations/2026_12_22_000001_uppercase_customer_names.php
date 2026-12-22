<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Customer names are stored in capitals (docs/rules.md, Customers). One update fixes the rows already there.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('update customers set name = upper(name), first_name = upper(first_name), last_name = upper(last_name)');
    }

    public function down(): void {}
};
