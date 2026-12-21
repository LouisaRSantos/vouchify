<?php

namespace Tests;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // A slow test request must not write to the real storage/logs/budget.log.
        config(['logging.channels.budget.path' => storage_path('framework/testing/budget.log')]);

        // Tests never reach BOS or the BVAP item database: both connections become empty in-memory SQLite.
        foreach (['erp', 'bvap'] as $name) {
            config(["database.connections.{$name}" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($name);
        }

        // Each real request is a fresh PHP process. Forget Eloquent's per-process column cache, so query counts
        // here match production (a $guarded model reads its table's columns once per process).
        (fn () => static::$guardableColumns = [])->bindTo(null, Model::class)();
    }

    /**
     * Run $callback and fail if it runs more than $max queries on any connection.
     * Returns what the callback returns.
     */
    protected function assertMaxQueries(int $max, Closure $callback): mixed
    {
        $sql = [];
        $counting = true;

        DB::listen(function (QueryExecuted $query) use (&$sql, &$counting): void {
            if ($counting) {
                $sql[] = $query->sql;
            }
        });

        try {
            $result = $callback();
        } finally {
            $counting = false;
        }

        $this->assertLessThanOrEqual(
            $max,
            count($sql),
            sprintf("Expected at most %d queries, ran %d:\n%s", $max, count($sql), implode("\n", $sql)),
        );

        return $result;
    }
}
