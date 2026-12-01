<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\LogAccess::class);
        // Rate limit mặc định cho toàn bộ /api (limiter 'api' định nghĩa trong AppServiceProvider).
        $middleware->throttleApi();
        // Chống dò mật khẩu admin Twill (Twill không tự giới hạn số lần đăng nhập).
        $middleware->web(append: [\App\Http\Middleware\ThrottleAdminLogin::class]);
        //
        $middleware->alias([
            'role' => \App\Http\Middleware\CheckRole::class,
            'verify.phone' => \App\Http\Middleware\VerifyCustomerPhone::class,

        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
