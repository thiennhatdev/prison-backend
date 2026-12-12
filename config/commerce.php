<?php

return [
    'bank' => env('SEPAY_BANK'),
    'account_number' => env('SEPAY_ACCOUNT_NUMBER'),
    'account_name' => env('SEPAY_ACCOUNT_NAME'),
    // Mã BIN NAPAS của ngân hàng nhận (vd 970422 MB, 970436 VCB) để sinh chuỗi VietQR (qr_content).
    'bank_bin' => env('SEPAY_BANK_BIN'),
    'webhook_key' => env('SEPAY_WEBHOOK_KEY'),
    'payment_minutes' => (int) env('PAYMENT_EXPIRES_MINUTES', 30),

    // VA theo đơn hàng (SePay API v2): mỗi thanh toán một tài khoản ảo riêng, đúng số tiền, dùng một lần.
    'va' => [
        'enabled' => (bool) env('SEPAY_VA_ENABLED', false),
        'api_url' => env('SEPAY_API_URL', 'https://userapi.sepay.vn/v2'),
        'api_token' => env('SEPAY_API_TOKEN'),
        'bank_account_xid' => env('SEPAY_BANK_ACCOUNT_XID'),
        'prefix' => env('SEPAY_VA_PREFIX'),
        'duration' => env('SEPAY_VA_DURATION') ? (int) env('SEPAY_VA_DURATION') : null,
    ],

    // Zalo Mini App - Checkout SDK (trang quản lý Mini App -> Checkout SDK -> Cấu hình chung).
    'zalo' => [
        'enabled' => (bool) env('ZALO_CHECKOUT_ENABLED', false),
        'app_id' => env('ZALO_MINIAPP_ID'),
        'private_key' => env('ZALO_CHECKOUT_PRIVATE_KEY'),
        // Để trống: khách tự chọn phương thức trên trang của Zalo. Có giá trị: chọn sẵn phương thức đó.
        'method_id' => env('ZALO_CHECKOUT_METHOD_ID'),
        'method_is_custom' => (bool) env('ZALO_CHECKOUT_METHOD_IS_CUSTOM', false),
        'api_url' => env('ZALO_CHECKOUT_API_URL', 'https://payment-mini.zalo.me/api/transaction'),
        // bank-callback-payment (chuyển khoản), custom-callback-payment (phương thức riêng), cod-callback-payment.
        'callback_path' => env('ZALO_CHECKOUT_CALLBACK_PATH', 'bank-callback-payment'),
    ],
];
