<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cho phép một đơn hàng / yêu cầu lưu ký có nhiều lần thanh toán (tạo lại QR khi hết hạn).
 * Thêm index thường trước khi bỏ unique để khóa ngoại MySQL vẫn có index dùng.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->index('order_id');
            $table->index('deposit_request_id');
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['order_id']);
            $table->dropUnique(['deposit_request_id']);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unique('order_id');
            $table->unique('deposit_request_id');
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['order_id']);
            $table->dropIndex(['deposit_request_id']);
        });
    }
};
