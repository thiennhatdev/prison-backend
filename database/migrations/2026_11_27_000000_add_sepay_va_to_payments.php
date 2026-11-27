<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lưu tài khoản ảo (VA theo đơn hàng của SePay) cho từng thanh toán. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('sepay_order_id', 64)->nullable()->index();
            $table->string('va_number', 64)->nullable()->index();
            $table->string('bank_account_number', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['sepay_order_id']);
            $table->dropIndex(['va_number']);
            $table->dropColumn(['sepay_order_id', 'va_number', 'bank_account_number']);
        });
    }
};
