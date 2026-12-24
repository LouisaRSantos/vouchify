<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The Dashboard, Audit logs, API logs and the bell are answered from an index, not from the rows (QA-14). table => name => [columns, the index it replaces]
    private const INDEXES = [
        'activity_logs' => ['activity_logs_time_index' => [['created_at', 'action', 'actor_type', 'actor_id'], ['created_at']]],
        'request_events' => [
            'request_events_time_index' => [['created_at', 'action', 'actor_type', 'actor_id', 'request_id'], ['created_at']],
            // replaces the plain request_id one of the foreign key (FOREIGN)
            'request_events_moved_index' => [['request_id', 'to_stage', 'created_at'], null],
        ],
        'api_logs' => [
            'api_logs_time_index' => [['created_at', 'system', 'ok', 'duration_ms'], ['created_at']],
            'api_logs_system_index' => [['system', 'created_at', 'ok', 'duration_ms'], ['system', 'created_at']],
        ],
        'voucher_requests' => ['voucher_requests_open_index' => [['stage', 'source', 'deleted_at', 'created_at'], ['stage']]],
        'vouchers' => ['vouchers_used_index' => [['status', 'used_at', 'amount'], null]],
    ];

    /** The foreign key always needs an index to lean on. MySQL made this one, and may or may not drop it by itself once another fits; SQLite has none. */
    private const FOREIGN = 'request_events_request_id_foreign';

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $t) use ($indexes) {
                foreach ($indexes as $name => [$columns, $old]) {
                    $t->index($columns, $name);
                    if ($old) {
                        $t->dropIndex($old);
                    }
                }
            });
        }
        if (Schema::hasIndex('request_events', self::FOREIGN)) {
            Schema::table('request_events', fn (Blueprint $t) => $t->dropIndex(self::FOREIGN));
        }
    }

    public function down(): void
    {
        if (! Schema::hasIndex('request_events', self::FOREIGN)) {
            Schema::table('request_events', fn (Blueprint $t) => $t->index('request_id', self::FOREIGN));
        }

        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $t) use ($indexes) {
                foreach ($indexes as $name => [$columns, $old]) {
                    if ($old) {
                        $t->index($old);
                    }
                    $t->dropIndex($name);
                }
            });
        }
    }
};
