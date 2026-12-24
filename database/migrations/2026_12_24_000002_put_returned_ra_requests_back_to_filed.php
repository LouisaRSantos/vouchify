<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * QA-06: an RA request is never returned to the customer any more. The ones already returned would wait for ever (nobody can fix
 * them), so they go back to filed, where their account specialist approves them, each with a `reopened` event.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('voucher_requests')->where('source', 'ra')->where('stage', 'returned')->select('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $r) {
                    DB::transaction(function () use ($r) {
                        $moved = DB::table('voucher_requests')->where('id', $r->id)->where('stage', 'returned')
                            ->update(['stage' => 'filed', 'remarks' => null, 'updated_at' => now()]);
                        if ($moved) {
                            DB::table('request_events')->insert([
                                'request_id' => $r->id, 'actor_type' => 'system', 'action' => 'reopened', 'from_stage' => 'returned', 'to_stage' => 'filed',
                                'note' => 'RA requests are no longer returned to the customer; back with the account specialist.', 'created_at' => now(),
                            ]);
                        }
                    });
                }
            });
    }

    public function down(): void
    {
        // Nothing to undo: request events are never deleted, and a filed RA request is right in both versions.
    }
};
