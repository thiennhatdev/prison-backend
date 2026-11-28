<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Thùng rác trong admin: chỉ ẩn khỏi danh sách, không xóa dữ liệu. */
    public function up(): void
    {
        foreach (['orders', 'deposit_requests'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->timestamp('trashed_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        foreach (['orders', 'deposit_requests'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('trashed_at'));
        }
    }
};
