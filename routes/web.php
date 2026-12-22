<?php

use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\CustomerCodeController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\PulseController;
use App\Http\Controllers\ReferenceController;
use App\Http\Controllers\RequestController;
use App\Http\Controllers\RequestDetailController;
use App\Http\Controllers\RequestFixController;
use App\Http\Controllers\RequestReviewController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TeamController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/home');

Route::middleware('guest')->group(function () {
    Route::view('/login', 'auth.login')->name('login');
    Route::post('/login', [SessionController::class, 'store']);
    Route::get('/auth/google', [GoogleController::class, 'redirect']);
    Route::get('/auth/google/callback', [GoogleController::class, 'callback']);
});

// no-store: the Back button after logging out must not show a cached signed-in page
Route::middleware(['auth', 'active', 'no-store'])->group(function () {
    // placeholder until the staff layout (slice 2c)
    Route::view('/home', 'home')->name('home');
    Route::get('/api/me', MeController::class);

    // The admin Dashboard: three small endpoints, loaded together (docs/optimization.md). users.manage is what makes Home the Dashboard.
    Route::middleware('can:users.manage')->prefix('api/dashboard')->group(function () {
        Route::get('/', [DashboardController::class, 'index']);
        Route::get('/eggs', [DashboardController::class, 'eggs']);
        Route::get('/vouchers', [DashboardController::class, 'vouchers']);
    });

    // Reference data (docs/design.md, Components). The pages are shells; the lists come from /api/{kind}.
    Route::middleware('can:reference.manage')->group(function () {
        Route::view('/issues', 'reference', ['k' => 'issues', 'kind' => 'issue-types', 'title' => 'Issue types', 'one' => 'issue type',
            'about' => 'The choices customers get when they file a request.', 'icon' => 'M12 4 3 19.500h18zM12 10v4M12 17v.01'])->name('issues.index');
        Route::view('/reasons', 'reference', ['k' => 'reasons', 'kind' => 'return-reasons', 'title' => 'Return reasons', 'one' => 'return reason',
            'about' => 'The reasons given when a request is returned.', 'icon' => 'M9 5 4 10l5 5M4 10h10a5 5 0 0 1 0 10h-3'])->name('reasons.index');
        Route::prefix('api/{kind}')->where(['kind' => 'issue-types|return-reasons', 'id' => '[0-9]+'])->controller(ReferenceController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::patch('/{id}', 'update');
        });
    });

    // People and roles (slice 14a). The page is a shell; the people come from /api/team.
    Route::middleware('can:users.manage')->group(function () {
        Route::view('/team', 'team')->name('team.index');
        Route::get('/api/team', [TeamController::class, 'index']);
        Route::get('/api/team/roles', [TeamController::class, 'roles']);
        Route::put('/api/team/roles/{role}/permissions/{code}', [TeamController::class, 'setPermission'])->whereNumber('role');
        Route::post('/api/team', [TeamController::class, 'store']);
        Route::patch('/api/team/{id}', [TeamController::class, 'update'])->whereNumber('id');
    });

    // System configuration (slice 13). The page is a shell; the values come from /api/settings.
    Route::middleware('can:settings.manage')->group(function () {
        Route::view('/settings', 'settings')->name('settings.index');
        Route::get('/api/settings', [SettingsController::class, 'index']);
        Route::put('/api/settings/{key}', [SettingsController::class, 'update'])->where('key', '[a-z_]+');
    });

    // The Shopify customer list (slice 11b). The page is a shell; the rows come from /api/customers.
    Route::middleware('can:customers.manage')->group(function () {
        Route::view('/customers', 'customers')->name('customers.index');
        Route::get('/api/customers', [CustomerController::class, 'index']);
        // The BOS codes under a customer (slice 15c)
        Route::get('/api/customers/{id}/codes', [CustomerCodeController::class, 'index'])->whereNumber('id');
        Route::post('/api/customers/{id}/codes', [CustomerCodeController::class, 'store'])->whereNumber('id');
        Route::patch('/api/customers/{id}/codes/{code}', [CustomerCodeController::class, 'update'])->whereNumber(['id', 'code']);
        Route::delete('/api/customers/{id}/codes/{code}', [CustomerCodeController::class, 'destroy'])->whereNumber(['id', 'code']);
    });

    // Requests: filing is for people with requests.file. The list is for requests.view_all (everything) or
    // requests.view_own (only the requests assigned to them): see RequestController::index.
    Route::middleware('can:requests.file')->group(function () {
        Route::view('/requests/new', 'file')->name('requests.create');
        Route::get('/api/requests/options', [RequestController::class, 'options']);
        Route::post('/api/customers', [CustomerController::class, 'store']);
        Route::post('/api/requests', [RequestController::class, 'store']);
        // Fix and resend: the filing form again, for a returned request
        Route::view('/requests/{id}/fix', 'file', ['fix' => true])->whereNumber('id')->name('requests.fix');
        Route::post('/api/requests/{id}/fix', [RequestFixController::class, 'store'])->whereNumber('id');
    });
    Route::middleware('can:requests.view')->group(function () {
        Route::view('/requests', 'requests')->name('requests.index');
        Route::view('/requests/{id}', 'request')->whereNumber('id')->name('requests.show');
        Route::get('/api/pulse', PulseController::class); // the live-update stamp, polled every 30 s
        Route::get('/api/requests', [RequestController::class, 'index']);
        Route::get('/api/requests/{id}', [RequestDetailController::class, 'show'])->whereNumber('id');
        Route::get('/api/requests/{id}/history', [RequestDetailController::class, 'history'])->whereNumber('id');
        // The review actions; each action checks its own permission (requests.verify or requests.approve)
        Route::get('/api/requests/reasons', [RequestReviewController::class, 'reasons']);
        Route::post('/api/requests/{id}/review', [RequestReviewController::class, 'store'])->whereNumber('id');
        Route::post('/api/requests/{id}/cover', [RequestReviewController::class, 'cover'])->whereNumber('id'); // slice 10b
    });

    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
});
