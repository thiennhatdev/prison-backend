<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\ZaloCheckoutClient;
use Illuminate\Console\Command;

/** Báo lại sang Zalo các thanh toán đã chốt (PAID / CANCELLED) mà lần gọi trước bị lỗi hoặc chưa gọi. */
class SyncZaloPayments extends Command
{
    protected $signature = 'zalo:sync-payments {--limit=200}';

    protected $description = 'Cập nhật trạng thái giao dịch sang Zalo Checkout SDK';

    public function handle(ZaloCheckoutClient $zalo): int
    {
        if (! $zalo->enabled()) {
            $this->info('Zalo Checkout chưa bật.');

            return self::SUCCESS;
        }

        $ids = Payment::whereNotNull('zalo_order_id')
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('status', 'PAID')->where(fn ($r) => $r->whereNull('zalo_result_code')->orWhere('zalo_result_code', '!=', 1)))
                ->orWhere(fn ($q) => $q->where('status', 'CANCELLED')->where(fn ($r) => $r->whereNull('zalo_result_code')->orWhere('zalo_result_code', '!=', -1))))
            ->orderBy('id')->limit(max(1, (int) $this->option('limit')))->pluck('id');

        foreach ($ids as $id) {
            $zalo->sync($id);
        }
        $this->info('Đã xử lý '.$ids->count().' thanh toán.');

        return self::SUCCESS;
    }
}
