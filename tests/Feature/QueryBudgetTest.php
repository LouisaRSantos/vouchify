<?php

namespace Tests\Feature;

use App\Exceptions\QueryBudgetExceeded;
use App\Http\Middleware\QueryBudget;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\TestCase;

class QueryBudgetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/t/queries/{n}', function (int $n) {
            for ($i = 0; $i < $n; $i++) {
                DB::select('select 1');
            }

            return 'ok';
        });

        Route::get('/t/slow', function () {
            usleep(250_000);

            return 'ok';
        });
    }

    public function test_three_queries_pass_and_report_server_timing(): void
    {
        $response = $this->get('/t/queries/3');

        $response->assertOk();
        $header = $response->headers->get('Server-Timing');
        $this->assertMatchesRegularExpression('/^total;dur=[\d.]+, db;dur=[\d.]+, queries;desc="3"$/', $header);
    }

    public function test_the_fourth_query_throws_in_testing(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(QueryBudgetExceeded::class);
        $this->expectExceptionMessage('4 queries, max 3');

        $this->get('/t/queries/4');
    }

    public function test_the_fourth_query_does_not_throw_in_production(): void
    {
        $this->app['env'] = 'production';

        $response = $this->get('/t/queries/4');

        $response->assertOk();
        $this->assertStringContainsString('queries;desc="4"', $response->headers->get('Server-Timing'));
    }

    public function test_a_slow_request_is_logged_and_a_fast_one_is_not(): void
    {
        $path = storage_path('framework/testing/budget-'.uniqid().'.log');
        config(['logging.channels.budget.path' => $path]);

        try {
            $this->get('/t/queries/1')->assertOk();
            $this->assertFileDoesNotExist($path);

            $this->get('/t/slow')->assertOk();
            $this->assertFileExists($path);
            $this->assertStringContainsString('Slow request', file_get_contents($path));
            $this->assertStringContainsString('/t/slow', file_get_contents($path));
        } finally {
            @unlink($path);
        }
    }

    public function test_a_route_that_raises_its_own_time_limit_is_not_logged_under_it(): void
    {
        Route::get('/t/slow-allowed', function (Request $request) {
            $request->attributes->set(QueryBudget::SLOW_MS_ATTRIBUTE, 600);
            usleep(250_000);

            return 'ok';
        });
        $path = storage_path('framework/testing/budget-'.uniqid().'.log');
        config(['logging.channels.budget.path' => $path]);

        try {
            $this->get('/t/slow-allowed')->assertOk();
            $this->assertFileDoesNotExist($path);
        } finally {
            @unlink($path);
        }
    }

    public function test_queries_outside_a_request_are_not_counted(): void
    {
        for ($i = 0; $i < 10; $i++) {
            DB::select('select 1');
        }

        $this->get('/t/queries/3')->assertOk();

        for ($i = 0; $i < 10; $i++) {
            DB::select('select 1');
        }

        $this->get('/t/queries/3')->assertOk();
    }

    public function test_assert_max_queries_passes_at_the_limit_and_returns_the_result(): void
    {
        $result = $this->assertMaxQueries(2, function () {
            DB::select('select 1');
            DB::select('select 2');

            return 'done';
        });

        $this->assertSame('done', $result);
    }

    public function test_assert_max_queries_fails_over_the_limit_and_lists_the_sql(): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('select 2');

        $this->assertMaxQueries(1, function () {
            DB::select('select 1');
            DB::select('select 2');
        });
    }
}
