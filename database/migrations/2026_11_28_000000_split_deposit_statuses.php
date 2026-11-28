<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Lưu ký: CREDITED -> PAYMENT_RECEIVED (sau đó PREPARING -> COMPLETED do quản trị cập nhật). */
    public function up(): void
    {
        DB::table('deposit_requests')->where('status', 'CREDITED')->update(['status' => 'PAYMENT_RECEIVED']);
    }

    public function down(): void
    {
        DB::table('deposit_requests')->whereIn('status', ['PAYMENT_RECEIVED', 'PREPARING', 'COMPLETED'])->update(['status' => 'CREDITED']);
    }
};
