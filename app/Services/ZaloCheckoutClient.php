<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Zalo Mini App - Checkout SDK.
 * - Ký tham số cho Payment.createOrder (mac tính ở backend, private key không xuống Mini App).
 * - Xác thực callback Checkout SDK gửi về Callback URL.
 * - Báo trạng thái giao dịch chuyển khoản sang Zalo (updateOrderStatus / bank-callback-payment).
 * Tiền thật vẫn do webhook SePay xác nhận; Zalo chỉ để hiển thị đúng luồng / lịch sử giao dịch.
 */
class ZaloCheckoutClient
{
    public function enabled(): bool
    {
        return (bool) config('commerce.zalo.enabled')
            && config('commerce.zalo.app_id') && config('commerce.zalo.private_key');
    }

    /**
     * Tham số đã ký để Mini App truyền nguyên vẹn vào Payment.createOrder.
     * item là mảng; extradata và method là chuỗi JSON (đúng như tài liệu yêu cầu).
     */
    public function orderParams(Payment $payment): array
    {
        $params = [
            'amount' => (int) $payment->amount,
            'desc' => ($payment->order_id ? 'Thanh toán đơn hàng ' : 'Gửi lưu ký ').$payment->code,
            'item' => [['id' => $payment->code, 'amount' => (int) $payment->amount]],
            'extradata' => $this->json(['paymentId' => $payment->id, 'code' => $payment->code]),
        ];
        $methodId = config('commerce.zalo.method_id');
        if ($methodId) {
            $params['method'] = $this->json(['id' => $methodId, 'isCustom' => (bool) config('commerce.zalo.method_is_custom')]);
        }
        $params['mac'] = $this->sign($params);

        return $params;
    }

    /** Callback từ Checkout SDK: kiểm tra mac (và overallMac nếu có). */
    public function verifyCallback(array $data, ?string $mac, ?string $overallMac): bool
    {
        if (! $mac) {
            return false;
        }
        $fields = ['appId', 'amount', 'description', 'orderId', 'message', 'resultCode', 'transId'];
        $input = implode('&', array_map(fn ($key) => $key.'='.$this->scalar($data[$key] ?? ''), $fields));
        if (! hash_equals($this->hmac($input), strtolower($mac))) {
            return false;
        }

        return $overallMac === null || $overallMac === '' || hash_equals($this->sign($data), strtolower($overallMac));
    }

    /**
     * Báo kết quả sang Zalo cho các thanh toán đã có zalo_order_id.
     * PAID => 1, CANCELLED => -1. Gọi lại nhiều lần vô hại: đã báo đúng kết quả thì bỏ qua.
     */
    public function sync(int $paymentId): void
    {
        if (! $this->enabled()) {
            return;
        }
        $payment = Payment::find($paymentId);
        $resultCode = $payment ? $this->resultCodeFor($payment) : null;
        if (! $payment || ! $payment->zalo_order_id || $resultCode === null || $payment->zalo_result_code === $resultCode) {
            return;
        }

        $message = $this->postStatus($payment->zalo_order_id, $resultCode);
        $ok = $message === null;

        if ($ok) {
            // Chỉ ghi nếu trạng thái chưa đổi trong lúc gọi API.
            Payment::whereKey($payment->id)->where('status', $payment->status)
                ->update(['zalo_result_code' => $resultCode, 'zalo_synced_at' => now(), 'zalo_last_error' => null]);
        } else {
            Payment::whereKey($payment->id)->update(['zalo_last_error' => $message]);
            Log::warning('Zalo Checkout: cập nhật trạng thái thất bại', ['payment' => $payment->id, 'error' => $message]);
        }
    }

    /**
     * Mini App đã tạo yêu cầu thanh toán Zalo mới thay cho yêu cầu cũ (khách bấm thanh toán lại):
     * báo thất bại cho orderId cũ để nó không treo "đang chờ" trong lịch sử Zalo. Cố gắng một lần, lỗi thì chỉ ghi log.
     */
    public function abandonLater(string $zaloOrderId): void
    {
        if (! $this->enabled()) {
            return;
        }
        $this->afterResponse(function () use ($zaloOrderId) {
            $message = app(self::class)->postStatus($zaloOrderId, -1);
            if ($message !== null) {
                Log::warning('Zalo Checkout: không báo được orderId bị thay thế', ['orderId' => $zaloOrderId, 'error' => $message]);
            }
        });
    }

    /** Gọi updateOrderStatus. Trả null nếu thành công, ngược lại là thông báo lỗi. */
    public function postStatus(string $zaloOrderId, int $resultCode): ?string
    {
        $appId = (string) config('commerce.zalo.app_id');
        $body = ['appId' => $appId, 'orderId' => $zaloOrderId, 'resultCode' => $resultCode];
        $body['mac'] = $this->hmac("appId={$appId}&orderId={$zaloOrderId}&resultCode={$resultCode}&privateKey=".config('commerce.zalo.private_key'));
        $url = rtrim((string) config('commerce.zalo.api_url'), '/').'/'.rawurlencode($appId).'/'.config('commerce.zalo.callback_path');

        try {
            $response = Http::acceptJson()->asJson()->timeout(15)->post($url, $body);
            $error = $response->json('error');
            if ($response->successful() && $error !== null && (int) $error === 0) {
                return null;
            }

            return 'HTTP '.$response->status().': '.mb_substr((string) ($response->json('msg') ?? $response->body()), 0, 400);
        } catch (\Throwable $exception) {
            return mb_substr($exception->getMessage(), 0, 450);
        }
    }

    /** Chạy sync sau khi transaction commit và sau khi đã trả response (không làm chậm webhook SePay). */
    public function syncLater(int $paymentId): void
    {
        if (! $this->enabled()) {
            return;
        }
        DB::afterCommit(fn () => $this->afterResponse(fn () => app(self::class)->sync($paymentId)));
    }

    /**
     * Chạy sau khi đã trả response (HTTP) hoặc khi lệnh artisan kết thúc.
     * Không đẩy closure qua queue: serialize closure từng làm tràn bộ nhớ (128MB) và mất lần báo ngay.
     * Lỗi chỉ ghi log; cron zalo:sync-payments sẽ báo bù.
     */
    private function afterResponse(callable $callback): void
    {
        app()->terminating(function () use ($callback) {
            try {
                $callback();
            } catch (\Throwable $exception) {
                Log::warning('Zalo Checkout: lỗi khi báo trạng thái sau response', ['error' => mb_substr($exception->getMessage(), 0, 450)]);
            }
        });
    }

    public function resultCodeFor(Payment $payment): ?int
    {
        return match ($payment->status) {
            'PAID' => 1,
            'CANCELLED' => -1,
            default => null, // PENDING / REVIEW / EXPIRED: chưa chốt, admin còn có thể duyệt.
        };
    }

    /** Sắp key tăng dần, nối key=value bằng &, value là mảng/object thì JSON. */
    private function sign(array $params): string
    {
        unset($params['mac']);
        ksort($params, SORT_STRING);
        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = $key.'='.$this->scalar($value);
        }

        return $this->hmac(implode('&', $pairs));
    }

    private function scalar(mixed $value): string
    {
        return match (true) {
            is_array($value) => $this->json($value),
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => '',
            default => (string) $value,
        };
    }

    /** JSON giống JSON.stringify của JavaScript (không escape / và unicode). */
    private function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function hmac(string $data): string
    {
        return hash_hmac('sha256', $data, (string) config('commerce.zalo.private_key'));
    }
}
