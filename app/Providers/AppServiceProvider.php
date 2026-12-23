<?php

namespace App\Providers;

use App\Http\Middleware\QueryBudget;
use App\Models\Customer;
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
        Gate::before(fn ($user, string $ability) => ($user instanceof User || $user instanceof Customer) && $user->hasPermission($ability) ?: null);

        // The filing form (new, or Fix and resend) opens for either: add files a new request, edit fixes a returned one.
        Gate::define('requests.form', fn ($user) => ($user instanceof User || $user instanceof Customer) && ($user->hasPermission('requests.add') || $user->hasPermission('requests.edit')));
    }
}
