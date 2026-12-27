<?php

use App\Http\Controllers\ApiLogController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\InviteController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\Auth\WelcomeController;
use App\Http\Controllers\CustomerCodeController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\LogController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\MyFileController;
use App\Http\Controllers\MyHomeController;
use App\Http\Controllers\MyOrderController;
use App\Http\Controllers\MyPreviewController;
use App\Http\Controllers\MyRequestController;
use App\Http\Controllers\MyRequestDetailController;
use App\Http\Controllers\MyVoucherController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PulseController;
use App\Http\Controllers\RaController;
use App\Http\Controllers\ReferenceController;
use App\Http\Controllers\RequestController;
use App\Http\Controllers\RequestDetailController;
use App\Http\Controllers\RequestFindController;
use App\Http\Controllers\RequestFixController;
use App\Http\Controllers\RequestPhotoController;
use App\Http\Controllers\RequestResendController;
use App\Http\Controllers\RequestReviewController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StaffHomeController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\VoucherCheckController;
use App\Http\Controllers\VoucherController;
use App\Http\Controllers\WalkthroughController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/home');

// The privacy policy: public and the same for everyone, signed in or not. A static page, 0 queries.
Route::view('/privacy', 'privacy')->name('privacy');

Route::middleware('guest:web,customer')->group(function () {
    Route::view('/login', 'auth.login')->name('login');
    Route::post('/login', [SessionController::class, 'store']);
    Route::get('/auth/google', [GoogleController::class, 'redirect']);
    Route::get('/auth/google/callback', [GoogleController::class, 'callback']);
});

// Forgot password (slice 21c): an emailed code. Public, for people who are not signed in.
Route::middleware(['guest:web,customer', 'no-store'])->group(function () {
    Route::view('/forgot', 'auth.login', ['panel' => 'forgot'])->name('forgot'); // the sign-in card, slid to Forgot password
    Route::post('/api/forgot', [ForgotPasswordController::class, 'send'])->middleware('throttle:5,1');
    Route::post('/api/forgot/reset', [ForgotPasswordController::class, 'reset'])->middleware('throttle:10,1');

    // Set up your account (slice 30a): the same page and code flow for customers, with its own endpoints, mail and table.
    Route::view('/welcome', 'auth.login', ['panel' => 'welcome'])->name('welcome');
    Route::post('/api/welcome', [WelcomeController::class, 'send'])->middleware('throttle:5,1');
    Route::post('/api/welcome/reset', [WelcomeController::class, 'reset'])->middleware('throttle:10,1');
});

// The emailed set-password link (slice 21b). Public: the person has no password yet, or is replacing it. The token is 64 hex characters.
Route::middleware('no-store')->where(['token' => '[a-f0-9]{64}'])->group(function () {
    Route::view('/invite/{token}', 'auth.invite')->name('invite');
    Route::middleware('throttle:10,1')->group(function () {
        Route::get('/api/invite/{token}', [InviteController::class, 'check']);
        Route::post('/api/invite/{token}', [InviteController::class, 'store']);
    });
});

// Staff and customers both: Home, who am I, and sign-out. Everything else below accepts the staff guard only, so a customer
// reaches none of it (slice 30a). `auth:web,customer` makes whichever guard matched the default one for the request.
Route::middleware(['auth:web,customer', 'active', 'no-store'])->group(function () {
    Route::get('/home', HomeController::class)->name('home');
    Route::get('/api/me', MeController::class);
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
    // the bell (slices 27a, 35): the list, polled on the Settings interval, and the read marker. Who hears what is decided by
    // permission in App\Support\Notifications (no requests.view: an empty list and no events query), so staff and customers share it.
    Route::get('/api/notifications', [NotificationController::class, 'index']);
    Route::post('/api/notifications/read', [NotificationController::class, 'read']);
    // the Guide: that this account has seen it, and its language (the steps come with /api/me)
    Route::post('/api/walkthrough', WalkthroughController::class)->middleware('throttle:30,1,walkthrough');
});

// The customer's own pages (slice 31a): the customer guard only, so staff reach none of them. Each route checks the Customer role's permission.
Route::middleware(['auth:customer', 'active', 'no-store', 'can:requests.view'])->group(function () {
    Route::view('/my-requests', 'my-requests')->name('my.requests');
    Route::get('/api/my/requests', [MyRequestController::class, 'index']);
    // one of their own requests (slice 31b): the page is a shell; the request, its history and its proof come from these
    Route::view('/my-requests/{id}', 'my-request')->whereNumber('id')->name('my.request');
    Route::controller(MyRequestDetailController::class)->whereNumber('id')->group(function () {
        Route::get('/api/my/requests/{id}', 'show');
        Route::get('/api/my/requests/{id}/history', 'history');
        Route::get('/api/my/requests/{id}/photos', 'photos');
        Route::get('/api/my/photos/{id}', 'photo');
    });
});

// Customer filing (slice 33): a new request with requests.add, Fix and resend with requests.edit; the form's options open for either.
// The customer is the signed-in one; photos share the staff controller, which scopes a customer to their own requests.
Route::middleware(['auth:customer', 'active', 'no-store'])->group(function () {
    Route::get('/api/my/file/options', [MyFileController::class, 'options'])->middleware('can:requests.form');
    // the filing form's "Which delivery?" (slice 34d): the DRs of one of their own orders
    Route::get('/api/my/orders/{name}/drs', [MyOrderController::class, 'drs'])->where('name', '#?[A-Za-z0-9-]{1,20}')->middleware('can:requests.form');
    Route::middleware('can:requests.add')->group(function () {
        Route::view('/file', 'file', ['mine' => true])->name('my.file');
        Route::post('/api/my/requests', [MyFileController::class, 'store'])->middleware('throttle:10,1,my-file');
        Route::post('/api/my/requests/{id}/photos', [RequestPhotoController::class, 'store'])->whereNumber('id')->middleware('throttle:30,1,my-photo');
    });
    Route::middleware('can:requests.edit')->group(function () {
        Route::view('/my-requests/{id}/fix', 'file', ['mine' => true, 'fix' => true])->whereNumber('id')->name('my.fix');
        Route::post('/api/my/requests/{id}/fix', [MyFileController::class, 'fix'])->whereNumber('id')->middleware('throttle:10,1,my-file');
        // the same form for a request the RA app started: the customer checks it once
        Route::view('/my-requests/{id}/confirm', 'file', ['mine' => true, 'fix' => true, 'confirm' => true])->whereNumber('id')->name('my.confirm');
        Route::post('/api/my/requests/{id}/confirm', [MyFileController::class, 'confirm'])->whereNumber('id')->middleware('throttle:10,1,my-file');
        Route::delete('/api/my/requests/{id}/photos/{photo}', [RequestPhotoController::class, 'destroy'])->whereNumber(['id', 'photo'])->middleware('throttle:30,1,my-photo'); // slice 4d-3
    });
});

// The customer's Home data (slice 32b): any signed-in customer; the controller leaves out the part the Customer role may not see.
Route::middleware(['auth:customer', 'active', 'no-store'])->get('/api/my/home', MyHomeController::class);

// The customer's own orders (slice 34b, docs/rules.md, Orders): any signed-in customer, their own only; staff have none (they have Shopify).
Route::middleware(['auth:customer', 'active', 'no-store'])->group(function () {
    Route::view('/my-orders', 'my-orders')->name('my.orders');
    Route::get('/api/my/orders', MyOrderController::class);
    // the tester account's customer preview switch (docs/rules.md, Customer preview); the controller lets only that one account through
    Route::post('/api/my/preview', MyPreviewController::class)->middleware('throttle:20,1');
});

// The customer's own vouchers (slice 32a): its own group, because it needs vouchers.view, not requests.view.
Route::middleware(['auth:customer', 'active', 'no-store', 'can:vouchers.view'])->group(function () {
    Route::view('/my-vouchers', 'my-vouchers')->name('my.vouchers');
    Route::get('/api/my/vouchers', [MyVoucherController::class, 'index']);
});

// no-store: the Back button after logging out must not show a cached signed-in page
Route::middleware(['auth', 'active', 'no-store'])->group(function () {

    // The admin Dashboard: three small endpoints, loaded together (docs/optimization.md). dashboard.view is what makes Home the Dashboard.
    Route::middleware('can:dashboard.view')->prefix('api/dashboard')->group(function () {
        Route::get('/', [DashboardController::class, 'index']);
        Route::get('/eggs', [DashboardController::class, 'eggs']);
        Route::get('/vouchers', [DashboardController::class, 'vouchers']);
    });

    // The BOS item list (slice 19b, read only). The page is a shell; the rows come from /api/items.
    Route::middleware('can:items.view')->group(function () {
        Route::view('/items', 'items')->name('items.index');
        Route::get('/api/items', [ItemController::class, 'index']);
        Route::get('/api/items/{code}/claims', [ItemController::class, 'claims']);
    });
    Route::post('/api/items/sync', [ItemController::class, 'sync'])->middleware('can:items.sync');

    // The staff Vouchers page (slice 26a). The page is a shell; the rows come from /api/vouchers. Resend email is the route of slice 18b.
    Route::middleware('can:vouchers.view')->group(function () {
        Route::view('/vouchers', 'vouchers')->name('vouchers.index');
        Route::get('/api/vouchers', [VoucherController::class, 'index']);
        Route::get('/api/vouchers/customers', [VoucherController::class, 'customers']); // the Customer picker (slice 26b)
        Route::post('/api/vouchers/{id}/check', [VoucherCheckController::class, 'store'])->whereNumber('id')->middleware('can:vouchers.check'); // Needs a look
    });

    // RA records (slice 28, read only). The page is a shell; the rows come from /api/ras.
    Route::middleware('can:ras.view')->group(function () {
        Route::view('/ras', 'ras')->name('ras.index');
        Route::get('/api/ras', [RaController::class, 'index']);
    });

    // Reference data (docs/design.md, Components). The pages are shells; the lists come from /api/{kind}.
    Route::view('/issues', 'reference', ['k' => 'issues', 'kind' => 'issue-types', 'title' => 'Issue types', 'one' => 'issue type',
        'about' => 'The choices customers get when they file a request.', 'icon' => 'M12 4 3 19.500h18zM12 10v4M12 17v.01'])->middleware('can:issues.view')->name('issues.index');
    Route::view('/reasons', 'reference', ['k' => 'reasons', 'kind' => 'return-reasons', 'title' => 'Return reasons', 'one' => 'return reason',
        'about' => 'The reasons given when a request is returned.', 'icon' => 'M9 5 4 10l5 5M4 10h10a5 5 0 0 1 0 10h-3'])->middleware('can:reasons.view')->name('reasons.index');
    // each call checks issues.* or reasons.* (view, add, edit) for its kind: see ReferenceController
    Route::prefix('api/{kind}')->where(['kind' => 'issue-types|return-reasons', 'id' => '[0-9]+'])->controller(ReferenceController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::patch('/{id}', 'update');
    });

    // Users (slice 21). The page is a shell; the people come from /api/users.
    Route::middleware('can:users.view')->group(function () {
        Route::view('/users', 'users')->name('users.index');
        Route::get('/api/users', [TeamController::class, 'index']);
    });
    Route::post('/api/users', [TeamController::class, 'store'])->middleware('can:users.add');
    Route::patch('/api/users/{id}', [TeamController::class, 'update'])->whereNumber('id')->middleware('can:users.edit');

    // Roles (slice 22a, was /team). The page is a shell; the roles come from /api/roles.
    Route::middleware('can:roles.view')->group(function () {
        Route::view('/roles', 'roles')->name('roles.index');
        Route::get('/api/roles', [RoleController::class, 'index']);
    });
    Route::post('/api/roles', [RoleController::class, 'store'])->middleware('can:roles.add');
    Route::patch('/api/roles/{id}', [RoleController::class, 'update'])->whereNumber('id')->middleware('can:roles.edit');
    Route::put('/api/roles/{role}/permissions/{code}', [RoleController::class, 'setPermission'])->whereNumber('role')->middleware('can:roles.edit');
    Route::put('/api/roles/{role}/permissions', [RoleController::class, 'setPermissions'])->whereNumber('role')->middleware('can:roles.edit');

    // Audit logs (slice 23a, read only, append only: there is no write route). The page is a shell; the rows come from /api/logs.
    Route::middleware('can:logs.view')->group(function () {
        Route::view('/logs', 'logs')->name('logs.index');
        Route::get('/api/logs', [LogController::class, 'index']);
        Route::get('/api/logs/people', [LogController::class, 'people']); // the Who picker
    });

    // API logs (slice 24b, read only: the rows are written by the jobs that make the calls). The page is a shell; the rows come from /api/api-logs.
    Route::middleware('can:api.view')->group(function () {
        Route::view('/api-logs', 'api-logs')->name('api.index');
        Route::get('/api/api-logs', [ApiLogController::class, 'index']);
        Route::get('/api/api-logs/{id}', [ApiLogController::class, 'show'])->whereNumber('id');
    });

    // System configuration (slice 13). The page is a shell; the values come from /api/settings.
    Route::middleware('can:settings.view')->group(function () {
        Route::view('/settings', 'settings')->name('settings.index');
        Route::get('/api/settings', [SettingsController::class, 'index']);
    });
    Route::put('/api/settings/{key}', [SettingsController::class, 'update'])->where('key', '[a-z_]+')->middleware('can:settings.edit');
    Route::post('/api/settings/jobs/{key}/run', [SettingsController::class, 'run'])->where('key', '[a-z_]+')->middleware('can:settings.run');
    Route::post('/api/settings/connections/{name}/test', [SettingsController::class, 'test'])->where('name', '[a-z_]+')->middleware('can:settings.run');

    // The Shopify customer list (slice 11b). The page is a shell; the rows come from /api/customers.
    Route::middleware('can:customers.view')->group(function () {
        Route::view('/customers', 'customers')->name('customers.index');
        Route::get('/api/customers', [CustomerController::class, 'index']);
        // The BOS codes under a customer (slice 15c): read with view, change with edit
        Route::get('/api/customers/{id}/codes', [CustomerCodeController::class, 'index'])->whereNumber('id');
    });
    Route::middleware('can:customers.edit')->group(function () {
        Route::post('/api/customers/{id}/codes', [CustomerCodeController::class, 'store'])->whereNumber('id');
        Route::patch('/api/customers/{id}/codes/{code}', [CustomerCodeController::class, 'update'])->whereNumber(['id', 'code']);
        Route::delete('/api/customers/{id}/codes/{code}', [CustomerCodeController::class, 'destroy'])->whereNumber(['id', 'code']);
    });

    // Requests: filing is for people with requests.add, fixing a returned one for requests.edit. The list is for
    // requests.view: with requests.every it shows everything, without it only the requests assigned to them
    // (see RequestController::index).
    Route::get('/api/requests/options', [RequestController::class, 'options'])->middleware('can:requests.form');
    Route::get('/api/requests/customers', [CustomerController::class, 'lookup'])->middleware('can:requests.form'); // the filing form's customer picker (slice 4e)
    Route::middleware('can:requests.add')->group(function () {
        Route::view('/requests/new', 'file')->name('requests.create');
        Route::post('/api/customers', [CustomerController::class, 'store']);
        Route::post('/api/requests', [RequestController::class, 'store']);
        // Proof photos and PDFs, one file a call (slice 4d-1)
        Route::post('/api/requests/{id}/photos', [RequestPhotoController::class, 'store'])->whereNumber('id')->middleware('throttle:60,1,photo');
    });
    Route::middleware('can:requests.edit')->group(function () {
        // Fix and resend: the filing form again, for a returned request
        Route::view('/requests/{id}/fix', 'file', ['fix' => true])->whereNumber('id')->name('requests.fix');
        Route::post('/api/requests/{id}/fix', [RequestFixController::class, 'store'])->whereNumber('id');
        Route::delete('/api/requests/{id}/photos/{photo}', [RequestPhotoController::class, 'destroy'])->whereNumber(['id', 'photo'])->middleware('throttle:60,1,photo'); // remove a proof file while fixing (slice 4d-3)
    });
    Route::middleware('can:requests.view')->group(function () {
        Route::view('/requests', 'requests')->name('requests.index');
        Route::view('/requests/{id}', 'request')->whereNumber('id')->name('requests.show');
        Route::get('/api/pulse', PulseController::class); // the live-update stamp, polled every 30 s
        Route::get('/api/requests', [RequestController::class, 'index']);
        Route::get('/api/requests/find', RequestFindController::class); // Find, the phone egg and page search (slice 29)
        Route::get('/api/requests/{id}', [RequestDetailController::class, 'show'])->whereNumber('id');
        Route::get('/api/requests/{id}/history', [RequestDetailController::class, 'history'])->whereNumber('id');
        // The proof photos (slice 4d-2): the list, and the file itself
        Route::get('/api/requests/{id}/photos', [RequestPhotoController::class, 'index'])->whereNumber('id');
        Route::get('/api/photos/{id}', [RequestPhotoController::class, 'show'])->whereNumber('id');
        // The review actions; each action checks its own permission (requests.endorse, requests.approve or requests.close)
        Route::get('/api/requests/reasons', [RequestReviewController::class, 'reasons']);
        Route::post('/api/requests/{id}/review', [RequestReviewController::class, 'store'])->whereNumber('id');
        Route::post('/api/requests/{id}/ask-photo', [RequestReviewController::class, 'askPhoto'])->whereNumber('id');
        Route::post('/api/requests/{id}/edit', [RequestReviewController::class, 'edit'])->whereNumber('id');
        Route::post('/api/requests/{id}/cover', [RequestReviewController::class, 'cover'])->whereNumber('id'); // slice 10b
        Route::get('/api/staff/home', StaffHomeController::class); // the staff Home's "Up next" card (slice 25b)
        Route::post('/api/requests/{id}/resend', [RequestResendController::class, 'store'])->whereNumber('id')->middleware('can:vouchers.resend'); // slice 18b
    });
});
