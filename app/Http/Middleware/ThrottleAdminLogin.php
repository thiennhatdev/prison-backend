<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Giới hạn số lần gửi form đăng nhập / 2FA / quên mật khẩu của admin Twill theo IP.
 * Mặc định: 10 lần mỗi 10 phút.
 */
class ThrottleAdminLogin
{
    private const MAX_ATTEMPTS = 10;
    private const DECAY_SECONDS = 600;

    public function handle(Request $request, Closure $next): Response
    {
        $path = trim((string) config('twill.admin_app_path', 'admin'), '/');
        $prefix = $path === '' ? '' : $path . '/';

        if (! $request->isMethod('post') || ! $request->is($prefix . 'login', $prefix . 'login-2fa', $prefix . 'password/*')) {
            return $next($request);
        }

        $key = 'admin-login:' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            return back()
                ->withInput($request->only('email'))
                ->withErrors(['email' => "Bạn thử quá nhiều lần. Vui lòng thử lại sau {$seconds} giây."]);
        }

        RateLimiter::hit($key, self::DECAY_SECONDS);

        return $next($request);
    }
}
