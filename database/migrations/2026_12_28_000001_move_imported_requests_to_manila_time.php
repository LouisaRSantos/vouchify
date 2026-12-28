<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The old sheet's submission_date is GMT, and was copied as if it were Manila time: 8 hours early (SheetImporter reads it right now). */
return new class extends Migration
{
    public function up(): void
    {
        $this->move('+8');
    }

    public function down(): void
    {
        $this->move('-8');
    }

    private function move(string $hours): void
    {
        DB::table('voucher_requests')->where('source', 'import')->update(['created_at' => DB::raw(DB::getDriverName() === 'sqlite'
            ? "datetime(created_at, '{$hours} hours')"
            : "date_add(created_at, interval {$hours} hour)")]);
    }
};
