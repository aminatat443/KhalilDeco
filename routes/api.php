<?php

use App\Http\Controllers\Api\StorefrontController;
use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\TokenAuthController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\NewsletterController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ReturnController;
use Illuminate\Support\Facades\Route;

Route::get('/home', [StorefrontController::class, 'home'])->name('api.home');
Route::get('/storefront/contact', [StorefrontController::class, 'contact'])->name('api.storefront.contact');
Route::get('/search', [StorefrontController::class, 'search'])->name('api.search');
Route::get('/catalog/{category:slug}', [StorefrontController::class, 'catalog'])->name('api.catalog.show');
Route::get('/products/{product:slug}', [ProductController::class, 'show'])->name('api.products.show');
Route::get('/search/suggestions', [StorefrontController::class, 'suggestions'])->name('api.search.suggestions');
Route::get('/checkout', [CheckoutController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('api.checkout.show');
Route::post('/checkout/coupon', [CheckoutController::class, 'applyCoupon'])
    ->middleware('throttle:15,1')
    ->name('api.checkout.coupon');
Route::post('/checkout', [CheckoutController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('api.checkout.store');
Route::get('/checkout/attempts/{reference}', [CheckoutController::class, 'attempt'])
    ->middleware('throttle:30,1')
    ->name('api.checkout.attempt');
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/cart', [CartController::class, 'show'])->name('api.cart.show');
    Route::post('/cart/items', [CartController::class, 'store'])->name('api.cart.items.store');
    Route::patch('/cart/items', [CartController::class, 'update'])->name('api.cart.items.update');
    Route::delete('/cart/items', [CartController::class, 'destroy'])->name('api.cart.items.destroy');
    Route::post('/cart/items/variant', [CartController::class, 'assignVariant'])->name('api.cart.items.variant');
    Route::post('/cart/handoff', [CartController::class, 'handoff'])->name('api.cart.handoff');
});
Route::post('/newsletter/subscribe', [NewsletterController::class, 'subscribe'])->name('api.newsletter.subscribe');
Route::post('/assistant/message', [AssistantController::class, 'message'])
    ->middleware('throttle:15,1')
    ->name('api.assistant.message');

Route::middleware('throttle:5,1')->group(function () {
    Route::post('/auth/login', [TokenAuthController::class, 'login'])->name('api.auth.login');
    Route::post('/auth/register', [AuthController::class, 'register'])->name('api.auth.register');
});

Route::post('/auth/verification/resend', [AuthController::class, 'resendVerification'])
    ->middleware('throttle:3,1')
    ->name('api.auth.verification.resend');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/me', [TokenAuthController::class, 'user'])->name('api.auth.me');
    Route::post('/auth/logout', [TokenAuthController::class, 'logout'])->name('api.auth.logout');
    Route::get('/account', [AccountController::class, 'show'])->name('api.account.show');
    Route::put('/account/address', [AccountController::class, 'updateAddress'])->name('api.account.address.update');
    Route::get('/account/returns', [AccountController::class, 'returns'])->name('api.account.returns');
    Route::get('/account/orders', [AccountController::class, 'orders'])->name('api.account.orders');
    Route::get('/account/orders/{order}', [AccountController::class, 'order'])->name('api.account.orders.show');
    Route::get('/account/orders/{order}/status', [AccountController::class, 'orderStatus'])->name('api.account.orders.status');
    Route::post('/account/orders/{order}/return', [ReturnController::class, 'storeForOrder'])->name('api.account.orders.return');
    Route::post('/account/returns', [ReturnController::class, 'store'])->name('api.account.returns.store');
    Route::post('/account/orders/{order}/payment/retry', [PaymentController::class, 'retry'])->name('api.account.orders.payment.retry');
    Route::delete('/account', [AccountController::class, 'destroy'])->name('api.account.destroy');
    Route::post('/products/{product:slug}/reviews', [ProductController::class, 'storeReview'])->name('api.products.reviews.store');
    Route::delete('/products/{product:slug}/reviews', [ProductController::class, 'destroyReview'])->name('api.products.reviews.destroy');
});
