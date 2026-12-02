<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Mốc thời gian cho từng trạng thái của đơn hàng và lưu ký. */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('payment_received_at')->nullable();
            $table->timestamp('preparing_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
        });
        Schema::table('deposit_requests', function (Blueprint $table) {
            $table->timestamp('payment_received_at')->nullable();
            $table->timestamp('preparing_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
        });

        // Điền dữ liệu cũ (gần đúng): nhận tiền lấy từ payments.paid_at, các bước sau lấy updated_at của trạng thái hiện tại.
        foreach ([
            'orders' => ['order_id', ['PAYMENT_RECEIVED', 'PAID', 'PREPARING', 'DELIVERED'], 'DELIVERED', 'delivered_at'],
            'deposit_requests' => ['deposit_request_id', ['PAYMENT_RECEIVED', 'CREDITED', 'PREPARING', 'COMPLETED'], 'COMPLETED', 'completed_at'],
        ] as $table => [$fk, $received, $done, $doneColumn]) {
            DB::table($table)->whereIn('status', $received)->orderBy('id')->each(function ($row) use ($table, $fk) {
                $paidAt = DB::table('payments')->where($fk, $row->id)->where('status', 'PAID')->max('paid_at');
                DB::table($table)->where('id', $row->id)->update(['payment_received_at' => $paidAt ?? $row->updated_at]);
            });
            DB::table($table)->where('status', 'PREPARING')->update(['preparing_at' => DB::raw('updated_at')]);
            DB::table($table)->where('status', $done)->update([$doneColumn => DB::raw('updated_at')]);
            DB::table($table)->where('status', 'CANCELLED')->update(['cancelled_at' => DB::raw('updated_at')]);
        }
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['payment_received_at', 'preparing_at', 'delivered_at', 'cancelled_at']));
        Schema::table('deposit_requests', fn (Blueprint $table) => $table->dropColumn(['payment_received_at', 'preparing_at', 'completed_at', 'cancelled_at']));
    }
};
