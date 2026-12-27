<?php

namespace App\Providers;

use App\Http\Middleware\QueryBudget;
use App\Models\Customer;
use App\Models\User;
use App\Support\SettingRules;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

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

        // Test email (docs/rules.md): while on, every email goes to the one test address. Read with all(), never cached():
        // a cold cache must not answer "off" and mail the real person. On with no address: fail, so nothing goes out.
        Event::listen(function (MessageSending $event): void {
            $set = SettingRules::all();
            if (! $set['test_mail_on']) {
                return;
            }
            if ($set['test_mail_to'] === '') {
                throw new RuntimeException('Test email is on but has no address.');
            }
            $mail = $event->message;
            $for = implode(', ', array_map(fn ($to) => $to->getAddress(), $mail->getTo()));
            $mail->getHeaders()->remove('Cc');
            $mail->getHeaders()->remove('Bcc');
            $mail->to($set['test_mail_to'])->subject("[TEST, for {$for}] {$mail->getSubject()}");
        });

        // @can('vouchers.view'), $user->can(...) and the can: middleware all check permission codes against
        // the role's cached list. Returning null (not false) lets any other gate rule still decide.
        Gate::before(fn ($user, string $ability) => ($user instanceof User || $user instanceof Customer) && $user->hasPermission($ability) ?: null);

        // The filing form (new, or Fix and resend) opens for either: add files a new request, edit fixes a returned one.
        Gate::define('requests.form', fn ($user) => ($user instanceof User || $user instanceof Customer) && ($user->hasPermission('requests.add') || $user->hasPermission('requests.edit')));
    }
}
