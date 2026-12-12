<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liên kết mỗi thanh toán (mỗi mã QR) với yêu cầu thanh toán bên Zalo Checkout SDK.
 * Tạo lại QR (renew) sinh Payment mới => cũng là một orderId Zalo mới, nên lưu ở bảng payments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('zalo_order_id', 100)->nullable()->unique();
            // resultCode đã báo thành công sang Zalo (1 thành công, -1 thất bại). null = chưa báo.
            $table->smallInteger('zalo_result_code')->nullable();
            $table->timestamp('zalo_synced_at')->nullable();
            $table->string('zalo_last_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['zalo_order_id']);
            $table->dropColumn(['zalo_order_id', 'zalo_result_code', 'zalo_synced_at', 'zalo_last_error']);
        });
    }
};
