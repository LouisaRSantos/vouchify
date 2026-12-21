<?php

use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\MeController;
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
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
});
