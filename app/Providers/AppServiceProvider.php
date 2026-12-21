<?php

namespace App\Providers;

use App\Http\Middleware\QueryBudget;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(QueryBudget::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DB::listen(fn (QueryExecuted $query) => $this->app->make(QueryBudget::class)->record($query));

        // @can('vouchers.view'), $user->can(...) and the can: middleware all check permission codes against
        // the role's cached list. Returning null (not false) lets any other gate rule still decide.
        Gate::before(fn (User $user, string $ability) => $user->hasPermission($ability) ?: null);

        // The Requests list and screen: everything with view_all, or only the requests assigned to the person with view_own.
        Gate::define('requests.view', fn (User $user) => $user->hasPermission('requests.view_all') || $user->hasPermission('requests.view_own'));
    }
}
