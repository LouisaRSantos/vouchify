<?php

namespace App\Http\Middleware;

use App\Exceptions\QueryBudgetExceeded;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces the performance budget in docs/optimization.md.
 * One shared instance: AppServiceProvider feeds it every query through a single DB::listen.
 */
class QueryBudget
{
    public const MAX_QUERIES = 3;

    public const SLOW_MS = 200;

    /** Request attribute a route sets to raise its own time limit (only sign-in, see docs/optimization.md). */
    public const SLOW_MS_ATTRIBUTE = 'budget.slow_ms';

    private bool $active = false;

    private float $dbMs = 0.0;

    /** @var list<string> */
    private array $sql = [];

    public function record(QueryExecuted $query): void
    {
        if (! $this->active) {
            return;
        }

        $this->sql[] = $query->sql;
        $this->dbMs += $query->time;

        if (count($this->sql) > self::MAX_QUERIES && app()->environment(['local', 'testing'])) {
            $this->active = false;

            throw new QueryBudgetExceeded(sprintf(
                "Query budget exceeded: %d queries, max %d. Queries so far:\n%s",
                count($this->sql),
                self::MAX_QUERIES,
                implode("\n", $this->sql),
            ));
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Under tests LARAVEL_START is the start of the whole test run, so time from here instead.
        $start = ! app()->runningUnitTests() && defined('LARAVEL_START') ? LARAVEL_START : microtime(true);
        $this->sql = [];
        $this->dbMs = 0.0;
        $this->active = true;

        try {
            $response = $next($request);
        } finally {
            $this->active = false;
        }

        $totalMs = (microtime(true) - $start) * 1000;
        $queries = count($this->sql);

        $response->headers->set('Server-Timing', sprintf(
            'total;dur=%.1f, db;dur=%.1f, queries;desc="%d"',
            $totalMs,
            $this->dbMs,
            $queries,
        ));

        if ($totalMs > $request->attributes->get(self::SLOW_MS_ATTRIBUTE, self::SLOW_MS)) {
            Log::channel('budget')->warning('Slow request', [
                'method' => $request->method(),
                'path' => preg_replace('#/invite/[a-f0-9]{64}#', '/invite/{token}', '/'.ltrim($request->path(), '/')), // an invite token is a secret: never in a log
                'ms' => round($totalMs, 1),
                'queries' => $queries,
            ]);
        }

        return $response;
    }
}
