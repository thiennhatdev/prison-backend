<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('access-logs:prune')
    ->dailyAt('02:00')
    ->withoutOverlapping();

Schedule::command('visitation:expire')
    ->everyFiveMinutes();

// Báo lại trạng thái giao dịch sang Zalo Checkout SDK nếu lần gọi ngay sau thanh toán bị lỗi.
Schedule::command('zalo:sync-payments')
    ->everyFiveMinutes()
    ->withoutOverlapping();
    
Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
