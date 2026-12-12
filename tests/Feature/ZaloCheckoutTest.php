<?php

namespace Tests\Feature;

use App\Http\Middleware\LogAccess;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Prisoner;
use App\Services\CommerceService;
use App\Services\ZaloCheckoutClient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ZaloCheckoutTest extends TestCase
{
    private const KEY = 'zalo-private-key';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->string('phone');
            $t->string('name')->nullable();
            $t->string('role')->default('CUSTOMER');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('prisoners', function (Blueprint $t) {
            $t->id();
            $t->boolean('published')->default(true);
            $t->string('username')->nullable();
            $t->string('prisoner_code')->nullable();
            $t->json('phones');
            $t->string('prisoner_sex')->nullable();
            $t->boolean('is_allow_visit')->default(true);
            $t->string('to')->nullable();
            $t->integer('position')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('prisoner_translations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('prisoner_id');
            $t->string('locale');
            $t->string('title')->nullable();
            $t->text('description')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        foreach ([
            '2026_11_13_000000_create_commerce_tables', '2026_11_19_000000_add_commerce_form_fields',
            '2026_11_19_000100_create_product_categories', '2026_11_20_000000_add_bank_transaction_reconciliation',
            '2026_11_23_000000_allow_multiple_payments_per_record', '2026_11_27_000000_add_sepay_va_to_payments',
            '2026_11_28_000100_add_trashed_at_to_orders_and_deposits', '2026_12_02_000000_add_status_timestamps_to_orders_and_deposits',
            '2026_12_12_000000_add_zalo_checkout_to_payments',
        ] as $migration) {
            (require database_path("migrations/$migration.php"))->up();
        }
        config([
            'commerce.bank' => 'MB', 'commerce.bank_bin' => '970422', 'commerce.account_number' => '12345',
            'commerce.account_name' => 'TEST', 'commerce.webhook_key' => 'secret',
            'commerce.zalo' => [
                'enabled' => true, 'app_id' => 'mini-1', 'private_key' => self::KEY, 'method_id' => null,
                'method_is_custom' => false, 'api_url' => 'https://payment-mini.zalo.me/api/transaction',
                'callback_path' => 'bank-callback-payment',
            ],
        ]);
        $this->withoutMiddleware(LogAccess::class);
        Http::fake(['payment-mini.zalo.me/*' => Http::response(['error' => 0, 'msg' => 'ok'])]);
    }

    private function deposit(): array
    {
        $customer = Customer::create(['phone' => '0901234567', 'name' => 'Nguyễn Văn A', 'role' => 'NEW', 'is_active' => true]);
        Prisoner::withoutEvents(fn () => Prisoner::create(['published' => true, 'username' => 'Trần Văn B', 'prisoner_code' => 'PN001', 'phones' => [['phone' => '0901234567']]]));
        $payment = app(CommerceService::class)->create($customer, 'deposit', [
            'sender' => ['name' => 'Nguyễn Văn A', 'identity_number' => '012345678901', 'phone' => '0901234567', 'birth_year' => 1985, 'address' => 'Hà Nội'],
            'recipient' => ['name' => 'Trần Văn B', 'prisoner_code' => 'PN001', 'birth_year' => 1992, 'gender' => 'MALE', 'address' => 'Hà Nội', 'group' => 'UNKNOWN', 'subcamp' => 'Phân trại 1'],
            'amount' => 50000,
        ], 'deposit-1');

        return [$customer, $payment];
    }

    public function test_payment_data_has_signed_create_order_params_and_vietqr(): void
    {
        [, $payment] = $this->deposit();
        $data = app(CommerceService::class)->paymentData($payment);

        $params = $data['zalo_checkout'];
        $expected = 'amount=50000&desc=Gửi lưu ký '.$payment->code
            .'&extradata={"paymentId":'.$payment->id.',"code":"'.$payment->code.'"}'
            .'&item=[{"id":"'.$payment->code.'","amount":50000}]';
        $this->assertSame(hash_hmac('sha256', $expected, self::KEY), $params['mac']);
        $this->assertArrayNotHasKey('method', $params);
        $this->assertStringStartsWith('000201010212', $data['qr_content']);
        $this->assertStringContainsString($payment->code, $data['qr_content']);
    }

    public function test_link_then_sepay_webhook_reports_success_to_zalo(): void
    {
        [$customer, $payment] = $this->deposit();
        Sanctum::actingAs($customer);

        // Bấm thanh toán 2 lần: orderId sau ghi đè, orderId trước được báo -1.
        $this->postJson("/api/payments/{$payment->id}/zalo-order", ['zalo_order_id' => 'ZO_OLD'])->assertOk();
        $this->postJson("/api/payments/{$payment->id}/zalo-order", ['zalo_order_id' => 'ZO123'])->assertOk()
            ->assertJsonPath('data.zalo_order_id', 'ZO123');
        $this->postJson("/api/payments/{$payment->id}/zalo-order", ['zalo_order_id' => 'ZO123'])->assertOk();
        Http::assertSent(fn ($request) => $request['orderId'] === 'ZO_OLD' && $request['resultCode'] === -1);
        Http::assertSentCount(1);

        $this->withHeader('Authorization', 'Apikey secret')->postJson('/api/webhooks/sepay', [
            'id' => 1, 'accountNumber' => '12345', 'transferType' => 'in', 'transferAmount' => 50000, 'code' => $payment->code,
        ])->assertCreated();

        Http::assertSent(fn ($request) => $request->url() === 'https://payment-mini.zalo.me/api/transaction/mini-1/bank-callback-payment'
            && $request['orderId'] === 'ZO123' && $request['resultCode'] === 1
            && $request['mac'] === hash_hmac('sha256', 'appId=mini-1&orderId=ZO123&resultCode=1&privateKey='.self::KEY, self::KEY));
        $this->assertSame(1, $payment->refresh()->zalo_result_code);

        app(ZaloCheckoutClient::class)->sync($payment->id); // đã báo rồi thì không gọi lại
        Http::assertSentCount(2);
        $this->postJson("/api/payments/{$payment->id}/zalo-order", ['zalo_order_id' => 'LATE'])->assertStatus(409);
    }

    public function test_paid_before_link_is_reported_when_linked(): void
    {
        [$customer, $payment] = $this->deposit();
        app(CommerceService::class)->receive(['id' => 1, 'accountNumber' => '12345', 'transferType' => 'in', 'transferAmount' => 50000, 'code' => $payment->code]);
        Http::assertNothingSent();

        Sanctum::actingAs($customer);
        $this->postJson("/api/payments/{$payment->id}/zalo-order", ['zalo_order_id' => 'ZO9'])->assertOk();
        Http::assertSent(fn ($request) => $request['orderId'] === 'ZO9' && $request['resultCode'] === 1);
    }

    public function test_callback_checks_mac_and_links_order_from_extradata(): void
    {
        [, $payment] = $this->deposit();
        $data = [
            'appId' => 'mini-1', 'orderId' => 'ZO77', 'transId' => 'T1', 'merchantTransId' => 'M1', 'method' => 'BANK',
            'transTime' => 1765500000000, 'amount' => 50000, 'description' => 'x', 'message' => 'ok', 'resultCode' => 1,
            'extradata' => rawurlencode('{"paymentId":'.$payment->id.',"code":"'.$payment->code.'"}'),
        ];
        $mac = hash_hmac('sha256', "appId=mini-1&amount=50000&description=x&orderId=ZO77&message=ok&resultCode=1&transId=T1", self::KEY);
        $sorted = $data;
        ksort($sorted);
        $overall = hash_hmac('sha256', implode('&', array_map(fn ($k, $v) => "$k=$v", array_keys($sorted), $sorted)), self::KEY);

        $this->postJson('/api/webhooks/zalo-checkout', ['data' => $data, 'mac' => 'bad'])->assertJson(['returnCode' => -1]);
        $this->postJson('/api/webhooks/zalo-checkout', ['data' => $data, 'mac' => $mac, 'overallMac' => $overall])->assertJson(['returnCode' => 1]);
        $this->assertSame('ZO77', $payment->refresh()->zalo_order_id);
    }
}
