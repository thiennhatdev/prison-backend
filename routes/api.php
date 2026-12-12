<?php

use App\Http\Controllers\Api\PrisonerController;
use App\Http\Controllers\Api\VisitationScheduleController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PostController;
use App\Http\Controllers\Api\PrisonRuleController;
use App\Http\Controllers\Api\SurveyController;
use App\Http\Controllers\Admin\CustomerController;

// Cần đăng nhập; không trả số điện thoại / địa chỉ / ngày sinh (xem PrisonerController).
Route::middleware(['auth:sanctum', 'role:CUSTOMER,GATE,NEW'])->get('/prisoners', [PrisonerController::class, 'index']);


Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
// Route::post('/auth/register', [AuthController::class, 'register']);

Route::middleware(['auth:sanctum', 'role:CUSTOMER'])->group(function () {
    Route::post('/survey', [SurveyController::class, 'create']);
});

Route::middleware(['auth:sanctum', 'role:GATE', 'throttle:120,1'])->group(function () {
    Route::get('/visitation-schedule/verify/{token}', [VisitationScheduleController::class, 'verify']);
    Route::put('/allow-visit/{id}', [VisitationScheduleController::class, 'updateStatus']);
});

Route::middleware(['auth:sanctum', 'role:CUSTOMER,GATE,NEW'])->group(function () {
    Route::get('/user/me', [AuthController::class, 'info']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
});

Route::middleware(['auth:sanctum', 'role:CUSTOMER,GATE'])->group(function () {
    Route::get('/posts', [PostController::class, 'list']);
    Route::get('/post/{id}', [PostController::class, 'detail']);
    Route::get('/prison-rules', [PrisonRuleController::class, 'list']);
    Route::get('/prison-rule/{id}', [PrisonRuleController::class, 'detail']);
    Route::get('/survey/{id}', [SurveyController::class, 'detail']);
    Route::post('/survey', [SurveyController::class, 'create']);
    Route::get('/surveys', [SurveyController::class, 'list']);

    Route::middleware('verify.phone')->group(function () {
        Route::post('/visitation-schedule', [VisitationScheduleController::class, 'store']);
        Route::get('/visitation-schedules', [VisitationScheduleController::class, 'list']);
        Route::get('/visit-nearest', [VisitationScheduleController::class, 'nearest']);
    });
});

// BẢO MẬT: import/export là chức năng admin Twill => bắt buộc đăng nhập admin.
// Trước đây không có middleware nên ai cũng tải được toàn bộ dữ liệu phạm nhân/thân nhân.
Route::middleware(['web', 'auth:twill_users', 'can:access-admin-operations', 'throttle:20,1'])->group(function () {
    Route::get('visitation-schedule/export', [App\Http\Controllers\Twill\VisitationScheduleController::class, 'export'])
        ->name('twill.visitationSchedules.export');

    Route::get('prisoners/import', [App\Http\Controllers\Twill\PrisonerController::class, 'showImport'])
        ->name('twill.prisoners.import');

    Route::post('prisoners/import', [App\Http\Controllers\Twill\PrisonerController::class, 'import'])
        ->name('twill.prisoners.import.store');

    Route::get('prisoners/export', [App\Http\Controllers\Twill\PrisonerController::class, 'export'])
        ->name('twill.prisoners.export');
});
// SePay authenticates using its own API key, independent of customer tokens.
Route::post('/webhooks/sepay', \App\Http\Controllers\Api\SepayWebhookController::class);
// Checkout SDK Server gọi về (xác thực bằng mac / overallMac với private key).
Route::post('/webhooks/zalo-checkout', [\App\Http\Controllers\Api\ZaloCheckoutController::class, 'callback']);
Route::middleware(['auth:sanctum', 'role:NEW'])->group(function () {
    $controller = \App\Http\Controllers\Api\CommerceController::class;
    Route::get('/product-categories', [$controller, 'categories']);
    Route::get('/products', [$controller, 'products']);
    Route::get('/products/{id}', [$controller, 'product'])->whereNumber('id');
    Route::post('/orders/validate-recipient', [$controller, 'validateRecipient'])->middleware('throttle:recipient');
    Route::post('/orders', [$controller, 'createOrder']);
    Route::get('/orders', [$controller, 'orders']);
    Route::get('/orders/{id}', [$controller, 'order'])->whereNumber('id');
    Route::post('/orders/{id}/cancel', [$controller, 'cancelOrder'])->whereNumber('id');
    Route::post('/orders/{id}/renew-payment', [$controller, 'renewOrderPayment'])->whereNumber('id');
    Route::post('/deposit-requests/validate-recipient', [$controller, 'validateRecipient'])->middleware('throttle:recipient');
    Route::post('/deposit-requests', [$controller, 'createDeposit']);
    Route::get('/deposit-requests', [$controller, 'deposits']);
    Route::get('/deposit-requests/{id}', [$controller, 'deposit'])->whereNumber('id');
    Route::post('/deposit-requests/{id}/cancel', [$controller, 'cancelDeposit'])->whereNumber('id');
    Route::post('/deposit-requests/{id}/renew-payment', [$controller, 'renewDepositPayment'])->whereNumber('id');
    Route::get('/payments/{id}', [$controller, 'payment']);
    // Lưu orderId do Payment.createOrder (Zalo Checkout SDK) trả về cho thanh toán (mã QR) này.
    Route::post('/payments/{id}/zalo-order', [\App\Http\Controllers\Api\ZaloCheckoutController::class, 'link'])->whereNumber('id');
});
