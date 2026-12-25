<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Admin;
use App\Http\Controllers\CartController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProductController;
use App\Http\Middleware\OptionalLogin;
use Illuminate\Support\Facades\Route;

// Not limited: a gateway that catches up after an outage sends everything at once.
Route::post('webhooks/{gateway}', [PaymentController::class, 'webhook'])->whereIn('gateway', ['stripe', 'omise']);

Route::middleware('throttle:shop')->group(function () {
    Route::get('products', [ProductController::class, 'index']);
    Route::get('products/{slug}', [ProductController::class, 'show']);

    Route::middleware('throttle:accounts')->controller(AccountController::class)->group(function () {
        Route::post('register', 'register');
        Route::post('login', 'login');
    });

    Route::middleware(OptionalLogin::class)->controller(CartController::class)->prefix('cart')->group(function () {
        Route::get('/', 'show');
        Route::delete('/', 'clear');
        Route::post('items', 'add');
        Route::put('items/{item}', 'update');
        Route::delete('items/{item}', 'remove');
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [AccountController::class, 'logout']);

        Route::controller(OrderController::class)->prefix('orders')->group(function () {
            Route::post('/', 'store');
            Route::get('/', 'index');
            Route::get('{order}', 'show');
            Route::post('{order}/cancel', 'cancel');
        });

        Route::post('payments/stripe/intent', [PaymentController::class, 'stripe']);
        Route::post('payments/omise/charge', [PaymentController::class, 'omise']);

        Route::middleware('can:run-the-shop')->prefix('admin')->group(function () {
            Route::post('products', [Admin\ProductController::class, 'store']);
            Route::put('products/{product}', [Admin\ProductController::class, 'update']);
            Route::delete('products/{product}', [Admin\ProductController::class, 'destroy']);
            Route::post('variants/{variant}/stock', [Admin\ProductController::class, 'stock']);
            Route::post('coupons', Admin\CouponController::class);
            Route::get('orders', [Admin\OrderController::class, 'index']);
            Route::post('orders/{order}/status', [Admin\OrderController::class, 'status']);
        });
    });
});
