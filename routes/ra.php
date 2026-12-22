<?php

use App\Http\Controllers\RaRequestController;
use App\Http\Middleware\RaApiKey;
use Illuminate\Support\Facades\Route;

// The RA app posts here (slice 10a). Loaded as the `api` routes: prefix /api, no session, no CSRF.
Route::post('/ra/requests', RaRequestController::class)->middleware([RaApiKey::class, 'throttle:60,1']);
