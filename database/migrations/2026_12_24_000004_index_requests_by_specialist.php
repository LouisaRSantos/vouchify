<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Everything that says who sees a request and which tab counts it, so the Requests counts, the voucher lists and the RA records
    // never read the requests themselves for it (QA-14).
    private const COLUMNS = ['account_specialist_id', 'source', 'deleted_at', 'stage', 'auto_validated', 'endorsed_at', 'endorsed_by'];

    public function up(): void
    {
        Schema::table('voucher_requests', fn (Blueprint $t) => $t->index(self::COLUMNS, 'voucher_requests_visible_index'));
    }

    public function down(): void
    {
        Schema::table('voucher_requests', fn (Blueprint $t) => $t->dropIndex('voucher_requests_visible_index'));
    }
};
