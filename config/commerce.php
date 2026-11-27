<?php

return [
    'bank' => env('SEPAY_BANK'),
    'account_number' => env('SEPAY_ACCOUNT_NUMBER'),
    'account_name' => env('SEPAY_ACCOUNT_NAME'),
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
];
