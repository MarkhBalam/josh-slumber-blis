<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentReconciliationAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class MarzPayCancellationTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URL =
        'https://wallet.wearemarz.com/api/v1';

    private const INITIALIZE_URL =
        '/api/payments/initialize';

    private const CALLBACK_URL =
        'https://example.com/api/payments/webhook/marzpay';

    private const TOKEN =
        'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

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
            'services.payment_gateway' => 'marzpay',

            'services.marzpay.base_url' =>
                self::BASE_URL,

            'services.marzpay.api_key' =>
                'test-api-key',

            'services.marzpay.api_secret' =>
                'test-api-secret',

            'services.marzpay.country' => 'UG',

            'services.marzpay.currency' => 'UGX',

            'services.marzpay.callback_url' =>
                self::CALLBACK_URL,

            'services.marzpay.webhook_secret' =>
                'marzpay-local-test-secret',
        ]);

        Http::preventStrayRequests();
    }

    /*
    |--------------------------------------------------------------------------
    | Test helpers
    |--------------------------------------------------------------------------
    */

    private function createOrder(
        string $method = 'mobile_money',
        string $phone = '256770000000',
        float $amount = 100000,
        string $paymentStatus = 'pending',
        string $orderStatus = 'pending'
    ): Order {
        return Order::create([
            'order_number' => 'JSB-TEST-' . Str::uuid(),

            'customer_name' => 'Test Customer',

            'phone' => $phone,

            'email' => 'test@example.com',

            'delivery_address' => 'Kampala',

            'district' => 'Kampala',

            'subtotal' => $amount,

            'delivery_fee' => 0,

            'total' => $amount,

            'payment_method' => $method,

            'payment_status' => $paymentStatus,

            'order_status' => $orderStatus,

            'payment_access_token_hash' =>
                hash('sha256', self::TOKEN),
        ]);
    }

    private function initializePayment(
        Order $order,
        array $extra = []
    ) {
        return $this->postJson(
            self::INITIALIZE_URL,
            array_merge([
                'order_number' => $order->order_number,

                'payment_access_token' => self::TOKEN,
            ], $extra)
        );
    }

    private function createPreviousPayment(
        Order $order,
        string $status = 'pending',
        bool $withUuid = true
    ): Payment {
        return Payment::create([
            'order_id' => $order->id,

            'method' => $order->payment_method,

            'payment_phone_number' => '+256770000000',

            'amount' => $order->total,

            'transaction_reference' => (string) Str::uuid(),

            'provider' => 'marzpay',

            'provider_transaction_id' => $withUuid
                ? (string) Str::uuid()
                : null,

            'currency' => 'UGX',

            'status' => $status,
        ]);
    }

    private function collectionResponse(
        string $uuid,
        string $reference,
        string $phone,
        int $amount,
        string $provider = 'mtnuganda',
        string $status = 'processing',
        string $currency = 'UGX'
    ): array {
        return [
            'status' => 'success',

            'data' => [
                'transaction' => [
                    'uuid' => $uuid,

                    'reference' => $reference,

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
        ];
    }

    private function fakeInitialization(
        string $uuid,
        string $provider = 'mtnuganda',
        string $status = 'processing'
    ): void {
        Http::fake([
            self::BASE_URL . '/collect-money' =>
                function (Request $request) use (
                    $uuid,
                    $provider,
                    $status
                ) {
                    $data = $request->data();

                    return Http::response(
                        $this->collectionResponse(
                            $uuid,
                            $data['reference'],
                            $data['phone_number'],
                            (int) $data['amount'],
                            $provider,
                            $status
                        ),
                        201
                    );
                },
        ]);
    }

    private function assertNoPaymentCreated(): void
    {
        $this->assertDatabaseCount('payments', 0);

        Http::assertNothingSent();
    }

    private function assertOrderUnpaid(Order $order): void
    {
        $this->assertSame(
            'pending',
            $order->fresh()->payment_status
        );

        $this->assertNull(
            $order->fresh()->paid_at
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Customer cancellation tests
    |--------------------------------------------------------------------------
    */


    private const CANCEL_URL =
        '/api/payments/cancel-order';

    private function cancelOrder(
        Order $order,
        array $extra = []
    ) {
        return $this->postJson(
            self::CANCEL_URL,
            array_merge([
                'order_number' => $order->order_number,
                'payment_access_token' => self::TOKEN,
            ], $extra)
        );
    }

    private function fakeVerification(
        Payment $payment,
        string $status = 'failed'
    ): void {
        Http::fake([
            self::BASE_URL . '/collect-money/' .
                $payment->provider_transaction_id =>
                    Http::response(
                        $this->collectionResponse(
                            $payment->provider_transaction_id,
                            $payment->transaction_reference,
                            $payment->payment_phone_number,
                            (int) $payment->amount,
                            'mtnuganda',
                            $status
                        ),
                        200
                    ),
        ]);
    }

    private function assertCancelled(Order $order): void
    {
        $order->refresh();

        $this->assertSame(
            'cancelled',
            $order->order_status
        );

        $this->assertNotNull($order->cancelled_at);

        $this->assertOrderUnpaid($order);
    }

    private function assertNotCancelled(Order $order): void
    {
        $this->assertSame(
            'pending',
            $order->fresh()->order_status
        );

        $this->assertNull(
            $order->fresh()->cancelled_at
        );
    }

    public function test_order_without_attempts_can_be_cancelled(): void
    {
        Http::fake([]);

        $order = $this->createOrder();

        $this->cancelOrder($order)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath(
                'data.order_number',
                $order->order_number
            )
            ->assertJsonPath(
                'data.order_status',
                'cancelled'
            );

        $this->assertCancelled($order);
        $this->assertNoPaymentCreated();
    }

    public function test_verified_failed_payment_allows_cancellation(): void
    {
        $order = $this->createOrder();

        $payment = $this->createPreviousPayment(
            $order,
            'failed'
        );

        $this->fakeVerification($payment);

        $this->cancelOrder($order)->assertOk();

        $this->assertCancelled($order);

        $this->assertSame(
            'failed',
            $payment->fresh()->status
        );

        $this->assertDatabaseCount('payments', 1);

        Http::assertSentCount(1);
    }

    public function test_multiple_failed_attempts_are_verified(): void
    {
        $order = $this->createOrder();

        $first = $this->createPreviousPayment(
            $order,
            'failed'
        );

        $second = $this->createPreviousPayment(
            $order,
            'failed'
        );

        $this->fakeVerification($first);
        $this->fakeVerification($second);

        $this->cancelOrder($order)->assertOk();

        $this->assertCancelled($order);

        $this->assertDatabaseCount('payments', 2);

        Http::assertSentCount(2);
    }

    public function test_repeated_cancellation_is_safe(): void
    {
        Http::fake([]);

        $order = $this->createOrder();

        $this->cancelOrder($order)->assertOk();

        $timestamp = $order->fresh()->cancelled_at;

        $this->cancelOrder($order)->assertOk();

        $this->assertCancelled($order);

        $this->assertEquals(
            $timestamp,
            $order->fresh()->cancelled_at
        );

        Http::assertNothingSent();
    }

    public function test_invalid_token_cannot_cancel_order(): void
    {
        Http::fake([]);

        $order = $this->createOrder();

        $this->cancelOrder($order, [
            'payment_access_token' => str_repeat('b', 64),
        ])->assertForbidden();

        $this->assertNotCancelled($order);

        Http::assertNothingSent();
    }

    public function test_nonexistent_order_returns_forbidden(): void
    {
        Http::fake([]);

        $order = $this->createOrder();

        $this->cancelOrder($order, [
            'order_number' => 'NONEXISTENT-ORDER',
        ])->assertForbidden();

        $this->assertNotCancelled($order);

        Http::assertNothingSent();
    }

    public function test_missing_authorization_is_rejected(): void
    {
        Http::fake([]);

        $this->postJson(self::CANCEL_URL, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'order_number',
                'payment_access_token',
            ]);

        Http::assertNothingSent();
    }

    public function test_cash_on_delivery_order_is_not_eligible(): void
    {
        Http::fake([]);

        $order = $this->createOrder(
            method: 'cash_on_delivery'
        );

        $this->cancelOrder($order)
            ->assertUnprocessable();

        $this->assertNotCancelled($order);

        Http::assertNothingSent();
    }

    public function test_paid_order_cannot_be_cancelled(): void
    {
        Http::fake([]);

        $order = $this->createOrder(
            paymentStatus: 'paid'
        );

        $this->cancelOrder($order)->assertConflict();

        $this->assertNotCancelled($order);

        $this->assertSame(
            'paid',
            $order->fresh()->payment_status
        );

        Http::assertNothingSent();
    }

    public function test_pending_attempt_blocks_cancellation(): void
    {
        Http::fake([]);

        $order = $this->createOrder();

        $payment = $this->createPreviousPayment($order);

        $this->cancelOrder($order)->assertConflict();

        $this->assertNotCancelled($order);

        $this->assertSame(
            'pending',
            $payment->fresh()->status
        );

        Http::assertNothingSent();
    }

    public function test_paid_attempt_blocks_cancellation(): void
    {
        Http::fake([]);

        $order = $this->createOrder();

        $this->createPreviousPayment($order, 'paid');

        $this->cancelOrder($order)->assertConflict();

        $this->assertNotCancelled($order);

        Http::assertNothingSent();
    }

    public function test_missing_provider_uuid_blocks_cancellation(): void
    {
        Http::fake([]);

        $order = $this->createOrder();

        $this->createPreviousPayment(
            $order,
            'failed',
            false
        );

        $this->cancelOrder($order)->assertConflict();

        $this->assertNotCancelled($order);

        Http::assertNothingSent();
    }

    public function test_open_reconciliation_alert_blocks_cancellation(): void
    {
        Http::fake([]);

        $order = $this->createOrder();

        $payment = $this->createPreviousPayment(
            $order,
            'failed'
        );

        PaymentReconciliationAlert::create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'provider' => 'marzpay',
            'provider_transaction_id' =>
                $payment->provider_transaction_id,
            'reported_status' => 'pending',
            'reason' => 'payment_method_mismatch',
            'status' => 'open',
        ]);

        $this->cancelOrder($order)->assertConflict();

        $this->assertNotCancelled($order);

        Http::assertNothingSent();
    }

    public function test_provider_unavailable_blocks_cancellation(): void
    {
        $order = $this->createOrder();

        $payment = $this->createPreviousPayment(
            $order,
            'failed'
        );

        Http::fake([
            self::BASE_URL . '/collect-money/' .
                $payment->provider_transaction_id =>
                    Http::response([], 503),
        ]);

        $this->cancelOrder($order)->assertConflict();

        $this->assertNotCancelled($order);

        Http::assertSentCount(1);
    }

    public function test_provider_reporting_paid_blocks_cancellation(): void
    {
        $order = $this->createOrder();

        $payment = $this->createPreviousPayment(
            $order,
            'failed'
        );

        $this->fakeVerification(
            $payment,
            'completed'
        );

        $this->cancelOrder($order)->assertConflict();

        $this->assertNotCancelled($order);

        Http::assertSentCount(1);
    }

    public function test_initialization_lock_blocks_cancellation(): void
    {
        Http::fake([]);

        $order = $this->createOrder();

        $lock = Cache::lock(
            'jsb:payment-initialize:' . $order->id,
            120
        );

        $this->assertTrue($lock->get());

        try {
            $this->cancelOrder($order)
                ->assertConflict();

            $this->assertNotCancelled($order);

            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_cancelled_order_cannot_initialize_payment(): void
    {
        Http::fake([]);

        $order = $this->createOrder();

        $this->cancelOrder($order)->assertOk();

        $this->initializePayment($order)
            ->assertUnprocessable();

        $this->assertCancelled($order);
        $this->assertNoPaymentCreated();
    }

    public function test_cancellation_requests_are_rate_limited(): void
    {
        Http::fake([]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson(self::CANCEL_URL, [])
                ->assertUnprocessable();
        }

        $this->postJson(self::CANCEL_URL, [])
            ->assertStatus(429);

        Http::assertNothingSent();
    }
}
