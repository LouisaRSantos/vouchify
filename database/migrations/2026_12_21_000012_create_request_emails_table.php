<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per request event that is (being) mailed to the customer. The unique event_id is what stops a second mail.
        Schema::create('request_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->unique()->constrained('request_events');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->text('error')->nullable(); // why the last attempt failed
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_emails');
    }
};
