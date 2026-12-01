<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use A17\Twill\Facades\TwillPermissions;
use App\Models\Enums\AdminRole;
use A17\Twill\Models\User as AdminUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        TwillPermissions::setRoleEnum(AdminRole::class);

        // Giới hạn tần suất để chống brute-force / dò dữ liệu / DoS.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)
            ->by($request->user()?->getAuthIdentifier() ?: $request->ip()));
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('recipient', fn (Request $request) => Limit::perMinute(15)
            ->by($request->user()?->getAuthIdentifier() ?: $request->ip()));

        // Twill's `role` is a string with legacy roles and a Role model when
        // permissions management is enabled. Deny Twill permissions for NEW.
        Gate::before(fn ($user, string $ability) => $user instanceof AdminUser
            && AdminRole::isNewUser($user) && $ability !== 'access-commerce'
            ? false
            : null);

        Gate::define('access-commerce', fn ($user) => $user instanceof AdminUser
            && $user->isPublished() && AdminRole::isNewUser($user));
        Gate::define('access-admin-operations', fn ($user) => $user instanceof AdminUser
            && $user->isPublished() && ! AdminRole::isNewUser($user));
    }
}
