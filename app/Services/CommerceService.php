<?php

namespace App\Services;

use App\Models\BankTransaction;
use App\Models\Customer;
use App\Models\DepositRequest;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Prisoner;
use App\Models\PrisonerLedgerEntry;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CommerceService
{
    public function __construct(private SepayVaClient $va, private ZaloCheckoutClient $zalo)
    {
    }

    public function create(Customer $customer, string $kind, array $data, string $key): Payment
    {
        $hash = hash('sha256', json_encode([$kind, $data]));

        return DB::transaction(function () use ($customer, $kind, $data, $key, $hash) {
            // Serialize requests from the same customer, including concurrent retries.
            Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $existing = Payment::where('customer_id', $customer->id)->where('idempotency_key', $key)->first();
            if ($existing) {
                abort_unless(hash_equals($existing->request_hash, $hash), 409, 'Idempotency-Key đã được dùng cho yêu cầu khác.');

                return $existing;
            }
            foreach (['bank', 'account_number', 'account_name', 'webhook_key'] as $field) {
                abort_unless(config("commerce.$field"), 503, 'Chưa cấu hình thanh toán ngân hàng.');
            }
            $normalize = fn ($phone) => preg_replace('/^84/', '0', preg_replace('/\D/', '', (string) $phone));
            $phone = $normalize($customer->phone);
            if ($normalize($data['sender']['phone']) !== $phone) {
                throw ValidationException::withMessages(['sender.phone' => 'Số điện thoại người gửi phải khớp tài khoản đăng nhập.']);
            }

            $prisoner = $this->findRecipient($customer, $data['recipient']['name'], $data['recipient']['prisoner_code']);

            $attributes = [
                'customer_id' => $customer->id,
                'prisoner_id' => $prisoner->id,
                'sender_details' => $data['sender'] ?? null,
                'recipient_details' => $data['recipient'] ?? null,
            ];
            if ($kind === 'order') {
                $items = [];
                $amount = 0;
                foreach ($data['items'] as $item) {
                    $product = Product::where('is_active', true)
                        ->whereHas('productCategory', fn ($query) => $query->where('is_active', true))
                        ->lockForUpdate()->find($item['product_id']);
                    if (! $product) {
                        throw ValidationException::withMessages(['items' => 'Mặt hàng không còn được bán.']);
                    }
                    $amount += $product->price * $item['quantity'];
                    $items[] = ['product_id' => $product->id, 'name' => $product->name, 'price' => $product->price, 'quantity' => $item['quantity']];
                }
                if ($amount < 1 || $amount > 100000000) {
                    throw ValidationException::withMessages(['items' => 'Tổng đơn phải từ 1 đến 100.000.000 VNĐ.']);
                }
                $record = Order::create($attributes + ['total' => $amount, 'note' => $data['note'] ?? null]);
                $record->items()->createMany($items);
            } else {
                $amount = $data['amount'];
                $record = DepositRequest::create($attributes + ['amount' => $amount]);
            }

            $paymentCode = $kind === 'order' && isset($data['key'])
                ? $data['key'] : ($kind === 'order' ? 'DH' : 'LK').strtoupper(Str::random(20));
            if (isset($data['key']) && Payment::where('code', $paymentCode)->exists()) {
                throw ValidationException::withMessages(['key' => 'Mã đơn hàng đã được sử dụng.']);
            }

            return Payment::create([
                'customer_id' => $customer->id,
                'order_id' => $kind === 'order' ? $record->id : null,
                'deposit_request_id' => $kind === 'deposit' ? $record->id : null,
                'code' => $paymentCode,
                'amount' => $amount,
                'idempotency_key' => $key, 'request_hash' => $hash,
            ] + $this->paymentAccount($paymentCode, $amount));
        }, 3);
    }

    public function receive(array $payload): void
    {
        DB::transaction(function () use ($payload) {
            $transaction = BankTransaction::firstOrCreate(['sepay_id' => (string) $payload['id']], [
                'amount' => $payload['transferAmount'], 'status' => 'RECEIVED', 'payload' => $payload,
            ]);
            $transaction = BankTransaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            if ($transaction->status !== 'RECEIVED') {
                return;
            }
            $codes = [];
            if (preg_match('/^(?:DH|LK)[A-Z0-9]{6,20}$/i', (string) ($payload['code'] ?? ''))) {
                $codes[] = strtoupper($payload['code']);
            }
            preg_match_all('/\b(?:DH|LK)[A-Z0-9]{6,20}\b/i', $payload['content'] ?? '', $matches);
            foreach ($matches[0] as $code) {
                $codes[] = strtoupper($code);
            }
            $codes = array_unique($codes);
            // Older clients may have used the order's idempotency key as the transfer memo.
            $subAccount = trim((string) ($payload['subAccount'] ?? ''));
            $payments = Payment::where(function ($query) use ($codes, $subAccount) {
                $query->whereIn('code', $codes)->orWhereIn('idempotency_key', $codes);
                if ($subAccount !== '') {
                    // VA theo đơn hàng: SePay trả số VA ở subAccount.
                    $query->orWhere('va_number', $subAccount);
                }
            })->lockForUpdate()->get();
            $payment = $payments->count() === 1 ? $payments->first() : null;
            $reason = match (true) {
                $payload['transferType'] !== 'in' => 'NOT_INCOMING',
                $payments->count() > 1 => 'AMBIGUOUS_PAYMENT',
                ! $payment => 'UNKNOWN_PAYMENT',
                default => null,
            };
            if ($payment) {
                $transaction->payment_id = $payment->id;
                $reason ??= match (true) {
                    $payload['accountNumber'] !== ($payment->bank_account_number ?? $payment->account_number) => 'WRONG_ACCOUNT',
                    ! $this->accountMatches($payload, $payment) => $payment->va_number ? 'WRONG_VA' : 'UNSUPPORTED_SUB_ACCOUNT',
                    $payment->status === 'EXPIRED' => 'PAYMENT_EXPIRED',
                    $payment->status === 'CANCELLED' => 'PAYMENT_CANCELLED',
                    $payment->status !== 'PENDING' => 'PAYMENT_ALREADY_PROCESSED',
                    $payment->expires_at->isPast() => 'PAYMENT_EXPIRED',
                    $this->lockRecord($payment)->status !== 'AWAITING_PAYMENT' => 'PAYMENT_ALREADY_PROCESSED',
                    (int) $payload['transferAmount'] !== $payment->amount => 'AMOUNT_MISMATCH',
                    default => null,
                };
            }
            if ($reason) {
                $transaction->fill(['status' => 'REVIEW', 'reason' => $reason])->save();
                if ($payment && $payment->status === 'PENDING' && ! in_array($reason, ['NOT_INCOMING', 'WRONG_ACCOUNT', 'UNSUPPORTED_SUB_ACCOUNT', 'WRONG_VA'])) {
                    $payment->update(['status' => 'REVIEW']);
                }

                return;
            }
            $payment->update(['status' => 'PAID', 'paid_at' => now()]);
            if ($payment->order_id) {
                $payment->order()->update(['status' => 'PAYMENT_RECEIVED', 'payment_received_at' => now()]);
            } else {
                $deposit = $payment->depositRequest()->lockForUpdate()->firstOrFail();
                PrisonerLedgerEntry::create([
                    'prisoner_id' => $deposit->prisoner_id, 'deposit_request_id' => $deposit->id,
                    'bank_transaction_id' => $transaction->id, 'amount' => $payment->amount,
                ]);
                $deposit->update(['status' => 'PAYMENT_RECEIVED', 'payment_received_at' => now()]);
            }
            $transaction->fill(['status' => 'MATCHED', 'reason' => null])->save();
            $this->zalo->syncLater($payment->id);
        }, 3);
    }

    public function reconcileOrder(int $transactionId, int|string $orderReference, int $reviewerId, string $note): void
    {
        DB::transaction(function () use ($transactionId, $orderReference, $reviewerId, $note) {
            $transaction = BankTransaction::whereKey($transactionId)->lockForUpdate()->firstOrFail();
            abort_unless($transaction->status === 'REVIEW' && $transaction->reason === 'UNKNOWN_PAYMENT'
                && $transaction->payment_id === null, 409, 'Giao dịch không còn chờ ghép thủ công.');

            $payment = Payment::where(is_int($orderReference) ? 'order_id' : 'code',
                is_int($orderReference) ? $orderReference : strtoupper($orderReference))
                ->latest('id')->lockForUpdate()->firstOrFail();
            $order = Order::whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === 'AWAITING_PAYMENT' && $payment->status === 'PENDING'
                && ! BankTransaction::where('payment_id', $payment->id)->exists(), 409, 'Đơn đã có giao dịch hoặc không còn chờ thanh toán.');

            $payload = $transaction->payload;
            abort_unless(($payload['transferType'] ?? null) === 'in'
                && $this->accountMatches($payload, $payment)
                && (int) ($payload['transferAmount'] ?? 0) === $payment->amount,
                409, 'Tài khoản nhận hoặc số tiền không khớp đơn hàng.');

            $payment->update(['status' => 'PAID', 'paid_at' => now()]);
            $order->update(['status' => 'PAYMENT_RECEIVED', 'payment_received_at' => now()]);
            $transaction->update([
                'payment_id' => $payment->id, 'status' => 'MATCHED', 'reason' => 'MANUALLY_MATCHED',
                'reconciled_by' => $reviewerId, 'reconciled_at' => now(), 'reconciliation_note' => $note,
            ]);
            $this->zalo->syncLater($payment->id);
        }, 3);
    }

    /**
     * Tìm phạm nhân theo họ tên + mã giam. Ném lỗi validate nếu không tồn tại,
     * 403 nếu tài khoản không có quyền gửi cho phạm nhân này.
     */
    public function findRecipient(Customer $customer, string $name, string $code): Prisoner
    {
        $normalizePhone = fn ($phone) => preg_replace('/^84/', '0', preg_replace('/\D/', '', (string) $phone));
        $normalizeName = function (?string $value): string {
            $value = (string) $value;
            // Dữ liệu import từ Excel/Mac hay có dấu tổ hợp (NFD), khoảng trắng đặc biệt, ký tự vô hình.
            if (class_exists(\Normalizer::class)) {
                $value = \Normalizer::normalize($value, \Normalizer::FORM_C) ?: $value;
            }
            $value = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', '', $value) ?? $value;
            $value = preg_replace('/[\s\x{00A0}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]+/u', ' ', $value) ?? $value;

            return mb_strtolower(trim($value), 'UTF-8');
        };
        // So tên (từ cuối) của họ tên FE gửi với tên (từ cuối) của phạm nhân trong DB.
        $lastWord = fn (?string $value): string => \Illuminate\Support\Str::afterLast($normalizeName($value), ' ');

        $candidates = Prisoner::published()->where('prisoner_code', trim($code))->get();
        if ($candidates->isEmpty()) {
            throw ValidationException::withMessages(['recipient.prisoner_code' => 'Không tìm thấy phạm nhân có mã giam này.']);
        }
        $candidates = $candidates->filter(fn (Prisoner $prisoner) => $lastWord($name) !== '' && $lastWord($name) === $lastWord($prisoner->username));
        if ($candidates->isEmpty()) {
            throw ValidationException::withMessages(['recipient.name' => 'Tên phạm nhân không khớp mã giam đã nhập.']);
        }
        $phone = $normalizePhone($customer->phone);
        $candidates = $candidates->filter(fn (Prisoner $prisoner) => $phone && collect($prisoner->phones ?? [])
            ->contains(fn ($entry) => $normalizePhone($entry['phone'] ?? '') === $phone));
        abort_unless($candidates->isNotEmpty(), 403, 'Bạn không được phép gửi tiền hoặc đặt hàng cho phạm nhân này.');
        if ($candidates->count() > 1) {
            throw ValidationException::withMessages(['recipient.prisoner_code' => 'Có nhiều phạm nhân trùng thông tin. Vui lòng liên hệ quản trị viên.']);
        }

        return $candidates->first();
    }

    /**
     * Admin duyệt giao dịch chuyển khoản đến sau khi mã QR đã hết hạn (reason = PAYMENT_EXPIRED).
     * Chỉ ghi nhận khi đúng tài khoản nhận, đúng số tiền và đơn/lưu ký vẫn đang chờ thanh toán.
     */
    public function approveExpiredTransaction(int $transactionId, int $reviewerId, string $note): Payment
    {
        return DB::transaction(function () use ($transactionId, $reviewerId, $note) {
            $transaction = BankTransaction::whereKey($transactionId)->lockForUpdate()->firstOrFail();
            abort_unless($transaction->status === 'REVIEW' && $transaction->reason === 'PAYMENT_EXPIRED'
                && $transaction->payment_id !== null, 409, 'Giao dịch không phải giao dịch quá hạn đang chờ duyệt.');

            $payment = Payment::whereKey($transaction->payment_id)->lockForUpdate()->firstOrFail();
            $siblingIds = Payment::where($payment->order_id ? 'order_id' : 'deposit_request_id', $payment->order_id ?? $payment->deposit_request_id)
                ->lockForUpdate()->pluck('id');
            abort_unless(in_array($payment->status, ['PENDING', 'REVIEW', 'EXPIRED'], true)
                && ! BankTransaction::whereIn('payment_id', $siblingIds)->where('status', 'MATCHED')->exists(),
                409, 'Thanh toán này đã được ghi nhận bởi giao dịch khác.');

            $payload = $transaction->payload;
            abort_unless(($payload['transferType'] ?? null) === 'in'
                && $this->accountMatches($payload, $payment)
                && (int) ($payload['transferAmount'] ?? 0) === (int) $payment->amount
                && (int) $transaction->amount === (int) $payment->amount,
                409, 'Tài khoản nhận hoặc số tiền không khớp với thanh toán.');

            if ($payment->order_id) {
                $order = Order::whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
                abort_unless($order->status === 'AWAITING_PAYMENT', 409, 'Đơn hàng không còn chờ thanh toán.');
                $order->update(['status' => 'PAYMENT_RECEIVED', 'payment_received_at' => now()]);
            } else {
                $deposit = DepositRequest::whereKey($payment->deposit_request_id)->lockForUpdate()->firstOrFail();
                abort_unless($deposit->status === 'AWAITING_PAYMENT'
                    && ! PrisonerLedgerEntry::where('deposit_request_id', $deposit->id)->exists(),
                    409, 'Yêu cầu lưu ký không còn chờ thanh toán.');
                PrisonerLedgerEntry::create([
                    'prisoner_id' => $deposit->prisoner_id, 'deposit_request_id' => $deposit->id,
                    'bank_transaction_id' => $transaction->id, 'amount' => $payment->amount,
                ]);
                $deposit->update(['status' => 'PAYMENT_RECEIVED', 'payment_received_at' => now()]);
            }

            $payment->update(['status' => 'PAID', 'paid_at' => now()]);
            // Mã QR mới (nếu khách đã tạo lại) không được nhận tiền lần nữa.
            foreach (Payment::whereIn('id', $siblingIds)->whereKeyNot($payment->id)->where('status', 'PENDING')->get() as $sibling) {
                $this->closeVa($sibling);
            }
            Payment::whereIn('id', $siblingIds)->whereKeyNot($payment->id)->where('status', 'PENDING')->update(['status' => 'EXPIRED']);
            $transaction->update([
                'status' => 'MATCHED', 'reason' => 'MANUALLY_APPROVED_EXPIRED',
                'reconciled_by' => $reviewerId, 'reconciled_at' => now(), 'reconciliation_note' => $note,
            ]);
            $this->zalo->syncLater($payment->id);

            return $payment;
        }, 3);
    }

    /**
     * Khách hủy đơn hàng / yêu cầu lưu ký khi chưa thanh toán.
     */
    public function cancel(Customer $customer, string $kind, int $id): Order|DepositRequest
    {
        return DB::transaction(function () use ($customer, $kind, $id) {
            $model = $kind === 'order' ? Order::class : DepositRequest::class;
            $column = $kind === 'order' ? 'order_id' : 'deposit_request_id';
            $model::where('customer_id', $customer->id)->findOrFail($id);
            // Khóa payment trước rồi mới khóa đơn, cùng thứ tự với webhook để tránh deadlock.
            $payments = Payment::where($column, $id)->lockForUpdate()->get();
            $record = $model::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($record->status === 'CANCELLED') {
                return $record;
            }
            abort_unless($record->status === 'AWAITING_PAYMENT', 409, 'Chỉ hủy được khi chưa thanh toán.');
            abort_if($payments->contains(fn (Payment $payment) => $payment->status !== 'PENDING' && $payment->status !== 'EXPIRED')
                || BankTransaction::whereIn('payment_id', $payments->pluck('id'))->exists(),
                409, 'Đã có giao dịch chuyển khoản cho yêu cầu này, vui lòng liên hệ quản trị viên.');

            foreach ($payments->where('status', 'PENDING') as $payment) {
                abort_unless($this->closeVa($payment), 409, 'Thanh toán vừa có thay đổi, vui lòng tải lại.');
            }
            Payment::whereIn('id', $payments->pluck('id'))->update(['status' => 'CANCELLED']);
            $record->update(['status' => 'CANCELLED', 'cancelled_at' => now()]);
            foreach ($payments->whereNotNull('zalo_order_id') as $payment) {
                $this->zalo->syncLater($payment->id); // báo -1 cho yêu cầu thanh toán bên Zalo
            }

            return $record;
        }, 3);
    }

    /**
     * Tạo mã QR mới khi mã cũ đã hết hạn. Mã cũ chuyển sang EXPIRED;
     * tiền chuyển trễ vào mã cũ sẽ vào REVIEW (PAYMENT_EXPIRED) để admin duyệt.
     */
    public function renewPayment(Customer $customer, string $kind, int $id): Payment
    {
        return DB::transaction(function () use ($customer, $kind, $id) {
            $model = $kind === 'order' ? Order::class : DepositRequest::class;
            $column = $kind === 'order' ? 'order_id' : 'deposit_request_id';
            $model::where('customer_id', $customer->id)->findOrFail($id);
            Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $payments = Payment::where($column, $id)->latest('id')->lockForUpdate()->get();
            $record = $model::whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless($record->status === 'AWAITING_PAYMENT', 409, 'Yêu cầu này không còn chờ thanh toán.');
            $current = $payments->first();
            abort_unless($current, 404);
            if ($current->status === 'PENDING' && ! $current->expires_at->isPast()) {
                return $current; // QR hiện tại vẫn còn hạn (ví dụ bấm 2 lần).
            }
            abort_if($payments->contains(fn (Payment $payment) => in_array($payment->status, ['REVIEW', 'PAID'], true))
                || BankTransaction::whereIn('payment_id', $payments->pluck('id'))->exists(),
                409, 'Đã có giao dịch chuyển khoản cho yêu cầu này, vui lòng chờ quản trị viên đối soát.');
            // Đóng VA cũ bên SePay trước, để mã cũ không nhận tiền được nữa.
            foreach ($payments->where('status', 'PENDING') as $old) {
                abort_unless($this->closeVa($old), 409, 'Thanh toán cũ vừa có thay đổi, vui lòng tải lại.');
            }
            Payment::whereIn('id', $payments->pluck('id'))->where('status', 'PENDING')->update(['status' => 'EXPIRED']);
            $key = 'renew-'.Str::uuid();

            $code = ($kind === 'order' ? 'DH' : 'LK').strtoupper(Str::random(20));

            return Payment::create([
                'customer_id' => $customer->id,
                'order_id' => $kind === 'order' ? $record->id : null,
                'deposit_request_id' => $kind === 'deposit' ? $record->id : null,
                'code' => $code,
                'amount' => $current->amount,
                'idempotency_key' => $key, 'request_hash' => hash('sha256', $key),
            ] + $this->paymentAccount($code, (int) $current->amount));
        }, 3);
    }

    /**
     * Thông tin tài khoản nhận tiền cho một thanh toán mới.
     * Bật VA (SEPAY_VA_ENABLED): mỗi thanh toán một tài khoản ảo riêng, đúng số tiền, dùng một lần.
     */
    private function paymentAccount(string $code, int $amount): array
    {
        foreach (['bank', 'account_number', 'account_name', 'webhook_key'] as $field) {
            abort_unless(config("commerce.$field"), 503, 'Chưa cấu hình thanh toán ngân hàng.');
        }
        $expiresAt = now()->addMinutes(max(1, (int) config('commerce.payment_minutes')));
        $account = [
            'bank' => config('commerce.bank'),
            'account_number' => config('commerce.account_number'),
            'account_name' => config('commerce.account_name'),
            'expires_at' => $expiresAt,
        ];
        if (! $this->va->enabled()) {
            return $account;
        }
        $va = $this->va->createOrder($code, $amount);
        if (! empty($va['expired_at'])) {
            // SePay trả giờ Việt Nam; đổi về múi giờ app (UTC) trước khi lưu, nếu không DB sẽ lưu lệch +7 tiếng.
            $vaExpiry = \Illuminate\Support\Carbon::parse($va['expired_at'], 'Asia/Ho_Chi_Minh')
                ->setTimezone(config('app.timezone'));
            $expiresAt = $vaExpiry->lessThan($expiresAt) ? $vaExpiry : $expiresAt;
        }

        return [
            'account_number' => $va['va_number'],
            'account_name' => $va['va_holder_name'] ?? $va['account_holder_name'] ?? config('commerce.account_name'),
            'bank_account_number' => $va['account_number'] ?? config('commerce.account_number'),
            'va_number' => $va['va_number'],
            'sepay_order_id' => $va['id'],
            'expires_at' => $expiresAt,
        ] + $account;
    }

    /** Giao dịch phải vào đúng tài khoản chính, và đúng VA nếu thanh toán dùng VA. */
    private function accountMatches(array $payload, Payment $payment): bool
    {
        if (($payload['accountNumber'] ?? null) !== ($payment->bank_account_number ?? $payment->account_number)) {
            return false;
        }
        $subAccount = trim((string) ($payload['subAccount'] ?? ''));

        return $payment->va_number ? strcasecmp($subAccount, $payment->va_number) === 0 : $subAccount === '';
    }

    /** Hủy VA bên SePay. false = SePay báo đơn không còn Pending (có thể vừa được thanh toán). */
    private function closeVa(Payment $payment): bool
    {
        return ! $payment->sepay_order_id || $this->va->cancelOrder($payment->sepay_order_id);
    }

    private function lockRecord(Payment $payment): Order|DepositRequest
    {
        return $payment->order_id
            ? Order::whereKey($payment->order_id)->lockForUpdate()->firstOrFail()
            : DepositRequest::whereKey($payment->deposit_request_id)->lockForUpdate()->firstOrFail();
    }

    public function paymentData(Payment $payment): array
    {
        $data = $payment->toArray();
        $transferContent = in_array(strtoupper(trim($payment->bank)), ['ICB', 'VIETINBANK', '970415'], true)
            ? 'SEVQR '.$payment->code : $payment->code;
        $data['transfer_content'] = $transferContent;
        $data['qr_url'] = 'https://qr.sepay.vn/img?'.http_build_query([
            'bank' => $payment->bank, 'acc' => $payment->account_number,
            'amount' => $payment->amount, 'des' => $transferContent,
        ]);
        // Chuỗi VietQR (EMVCo) để Mini App tự vẽ QR; qr_url giữ lại làm phương án dự phòng.
        $data['qr_content'] = config('commerce.bank_bin')
            ? VietQr::payload((string) config('commerce.bank_bin'), (string) $payment->account_number, (int) $payment->amount, $transferContent)
            : null;
        $data['is_virtual_account'] = (bool) $payment->va_number;
        $data['is_expired'] = $payment->status === 'EXPIRED' || ($payment->status === 'PENDING' && $payment->expires_at->isPast());
        // Số giây còn hiệu lực, app dùng để đếm ngược mà không phụ thuộc múi giờ của máy.
        $data['expires_in_seconds'] = $payment->status === 'PENDING'
            ? max(0, (int) now()->diffInSeconds($payment->expires_at, false)) : 0;
        // Tham số đã ký cho Payment.createOrder; có khi QR còn hạn và chưa thanh toán (mở lại được nhiều lần).
        $data['zalo_checkout'] = $this->zalo->enabled() && $payment->status === 'PENDING' && ! $data['is_expired']
            ? $this->zalo->orderParams($payment) : null;

        return $data;
    }
}
