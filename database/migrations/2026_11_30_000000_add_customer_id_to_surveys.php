<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Gắn đánh giá với khách hàng tạo ra nó, để API chỉ trả đánh giá của chính khách hàng. */
    public function up(): void
    {
        Schema::table('surveys', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id')->nullable()->index()->after('id');
        });
    }

    public function down(): void
    {
        Schema::table('surveys', fn (Blueprint $table) => $table->dropColumn('customer_id'));
    }
};
