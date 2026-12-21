<?php

use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\SessionController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/home');

Route::middleware('guest')->group(function () {
    Route::view('/login', 'auth.login')->name('login');
    Route::post('/login', [SessionController::class, 'store']);
    Route::get('/auth/google', [GoogleController::class, 'redirect']);
    Route::get('/auth/google/callback', [GoogleController::class, 'callback']);
});

Route::middleware(['auth', 'active'])->group(function () {
    // placeholder until the staff layout (slice 2c)
    Route::view('/home', 'home')->name('home');
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
});
