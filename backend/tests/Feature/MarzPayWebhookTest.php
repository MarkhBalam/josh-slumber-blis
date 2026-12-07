<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class MarzPayWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'marzpay-local-test-secret';

    private const BASE_URL =
        'https://wallet.wearemarz.com/api/v1';

    private const WEBHOOK_URL =
        '/api/payments/webhook/marzpay';

    /*
    |--------------------------------------------------------------------------
    | Database safety
    |--------------------------------------------------------------------------
    */

    protected function beforeRefreshingDatabase()
    {
        $connection = DB::connection();

        if (
            ! app()->environment('testing') ||
            $connection->getDriverName() !== 'mysql' ||
            $connection->getDatabaseName() !== 'josh_slumber_blis_test' ||
            $connection->selectOne(
                'SELECT DATABASE() AS database_name'
            )->database_name !== 'josh_slumber_blis_test'
        ) {
            throw new RuntimeException(
                'SAFETY STOP: Unexpected test database configuration.'
            );
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.marzpay.base_url' => self::BASE_URL,
            'services.marzpay.api_key' => 'test-api-key',
            'services.marzpay.api_secret' => 'test-api-secret',
            'services.marzpay.country' => 'UG',
            'services.marzpay.currency' => 'UGX',
            'services.marzpay.webhook_secret' =>
                self::WEBHOOK_SECRET,
        ]);

        Http::preventStrayRequests();
    }

    /*
    |--------------------------------------------------------------------------
    | Test helpers
    |--------------------------------------------------------------------------
    */

    private function createTestPayment(
        bool $withProviderUuid = true,
        string $orderStatus = 'pending'
    ): Payment {
        $order = Order::create([
            'order_number' => 'JSB-TEST-' . Str::uuid(),
            'customer_name' => 'Test Customer',
            'phone' => '256770000000',
            'email' => 'test@example.com',
            'delivery_address' => 'Kampala',
            'district' => 'Kampala',
            'subtotal' => 100000,
            'delivery_fee' => 0,
            'total' => 100000,
            'payment_method' => 'mtn_mobile_money',
            'payment_status' => 'pending',
            'order_status' => $orderStatus,
        ]);

        return Payment::create([
            'order_id' => $order->id,
            'method' => 'mtn_mobile_money',
            'payment_phone_number' => '+256770000000',
            'amount' => 100000,
            'transaction_reference' => (string) Str::uuid(),
            'provider' => 'marzpay',
            'provider_transaction_id' => $withProviderUuid
                ? (string) Str::uuid()
                : null,
            'currency' => 'UGX',
            'status' => 'pending',
        ]);
    }

    private function fakeProviderResponse(
        Payment $payment,
        string $uuid,
        string $status = 'completed',
        int $amount = 100000,
        string $currency = 'UGX',
        string $provider = 'MTN',
        string $phone = '+256770000000',
        ?string $reference = null
    ): void {
        Http::fake([
            self::BASE_URL . '/collect-money/' . $uuid =>
                Http::response([
                    'status' => 'success',
                    'data' => [
                        'transaction' => [
                            'uuid' => $uuid,
                            'reference' => $reference
                                ?? $payment->transaction_reference,
                            'status' => $status,
                            'provider_reference' => null,
                        ],
                        'collection' => [
                            'provider' => $provider,
                            'phone_number' => $phone,
                            'amount' => [
                                'raw' => $amount,
                                'currency' => $currency,
                            ],
                            'mode' => 'live',
                        ],
                    ],
                ], 200),
        ]);
    }

    private function sendWebhook(
        Payment $payment,
        string $uuid,
        string $status = 'completed'
    ) {
        $body = json_encode([
            'event_type' => 'collection.' . $status,
            'transaction' => [
                'uuid' => $uuid,
                'reference' => $payment->transaction_reference,
                'status' => $status,
            ],
        ], JSON_THROW_ON_ERROR);

        $timestamp = (string) time();

        $signature = hash_hmac(
            'sha256',
            $timestamp . '.' . $body,
            self::WEBHOOK_SECRET
        );

        return $this->call(
            'POST',
            self::WEBHOOK_URL,
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_MARZPAY_TIMESTAMP' => $timestamp,
                'HTTP_X_MARZPAY_SIGNATURE' =>
                    't=' . $timestamp . ',v1=' . $signature,
            ],
            $body
        );
    }

    private function assertPaymentRemainsPending(
        Payment $payment
    ): void {
        $this->assertSame(
            'pending',
            $payment->fresh()->status
        );

        $this->assertSame(
            'pending',
            $payment->order->fresh()->payment_status
        );

        $this->assertNull($payment->fresh()->paid_at);

        $this->assertNull(
            $payment->order->fresh()->paid_at
        );
    }

    private function assertReconciliationAlert(
        Payment $payment
    ): void {
        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'order_id' => $payment->order_id,
                'payment_id' => $payment->id,
                'provider' => 'marzpay',
                'status' => 'open',
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Payment processing tests
    |--------------------------------------------------------------------------
    */

    public function test_successful_webhook_marks_payment_and_order_paid(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse($payment, $uuid);

        $this->sendWebhook($payment, $uuid)
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame(
            'paid',
            $payment->fresh()->status
        );

        $this->assertSame(
            'paid',
            $payment->order->fresh()->payment_status
        );

        $this->assertNotNull($payment->fresh()->paid_at);

        $this->assertNotNull(
            $payment->order->fresh()->paid_at
        );

        $this->assertNotNull(
            $payment->fresh()->verified_at
        );

        Http::assertSentCount(1);
    }

    public function test_failed_webhook_does_not_mark_order_paid(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            status: 'failed'
        );

        $this->sendWebhook($payment, $uuid, 'failed')
            ->assertOk();

        $this->assertSame(
            'failed',
            $payment->fresh()->status
        );

        $this->assertSame(
            'pending',
            $payment->order->fresh()->payment_status
        );

        $this->assertNull($payment->fresh()->paid_at);
    }

    public function test_completed_webhook_cannot_override_pending_provider_status(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            status: 'processing'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);
    }

    public function test_duplicate_successful_webhooks_are_idempotent(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse($payment, $uuid);

        $this->sendWebhook($payment, $uuid)
            ->assertOk();

        $originalPaymentPaidAt =
            $payment->fresh()->paid_at->toDateTimeString();

        $originalOrderPaidAt =
            $payment->order->fresh()->paid_at->toDateTimeString();

        $this->travel(1)->minutes();

        $this->sendWebhook($payment, $uuid)
            ->assertOk();

        $this->assertSame(
            $originalPaymentPaidAt,
            $payment->fresh()->paid_at->toDateTimeString()
        );

        $this->assertSame(
            $originalOrderPaidAt,
            $payment->order->fresh()->paid_at->toDateTimeString()
        );

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            0
        );

        Http::assertSentCount(2);
    }

    public function test_webhook_recovers_missing_provider_uuid(): void
    {
        $payment = $this->createTestPayment(
            withProviderUuid: false
        );

        $uuid = (string) Str::uuid();

        $this->assertNull(
            $payment->provider_transaction_id
        );

        $this->fakeProviderResponse($payment, $uuid);

        $this->sendWebhook($payment, $uuid)
            ->assertOk();

        $this->assertSame(
            $uuid,
            $payment->fresh()->provider_transaction_id
        );

        $this->assertSame(
            'paid',
            $payment->fresh()->status
        );

        $this->assertSame(
            'paid',
            $payment->order->fresh()->payment_status
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Transaction identity and financial security tests
    |--------------------------------------------------------------------------
    */

    public function test_incorrect_amount_requires_reconciliation(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            amount: 50000
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);

        $this->assertReconciliationAlert($payment);
    }

    public function test_incorrect_currency_requires_reconciliation(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            currency: 'USD'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);

        $this->assertReconciliationAlert($payment);
    }

    public function test_incorrect_merchant_reference_requires_reconciliation(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            reference: (string) Str::uuid()
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);

        $this->assertReconciliationAlert($payment);
    }

    public function test_incorrect_phone_number_requires_reconciliation(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            phone: '+256771111111'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);

        $this->assertReconciliationAlert($payment);
    }

    public function test_incorrect_mobile_money_network_requires_reconciliation(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            provider: 'Airtel'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);

        $this->assertReconciliationAlert($payment);
    }

    public function test_conflicting_provider_uuid_is_rejected(): void
    {
        $payment = $this->createTestPayment();

        $originalUuid = $payment->provider_transaction_id;

        $conflictingUuid = (string) Str::uuid();

        $verifiedAt = now()->subMinutes(5)->startOfSecond();

        $payment->update([
            'verified_at' => $verifiedAt,
        ]);

        Http::fake([]);

        $this->sendWebhook($payment, $conflictingUuid)
            ->assertStatus(503);

        $this->assertSame(
            $originalUuid,
            $payment->fresh()->provider_transaction_id
        );

        $this->assertPaymentRemainsPending($payment);

        $this->assertSame(
            $verifiedAt->timestamp,
            $payment->fresh()->verified_at->timestamp
        );

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'order_id' => $payment->order_id,
                'payment_id' => $payment->id,
                'provider' => 'marzpay',
                'provider_transaction_id' => $originalUuid,
                'reported_status' => 'unknown',
                'reason' => 'webhook_transaction_uuid_conflict',
                'status' => 'open',
            ]
        );

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        /*
         * Repeated conflicting webhooks must not
         * create duplicate reconciliation alerts.
         */
        $this->sendWebhook($payment, $conflictingUuid)
            ->assertStatus(503);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertDatabaseCount('payments', 1);

        $this->assertSame(
            $originalUuid,
            $payment->fresh()->provider_transaction_id
        );

        $this->assertSame(
            $verifiedAt->timestamp,
            $payment->fresh()->verified_at->timestamp
        );

        $this->assertPaymentRemainsPending($payment);

        $this->assertReconciliationAlert($payment);

        Http::assertNothingSent();
    }

    public function test_missing_uuid_is_not_recovered_from_mismatched_transaction(): void
    {
        $payment = $this->createTestPayment(
            withProviderUuid: false
        );

        $uuid = (string) Str::uuid();

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            reference: (string) Str::uuid()
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertNull(
            $payment->fresh()->provider_transaction_id
        );

        $this->assertPaymentRemainsPending($payment);

        $this->assertReconciliationAlert($payment);
    }

    public function test_payment_for_cancelled_order_requires_reconciliation(): void
    {
        $payment = $this->createTestPayment(
            orderStatus: 'cancelled'
        );

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse($payment, $uuid);

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);

        $this->assertSame(
            'cancelled',
            $payment->order->fresh()->order_status
        );

        $this->assertReconciliationAlert($payment);
    }

    public function test_second_successful_payment_requires_reconciliation(): void
    {
        $firstPayment = $this->createTestPayment();

        $firstUuid = $firstPayment->provider_transaction_id;

        $this->fakeProviderResponse(
            $firstPayment,
            $firstUuid
        );

        $this->sendWebhook($firstPayment, $firstUuid)
            ->assertOk();

        $secondPayment = Payment::create([
            'order_id' => $firstPayment->order_id,
            'method' => 'mtn_mobile_money',
            'payment_phone_number' => '+256770000000',
            'amount' => 100000,
            'transaction_reference' => (string) Str::uuid(),
            'provider' => 'marzpay',
            'provider_transaction_id' => (string) Str::uuid(),
            'currency' => 'UGX',
            'status' => 'pending',
        ]);

        $secondUuid =
            $secondPayment->provider_transaction_id;

        $this->fakeProviderResponse(
            $secondPayment,
            $secondUuid
        );

        $this->sendWebhook($secondPayment, $secondUuid)
            ->assertStatus(503);

        $this->assertSame(
            'paid',
            $firstPayment->fresh()->status
        );

        $this->assertSame(
            'pending',
            $secondPayment->fresh()->status
        );

        $this->assertSame(
            'paid',
            $firstPayment->order->fresh()->payment_status
        );

        $this->assertReconciliationAlert($secondPayment);
    }

    public function test_provider_api_failure_does_not_mark_payment_paid(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        Http::fake([
            self::BASE_URL . '/collect-money/' . $uuid =>
                Http::response([
                    'status' => 'error',
                    'message' => 'Service unavailable.',
                ], 503),
        ]);

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);
    }


    /*
    |--------------------------------------------------------------------------
    | Unified Mobile Money webhook tests
    |--------------------------------------------------------------------------
    */

    private function createUnifiedTestPayment(
        bool $withProviderUuid = true,
        string $method = 'mobile_money',
        string $phone = '+256770000000'
    ): Payment {
        $payment = $this->createTestPayment(
            withProviderUuid: $withProviderUuid
        );

        $payment->order->update([
            'payment_method' => 'mobile_money',
        ]);

        $payment->update([
            'method' => $method,
            'payment_phone_number' => $phone,
        ]);

        return $payment->fresh();
    }

    private function assertUnifiedPaymentPaid(
        Payment $payment,
        string $expectedMethod,
        string $expectedUuid
    ): void {
        $payment = $payment->fresh();
        $order = $payment->order->fresh();

        $this->assertSame('paid', $payment->status);
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame($expectedMethod, $payment->method);
        $this->assertSame(
            $expectedUuid,
            $payment->provider_transaction_id
        );

        $this->assertSame(
            'mobile_money',
            $order->payment_method
        );

        $this->assertNotNull($payment->paid_at);
        $this->assertNotNull($payment->verified_at);
        $this->assertNotNull($order->paid_at);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            0
        );
    }

    public function test_unified_mtn_payment_is_verified_successfully(): void
    {
        $payment = $this->createUnifiedTestPayment(
            method: 'mtn_mobile_money'
        );

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            provider: 'MTN'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertUnifiedPaymentPaid(
            $payment,
            'mtn_mobile_money',
            $uuid
        );

        $this->assertDatabaseCount('payments', 1);

        Http::assertSentCount(1);
    }

    public function test_unified_airtel_payment_is_verified_successfully(): void
    {
        $payment = $this->createUnifiedTestPayment(
            method: 'airtel_money',
            phone: '+256750000000'
        );

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            provider: 'Airtel',
            phone: '+256750000000'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertUnifiedPaymentPaid(
            $payment,
            'airtel_money',
            $uuid
        );

        $this->assertDatabaseCount('payments', 1);

        Http::assertSentCount(1);
    }

    public function test_unified_webhook_recovers_missing_uuid_and_mtn_network(): void
    {
        $payment = $this->createUnifiedTestPayment(
            withProviderUuid: false
        );

        $uuid = (string) Str::uuid();

        $this->assertNull($payment->provider_transaction_id);
        $this->assertSame('mobile_money', $payment->method);

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            provider: 'MTN'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertOk();

        $this->assertUnifiedPaymentPaid(
            $payment,
            'mtn_mobile_money',
            $uuid
        );

        $this->assertDatabaseCount('payments', 1);

        Http::assertSentCount(1);
    }

    public function test_unified_webhook_recovers_missing_uuid_and_airtel_network(): void
    {
        $payment = $this->createUnifiedTestPayment(
            withProviderUuid: false,
            phone: '+256750000000'
        );

        $uuid = (string) Str::uuid();

        $this->assertNull($payment->provider_transaction_id);
        $this->assertSame('mobile_money', $payment->method);

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            provider: 'Airtel',
            phone: '+256750000000'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertOk();

        $this->assertUnifiedPaymentPaid(
            $payment,
            'airtel_money',
            $uuid
        );

        $this->assertDatabaseCount('payments', 1);

        Http::assertSentCount(1);
    }

    public function test_unified_webhook_rejects_unsupported_network(): void
    {
        $payment = $this->createUnifiedTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            provider: 'unsupported-network'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);

        $this->assertSame(
            'mobile_money',
            $payment->fresh()->method
        );

        $this->assertSame(
            $uuid,
            $payment->fresh()->provider_transaction_id
        );

        $this->assertSame(
            'mobile_money',
            $payment->order->fresh()->payment_method
        );

        $this->assertReconciliationAlert($payment);

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'payment_id' => $payment->id,
                'reason' => 'payment_method_mismatch',
                'status' => 'open',
            ]
        );

        Http::assertSentCount(1);
    }

    public function test_unified_webhook_cannot_change_previously_detected_network(): void
    {
        $payment = $this->createUnifiedTestPayment(
            method: 'mtn_mobile_money'
        );

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            provider: 'Airtel'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);

        $this->assertSame(
            'mtn_mobile_money',
            $payment->fresh()->method
        );

        $this->assertSame(
            $uuid,
            $payment->fresh()->provider_transaction_id
        );

        $this->assertSame(
            'mobile_money',
            $payment->order->fresh()->payment_method
        );

        $this->assertReconciliationAlert($payment);

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'payment_id' => $payment->id,
                'reason' => 'payment_method_mismatch',
                'status' => 'open',
            ]
        );

        Http::assertSentCount(1);
    }

    public function test_unified_webhook_cannot_recover_identity_from_mismatched_transaction(): void
    {
        $payment = $this->createUnifiedTestPayment(
            withProviderUuid: false
        );

        $uuid = (string) Str::uuid();

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            provider: 'MTN',
            reference: (string) Str::uuid()
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertNull(
            $payment->fresh()->provider_transaction_id
        );

        $this->assertSame(
            'mobile_money',
            $payment->fresh()->method
        );

        $this->assertSame(
            'mobile_money',
            $payment->order->fresh()->payment_method
        );

        $this->assertPaymentRemainsPending($payment);

        $this->assertReconciliationAlert($payment);

        $this->assertDatabaseCount('payments', 1);

        Http::assertSentCount(1);
    }

    public function test_failed_unified_webhook_leaves_order_unpaid(): void
    {
        $payment = $this->createUnifiedTestPayment(
            withProviderUuid: false,
            phone: '+256750000000'
        );

        $uuid = (string) Str::uuid();

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            status: 'failed',
            provider: 'Airtel',
            phone: '+256750000000'
        );

        $this->sendWebhook($payment, $uuid, 'failed')
            ->assertOk();

        $payment = $payment->fresh();
        $order = $payment->order->fresh();

        $this->assertSame('failed', $payment->status);
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('airtel_money', $payment->method);
        $this->assertSame('mobile_money', $order->payment_method);

        $this->assertSame(
            $uuid,
            $payment->provider_transaction_id
        );

        $this->assertNull($payment->paid_at);
        $this->assertNull($order->paid_at);
        $this->assertNotNull($payment->verified_at);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            0
        );

        Http::assertSentCount(1);
    }

    public function test_duplicate_unified_webhooks_are_idempotent(): void
    {
        $payment = $this->createUnifiedTestPayment(
            withProviderUuid: false
        );

        $uuid = (string) Str::uuid();

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            provider: 'MTN'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertOk();

        $this->assertUnifiedPaymentPaid(
            $payment,
            'mtn_mobile_money',
            $uuid
        );

        $originalPaymentPaidAt =
            $payment->fresh()->paid_at->toDateTimeString();

        $originalOrderPaidAt =
            $payment->order->fresh()->paid_at->toDateTimeString();

        $this->travel(1)->minutes();

        $this->sendWebhook($payment, $uuid)
            ->assertOk();

        $this->assertUnifiedPaymentPaid(
            $payment,
            'mtn_mobile_money',
            $uuid
        );

        $this->assertSame(
            $originalPaymentPaidAt,
            $payment->fresh()->paid_at->toDateTimeString()
        );

        $this->assertSame(
            $originalOrderPaidAt,
            $payment->order->fresh()->paid_at->toDateTimeString()
        );

        $this->assertDatabaseCount('payments', 1);

        Http::assertSentCount(2);
    }

    public function test_completed_unified_webhook_cannot_override_pending_provider_status(): void
    {
        $payment = $this->createUnifiedTestPayment(
            withProviderUuid: false
        );

        $uuid = (string) Str::uuid();

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            status: 'processing',
            provider: 'MTN'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);

        $this->assertSame(
            $uuid,
            $payment->fresh()->provider_transaction_id
        );

        $this->assertSame(
            'mtn_mobile_money',
            $payment->fresh()->method
        );

        $this->assertSame(
            'mobile_money',
            $payment->order->fresh()->payment_method
        );

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            0
        );

        Http::assertSentCount(1);
    }



    public function test_cancelled_pending_payment_requires_reconciliation(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            status: 'cancelled'
        );

        $this->sendWebhook($payment, $uuid, 'cancelled')
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'order_id' => $payment->order_id,
                'payment_id' => $payment->id,
                'provider' => 'marzpay',
                'provider_transaction_id' => $uuid,
                'reported_status' => 'cancelled',
                'reason' => 'payment_cancelled',
                'status' => 'open',
            ]
        );

        $this->assertNotNull(
            $payment->fresh()->verified_at
        );

        Http::assertSentCount(1);
    }

    public function test_cancelled_previously_paid_payment_preserves_paid_status(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $paidAt = now()->subMinute()->startOfSecond();

        $payment->update([
            'status' => 'paid',
            'paid_at' => $paidAt,
            'verified_at' => $paidAt,
        ]);

        $payment->order->update([
            'payment_status' => 'paid',
            'paid_at' => $paidAt,
        ]);

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            status: 'cancelled'
        );

        $this->sendWebhook($payment, $uuid, 'cancelled')
            ->assertStatus(503);

        $this->assertSame(
            'paid',
            $payment->fresh()->status
        );

        $this->assertSame(
            'paid',
            $payment->order->fresh()->payment_status
        );

        $this->assertSame(
            $paidAt->toISOString(),
            $payment->fresh()->paid_at->toISOString()
        );

        $this->assertSame(
            $paidAt->toISOString(),
            $payment->order->fresh()->paid_at->toISOString()
        );

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'order_id' => $payment->order_id,
                'payment_id' => $payment->id,
                'provider' => 'marzpay',
                'provider_transaction_id' => $uuid,
                'reported_status' => 'cancelled',
                'reason' => 'previously_paid_status_conflict',
                'status' => 'open',
            ]
        );

        Http::assertSentCount(1);
    }

    public function test_repeated_cancelled_webhooks_do_not_duplicate_alerts(): void
    {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            status: 'cancelled'
        );

        $this->sendWebhook($payment, $uuid, 'cancelled')
            ->assertStatus(503);

        $this->sendWebhook($payment, $uuid, 'cancelled')
            ->assertStatus(503);

        $this->assertPaymentRemainsPending($payment);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'payment_id' => $payment->id,
                'reported_status' => 'cancelled',
                'reason' => 'payment_cancelled',
                'status' => 'open',
            ]
        );

        Http::assertSentCount(2);
    }



    private function assertPaidPaymentAlertHandling(
        bool $resolved
    ): void {
        $payment = $this->createTestPayment();

        $uuid = $payment->provider_transaction_id;

        $paidAt = now()->subMinutes(5)->startOfSecond();

        $payment->update([
            'status' => 'paid',
            'paid_at' => $paidAt,
            'verified_at' => $paidAt,
        ]);

        $payment->order->update([
            'payment_status' => 'paid',
            'paid_at' => $paidAt,
        ]);

        $alert = \App\Models\PaymentReconciliationAlert::create([
            'order_id' => $payment->order_id,
            'payment_id' => $payment->id,
            'provider' => 'marzpay',
            'provider_transaction_id' => $uuid,
            'reported_status' => 'cancelled',
            'reason' => 'previously_paid_status_conflict',
            'status' => $resolved ? 'resolved' : 'open',
            'resolved_at' => $resolved ? now() : null,
            'resolution_notes' => $resolved
                ? 'Test reconciliation completed.'
                : null,
        ]);

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            status: 'completed'
        );

        $response = $this->sendWebhook($payment, $uuid);

        if ($resolved) {
            $response->assertOk()
                ->assertJson(['success' => true]);
        } else {
            $response->assertStatus(503);
        }

        $payment->refresh();

        $order = $payment->order->fresh();

        $this->assertSame('paid', $payment->status);

        $this->assertSame('paid', $order->payment_status);

        $this->assertSame(
            $paidAt->timestamp,
            $payment->paid_at->timestamp
        );

        $this->assertSame(
            $paidAt->timestamp,
            $order->paid_at->timestamp
        );

        $this->assertSame(
            $uuid,
            $payment->provider_transaction_id
        );

        if ($resolved) {
            $this->assertGreaterThan(
                $paidAt->timestamp,
                $payment->verified_at->timestamp
            );
        } else {
            $this->assertSame(
                $paidAt->timestamp,
                $payment->verified_at->timestamp
            );
        }

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'id' => $alert->id,
                'payment_id' => $payment->id,
                'order_id' => $order->id,
                'status' => $resolved ? 'resolved' : 'open',
                'reason' => 'previously_paid_status_conflict',
            ]
        );

        Http::assertSentCount(1);
    }

    public function test_paid_payment_with_open_alert_requires_reconciliation(): void
    {
        $this->assertPaidPaymentAlertHandling(false);
    }

    public function test_paid_payment_with_resolved_alert_allows_verification(): void
    {
        $this->assertPaidPaymentAlertHandling(true);
    }


    public function test_rejected_initialization_later_completed_requires_reconciliation(): void
    {
        $payment = $this->createTestPayment(false);

        $payment->update([
            'status' => 'failed',
            'initialization_rejection_code' => 'TEST_REJECTION',
        ]);

        $uuid = (string) Str::uuid();

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            status: 'completed'
        );

        $this->sendWebhook($payment, $uuid)
            ->assertStatus(503);

        $payment->refresh();

        $this->assertSame('failed', $payment->status);
        $this->assertSame($uuid, $payment->provider_transaction_id);
        $this->assertNull($payment->paid_at);

        $this->assertSame(
            'pending',
            $payment->order->fresh()->payment_status
        );

        $this->assertNull($payment->order->fresh()->paid_at);

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'provider_transaction_id' => $uuid,
                'reported_status' => 'paid',
                'reason' => 'rejected_initialization_transaction_conflict',
                'status' => 'open',
            ]
        );

        Http::assertSentCount(1);
    }

    public function test_rejected_initialization_later_failed_requires_reconciliation(): void
    {
        $payment = $this->createTestPayment(false);

        $payment->update([
            'status' => 'failed',
            'initialization_rejection_code' => 'TEST_REJECTION',
        ]);

        $uuid = (string) Str::uuid();

        $this->fakeProviderResponse(
            $payment,
            $uuid,
            status: 'failed'
        );

        $this->sendWebhook($payment, $uuid, 'failed')
            ->assertStatus(503);

        $payment->refresh();

        $this->assertSame('failed', $payment->status);
        $this->assertSame($uuid, $payment->provider_transaction_id);
        $this->assertNull($payment->paid_at);

        $this->assertSame(
            'pending',
            $payment->order->fresh()->payment_status
        );

        $this->assertNull($payment->order->fresh()->paid_at);

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
                'provider_transaction_id' => $uuid,
                'reported_status' => 'failed',
                'reason' => 'rejected_initialization_transaction_conflict',
                'status' => 'open',
            ]
        );

        Http::assertSentCount(1);
    }

}
