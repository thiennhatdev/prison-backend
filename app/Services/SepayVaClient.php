<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * SePay API v2 - VA theo đơn hàng.
 * https://developer.sepay.vn/vi/sepay-api/v2/don-hang/bat-dau-nhanh
 */
class SepayVaClient
{
    public function enabled(): bool
    {
        return (bool) config('commerce.va.enabled');
    }

    /** Tạo đơn hàng VA. Trả `data` của SePay: id, order_code, va_number, va_holder_name, account_number, expired_at... */
    public function createOrder(string $code, int $amount): array
    {
        $body = array_filter([
            'order_code' => $code,
            'amount' => $amount,
            'va_prefix' => config('commerce.va.prefix'),
            'duration' => config('commerce.va.duration'),
        ], fn ($value) => $value !== null && $value !== '');

        try {
            $response = $this->http()->post($this->ordersPath(), $body);
        } catch (\Throwable $exception) {
            Log::error('SePay VA: không kết nối được khi tạo đơn', ['code' => $code, 'error' => $exception->getMessage()]);
            abort(503, 'Không tạo được tài khoản thanh toán, vui lòng thử lại.');
        }
        $data = $response->json('data');
        if (! $response->successful() || empty($data['id']) || empty($data['va_number'])) {
            Log::error('SePay VA: tạo đơn thất bại', ['code' => $code, 'status' => $response->status(), 'body' => $response->json() ?? $response->body()]);
            abort(503, 'Không tạo được tài khoản thanh toán, vui lòng thử lại.');
        }

        return $data;
    }

    /** Hủy đơn VA (các VA chưa thanh toán sẽ không nhận tiền nữa). false = đơn không còn Pending bên SePay. */
    public function cancelOrder(string $orderId): bool
    {
        try {
            $response = $this->http()->delete($this->ordersPath().'/'.rawurlencode($orderId));
        } catch (\Throwable $exception) {
            Log::error('SePay VA: không kết nối được khi hủy đơn', ['order' => $orderId, 'error' => $exception->getMessage()]);
            abort(503, 'Không kết nối được cổng thanh toán, vui lòng thử lại.');
        }
        if ($response->successful() || $response->status() === 404) {
            return true;
        }
        if ($response->status() === 422) {
            return false;
        }
        Log::error('SePay VA: hủy đơn thất bại', ['order' => $orderId, 'status' => $response->status(), 'body' => $response->json() ?? $response->body()]);
        abort(503, 'Không kết nối được cổng thanh toán, vui lòng thử lại.');
    }

    private function http(): PendingRequest
    {
        abort_unless(config('commerce.va.api_token') && config('commerce.va.bank_account_xid'), 503, 'Chưa cấu hình tài khoản ảo SePay.');

        return Http::baseUrl(rtrim((string) config('commerce.va.api_url'), '/'))
            ->withToken((string) config('commerce.va.api_token'))
            ->acceptJson()->asJson()->timeout(15);
    }

    private function ordersPath(): string
    {
        return '/bank-accounts/'.rawurlencode((string) config('commerce.va.bank_account_xid')).'/orders';
    }
}
