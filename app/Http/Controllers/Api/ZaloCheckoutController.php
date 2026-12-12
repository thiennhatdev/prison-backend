<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\CommerceService;
use App\Services\ZaloCheckoutClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ZaloCheckoutController extends Controller
{
    /**
     * Mini App gửi orderId do Payment.createOrder trả về, để backend lưu cạnh thanh toán (mã QR) tương ứng.
     * - Cùng orderId: trả kết quả cũ (idempotent).
     * - orderId mới khi thanh toán còn PENDING (khách bấm thanh toán lại): ghi đè, orderId cũ được báo -1 sang Zalo.
     * - Thanh toán đã chốt (đã thanh toán / đã hủy / đã báo Zalo): 409.
     */
    public function link(Request $request, int $id, CommerceService $service, ZaloCheckoutClient $zalo)
    {
        abort_unless($zalo->enabled(), 503, 'Chưa cấu hình Zalo Checkout.');
        $data = $request->validate(['zalo_order_id' => 'required|string|max:100|regex:/^[A-Za-z0-9_.:-]+$/']);

        $replaced = null;
        $payment = DB::transaction(function () use ($request, $id, $data, &$replaced) {
            $payment = Payment::where('customer_id', $request->user()->id)->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($payment->zalo_order_id === $data['zalo_order_id']) {
                return $payment;
            }
            abort_if($payment->zalo_order_id !== null && ($payment->status !== 'PENDING' || $payment->zalo_result_code !== null),
                409, 'Thanh toán đã chốt, không đổi được yêu cầu thanh toán Zalo.');
            abort_if(Payment::where('zalo_order_id', $data['zalo_order_id'])->exists(), 409, 'Mã thanh toán Zalo đã được dùng.');
            $replaced = $payment->zalo_order_id;
            $payment->update(['zalo_order_id' => $data['zalo_order_id']]);

            return $payment;
        });

        if ($replaced) {
            $zalo->abandonLater($replaced);
        }

        // Webhook SePay có thể đã tới trước (khách chuyển khoản rất nhanh): báo kết quả ngay.
        $zalo->syncLater($payment->id);

        return response()->json(['data' => $service->paymentData($payment->refresh())]);
    }

    /**
     * Callback URL khai báo trong Checkout SDK -> Cấu hình chung.
     * Chỉ ghi nhận / gắn orderId; tiền vẫn do webhook SePay xác nhận.
     */
    public function callback(Request $request, ZaloCheckoutClient $zalo)
    {
        $data = $request->input('data');
        if (is_string($data)) {
            $data = json_decode($data, true);
        }
        if (! is_array($data) || ! $zalo->verifyCallback($data, $request->input('mac'), $request->input('overallMac'))) {
            Log::warning('Zalo Checkout callback: sai chữ ký', ['ip' => $request->ip()]);

            return response()->json(['returnCode' => -1, 'returnMessage' => 'Invalid mac']);
        }
        if ((string) ($data['appId'] ?? '') !== (string) config('commerce.zalo.app_id')) {
            return response()->json(['returnCode' => -1, 'returnMessage' => 'Invalid appId']);
        }

        $orderId = (string) ($data['orderId'] ?? '');
        $payment = $orderId !== '' ? Payment::where('zalo_order_id', $orderId)->first() : null;

        // Chưa kịp gắn orderId (Mini App lỗi mạng sau createOrder): dùng extradata (đã có trong overallMac).
        if (! $payment && $orderId !== '' && $request->filled('overallMac')) {
            $extra = json_decode(rawurldecode((string) ($data['extradata'] ?? '')), true);
            $candidate = is_array($extra) && isset($extra['paymentId']) ? Payment::find((int) $extra['paymentId']) : null;
            if ($candidate && $candidate->code === ($extra['code'] ?? null) && (int) $candidate->amount === (int) ($data['amount'] ?? -1)
                && Payment::whereKey($candidate->id)->whereNull('zalo_order_id')->update(['zalo_order_id' => $orderId])) {
                $payment = $candidate->refresh();
                $zalo->syncLater($payment->id);
            }
        }

        Log::info('Zalo Checkout callback', [
            'payment' => $payment?->id, 'orderId' => $orderId, 'transId' => $data['transId'] ?? null,
            'method' => $data['method'] ?? null, 'resultCode' => $data['resultCode'] ?? null,
        ]);

        if ($payment && (int) $payment->amount !== (int) ($data['amount'] ?? -1)) {
            Log::warning('Zalo Checkout callback: số tiền không khớp', ['payment' => $payment->id, 'amount' => $data['amount'] ?? null]);
        }

        return response()->json(['returnCode' => 1, 'returnMessage' => 'success']);
    }
}
