<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\PrisonerController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\DashboardController;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/product-images/{product}', \App\Http\Controllers\ProductImageController::class)
    ->name('products.image');

Route::get('/login', function () {
    return redirect('/admin/login');
})->name('login');

Route::get('/admin', [\App\Http\Controllers\Admin\DashboardController::class, 'index'])
    ->middleware('auth:twill_users')
    ->name('twill.dashboard');

// Route::prefix('admin')
//     ->middleware(['auth'])
//     ->group(function () {

//         Route::get(
//             '/customers',
//             [CustomerController::class, 'index']
//         )->name('admin.customers.index');

//         Route::get(
//             '/customers/{customer}',
//             [CustomerController::class, 'show']
//         )->name('admin.customers.show');

//         Route::post(
//             '/customers/{customer}/toggle',
//             [CustomerController::class, 'toggle']
//         )->name('admin.customers.toggle');
//     });


Route::middleware(['web', 'auth:twill_users', 'can:access-admin-operations'])
    ->prefix('admin')
    ->group(function () {

        Route::get('/access-logs', [\App\Http\Controllers\Admin\AccessLogController::class, 'index'])
            ->name('admin.access-logs.index');

        Route::get(
            '/thongke',
            [DashboardController::class, 'index']
        )->name('admin.thongke.index');

        Route::post(
            '/customers/{customer}/role',
            [CustomerController::class, 'changeRole']
        )->name('admin.customers.role');

         Route::get(
            '/customers',
            [CustomerController::class, 'index']
        )->name('admin.customers.index');

        Route::get(
            '/customers/{customer}',
            [CustomerController::class, 'show']
        )->name('admin.customers.show');

        Route::post(
            '/customers/{customer}/toggle',
            [CustomerController::class, 'toggle']
        )->name('admin.customers.toggle');

        Route::post(
        '/customers/{customer}/phone',
        [CustomerController::class, 'updatePhone']
    )->name('admin.customers.phone');
    });

Route::middleware(['web', 'auth:twill_users', 'can:access-commerce'])->prefix('admin/commerce')->name('admin.commerce.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Admin\CommerceController::class, 'index'])->name('index');
    Route::post('/products', [\App\Http\Controllers\Admin\CommerceController::class, 'product'])->name('product');
    Route::post('/categories', [\App\Http\Controllers\Admin\CommerceController::class, 'category'])->name('category');
    Route::post('/orders/{id}', [\App\Http\Controllers\Admin\CommerceController::class, 'order'])->name('order');
    Route::post('/deposits/{id}', [\App\Http\Controllers\Admin\CommerceController::class, 'deposit'])->name('deposit');
    Route::post('/{type}/{id}/trash', [\App\Http\Controllers\Admin\CommerceController::class, 'trash'])->whereIn('type', ['orders', 'deposits', 'transactions'])->name('trash');
    Route::post('/{type}/{id}/restore', [\App\Http\Controllers\Admin\CommerceController::class, 'restore'])->whereIn('type', ['orders', 'deposits', 'transactions'])->name('restore');
    Route::post('/transactions/{id}/reconcile', [\App\Http\Controllers\Admin\CommerceController::class, 'reconcileTransaction'])->name('transaction.reconcile');
    Route::post('/transactions/{id}/approve-expired', [\App\Http\Controllers\Admin\CommerceController::class, 'approveExpiredTransaction'])->name('transaction.approve-expired');
});
