<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proof photos and PDFs (slice 4d-1). `upload` rows hold a path under storage/app/private/proofs/{request_id}/;
 * `drive` rows (imported requests, a later slice) will hold a Drive file ID in `path`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('voucher_requests');
            $table->enum('source', ['upload', 'drive'])->default('upload');
            $table->string('path', 255);
            $table->string('name', 120)->nullable(); // the file's own name, shown as its caption
            $table->string('mime', 50)->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_photos');
    }
};
