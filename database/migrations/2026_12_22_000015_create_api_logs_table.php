<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // One row per call Vouchify makes to Shopify, the ERP or email (slice 24a, docs/rules.md, Logging). Append only: never updated or deleted.
    public function up(): void
    {
        Schema::create('api_logs', function (Blueprint $t) {
            $t->id();
            $t->string('system', 10); // shopify, erp, email
            $t->string('call', 60);
            $t->string('endpoint');
            $t->unsignedSmallInteger('status_code')->nullable(); // the HTTP status; null for the ERP and email (not HTTP)
            $t->unsignedInteger('duration_ms');
            $t->boolean('ok');
            $t->unsignedBigInteger('request_id')->nullable();
            $t->text('request')->nullable(); // masked JSON, 4 KB at most
            $t->text('response')->nullable(); // a masked summary, never the rows Shopify or BOS sent
            $t->timestamp('created_at')->useCurrent();
            $t->index('created_at');
            $t->index(['system', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_logs');
    }
};
