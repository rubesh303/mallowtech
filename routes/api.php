<?php

use App\Http\Controllers\Api\CustomerPortalController;
use App\Http\Controllers\Api\CustomerApiAuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\MerchantController;
use App\Http\Controllers\Api\UsageController;
use App\Http\Middleware\AuthenticateCustomerApiToken;
use App\Http\Middleware\EnsureMerchantOwner;
use App\Http\Middleware\RecordCustomerApiUsage;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth:web', EnsureMerchantOwner::class])->group(function () {
    Route::get('/merchants/{merchant}/plans', [MerchantController::class, 'plans']);
    Route::post('/merchants/{merchant}/plans', [MerchantController::class, 'storePlan']);
    Route::get('/merchants/{merchant}/customers', [MerchantController::class, 'customers']);
    Route::post('/merchants/{merchant}/customers', [MerchantController::class, 'storeCustomer']);
    Route::post('/merchants/{merchant}/subscriptions', [MerchantController::class, 'storeSubscription']);
    Route::post('/subscriptions/{subscription}/change-plan', [MerchantController::class, 'changePlan']);
    Route::get('/merchants/{merchant}/dashboard', [DashboardController::class, 'show']);
});

Route::post('/merchants/{merchant}/customers/login', [CustomerApiAuthController::class, 'login'])
    ->middleware('throttle:customer-token-login');

Route::delete('/customer/token', [CustomerApiAuthController::class, 'revoke'])
    ->middleware([AuthenticateCustomerApiToken::class, 'throttle:customer-api']);

Route::middleware(['web', 'auth:customer', 'throttle:customer-api', RecordCustomerApiUsage::class])
    ->prefix('customer')
    ->group(function () {
        Route::get('/account', [CustomerPortalController::class, 'account']);
        Route::get('/plans', [CustomerPortalController::class, 'plans']);
        Route::post('/subscription', [CustomerPortalController::class, 'subscribe']);
        Route::post('/subscription/change-plan', [CustomerPortalController::class, 'changePlan']);
    });

Route::post('/usage', [UsageController::class, 'store'])
    ->middleware([AuthenticateCustomerApiToken::class, 'throttle:usage']);
