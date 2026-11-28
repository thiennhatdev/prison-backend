<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Thùng rác cho giao dịch ngân hàng: chỉ ẩn khỏi danh sách admin, không xóa dữ liệu. */
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->timestamp('trashed_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('bank_transactions', fn (Blueprint $table) => $table->dropColumn('trashed_at'));
    }
};
