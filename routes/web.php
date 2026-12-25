<?php

use App\Http\Controllers\CustomerAuthController;
use App\Http\Controllers\CustomerPortalPageController;
use App\Http\Controllers\DashboardPageController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\MerchantAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', LandingController::class)->name('home');
Route::get('/login', fn () => redirect()->route('home'))->name('login');

Route::middleware('guest:web')->group(function () {
    Route::get('/merchant/register', [MerchantAuthController::class, 'showRegister'])->name('merchant.register');
    Route::post('/merchant/register', [MerchantAuthController::class, 'register'])
        ->middleware('throttle:6,1')
        ->name('merchant.register.submit');
    Route::get('/merchant/login', [MerchantAuthController::class, 'showLogin'])->name('merchant.login');
    Route::post('/merchant/login', [MerchantAuthController::class, 'login'])
        ->middleware('throttle:6,1')
        ->name('merchant.login.submit');
});

Route::get('/merchant/dashboard', DashboardPageController::class)
    ->middleware('auth:web')
    ->name('merchant.dashboard');
Route::post('/merchant/logout', [MerchantAuthController::class, 'logout'])
    ->middleware('auth:web')
    ->name('merchant.logout');

Route::prefix('/merchants/{merchant}/customers')->name('customer.')->group(function () {
    Route::middleware('guest:customer')->group(function () {
        Route::get('/register', [CustomerAuthController::class, 'showRegister'])->name('register');
        Route::post('/register', [CustomerAuthController::class, 'register'])
            ->middleware('throttle:6,1')
            ->name('register.submit');
        Route::get('/login', [CustomerAuthController::class, 'showLogin'])->name('login');
        Route::post('/login', [CustomerAuthController::class, 'login'])
            ->middleware('throttle:6,1')
            ->name('login.submit');
    });
});

Route::get('/customer/dashboard', CustomerPortalPageController::class)
    ->middleware('auth:customer')
    ->name('customer.dashboard');
Route::post('/customer/logout', [CustomerAuthController::class, 'logout'])
    ->middleware('auth:customer')
    ->name('customer.logout');
