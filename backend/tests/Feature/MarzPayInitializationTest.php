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

class MarzPayInitializationTest extends TestCase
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
        string $method = 'mtn_mobile_money',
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
    | Successful initialization
    |--------------------------------------------------------------------------
    */

    public function test_mtn_payment_initializes_successfully(): void
    {
        $order = $this->createOrder();

        $uuid = (string) Str::uuid();

        $this->fakeInitialization($uuid);

        $response = $this->initializePayment($order);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.provider', 'marzpay')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.checkout_url', null)
            ->assertJsonPath('data.requires_redirect', false)
            ->assertJsonPath('data.existing_payment', false);

        $this->assertDatabaseCount('payments', 1);

        $payment = Payment::query()->firstOrFail();

        $this->assertSame(
            $uuid,
            $payment->provider_transaction_id
        );

        $this->assertSame(
            '+256770000000',
            $payment->payment_phone_number
        );

        $this->assertSame(
            'pending',
            $payment->status
        );

        $this->assertTrue(
            Str::isUuid($payment->transaction_reference)
        );

        $this->assertSame(
            $payment->transaction_reference,
            $response->json('data.transaction_reference')
        );

        $this->assertNull($payment->checkout_url);

        $this->assertOrderUnpaid($order);

        Http::assertSent(function (Request $request) use (
            $payment
        ) {
            $data = $request->data();

            return
                $request->method() === 'POST' &&
                $request->url() ===
                    self::BASE_URL . '/collect-money' &&
                (int) $data['amount'] === 100000 &&
                $data['phone_number'] === '+256770000000' &&
                $data['country'] === 'UG' &&
                $data['currency'] === 'UGX' &&
                $data['method'] === 'mobile_money' &&
                $data['reference'] ===
                    $payment->transaction_reference &&
                $data['callback_url'] === self::CALLBACK_URL &&
                $request->hasHeader(
                    'Authorization',
                    'Basic ' . base64_encode(
                        'test-api-key:test-api-secret'
                    )
                );
        });

        Http::assertSentCount(1);
    }

    public function test_airtel_payment_initializes_successfully(): void
    {
        $order = $this->createOrder(
            method: 'airtel_money',
            phone: '256750000000'
        );

        $uuid = (string) Str::uuid();

        $this->fakeInitialization(
            $uuid,
            provider: 'airteluganda'
        );

        $this->initializePayment($order)
            ->assertOk()
            ->assertJsonPath('data.provider', 'marzpay')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.requires_redirect', false);

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,

            'provider' => 'marzpay',

            'provider_transaction_id' => $uuid,

            'method' => 'airtel_money',

            'payment_phone_number' => '+256750000000',

            'status' => 'pending',
        ]);

        $this->assertOrderUnpaid($order);

        Http::assertSentCount(1);
    }

    public function test_customer_can_use_alternative_payment_phone(): void
    {
        $order = $this->createOrder();

        $uuid = (string) Str::uuid();

        $this->fakeInitialization($uuid);

        $this->initializePayment($order, [
            'payment_phone_number' => '0771 234 567',
        ])->assertOk();

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,

            'payment_phone_number' => '+256771234567',
        ]);

        $this->assertSame(
            '256770000000',
            $order->fresh()->phone
        );

        Http::assertSent(function (Request $request) {
            return $request->data()['phone_number']
                === '+256771234567';
        });

        Http::assertSentCount(1);
    }

    public function test_initialization_alone_cannot_mark_payment_paid(): void
    {
        $order = $this->createOrder();

        $uuid = (string) Str::uuid();

        $this->fakeInitialization(
            $uuid,
            status: 'completed'
        );

        $this->initializePayment($order)
            ->assertOk()
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,

            'provider_transaction_id' => $uuid,

            'status' => 'pending',
        ]);

        $this->assertOrderUnpaid($order);
    }

    /*
    |--------------------------------------------------------------------------
    | Authorization and input validation
    |--------------------------------------------------------------------------
    */

    public function test_invalid_payment_token_is_rejected(): void
    {
        $order = $this->createOrder();

        $this->initializePayment($order, [
            'payment_access_token' => str_repeat('b', 64),
        ])->assertStatus(403);

        $this->assertNoPaymentCreated();
    }

    public function test_missing_payment_token_is_rejected(): void
    {
        $order = $this->createOrder();

        $this->postJson(self::INITIALIZE_URL, [
            'order_number' => $order->order_number,
        ])->assertStatus(422);

        $this->assertNoPaymentCreated();
    }

    public function test_invalid_phone_number_is_rejected(): void
    {
        $order = $this->createOrder();

        $this->initializePayment($order, [
            'payment_phone_number' => '12345',
        ])->assertStatus(422);

        $this->assertNoPaymentCreated();
    }

    public function test_amount_below_minimum_is_rejected(): void
    {
        $order = $this->createOrder(amount: 499);

        $this->initializePayment($order)
            ->assertStatus(422);

        $this->assertNoPaymentCreated();
    }

    public function test_amount_above_maximum_is_rejected(): void
    {
        $order = $this->createOrder(
            amount: 10000001
        );

        $this->initializePayment($order)
            ->assertStatus(422);

        $this->assertNoPaymentCreated();
    }

    public function test_fractional_ugx_amount_is_rejected(): void
    {
        $order = $this->createOrder(
            amount: 1000.50
        );

        $this->initializePayment($order)
            ->assertStatus(422);

        $this->assertNoPaymentCreated();
    }

    public function test_card_payment_is_rejected(): void
    {
        $order = $this->createOrder(method: 'card');

        $this->initializePayment($order)
            ->assertStatus(422);

        $this->assertNoPaymentCreated();
    }

    public function test_cash_on_delivery_cannot_initialize_online_payment(): void
    {
        $order = $this->createOrder(
            method: 'cash_on_delivery'
        );

        $this->initializePayment($order)
            ->assertStatus(422);

        $this->assertNoPaymentCreated();
    }

    public function test_already_paid_order_cannot_initialize_payment(): void
    {
        $order = $this->createOrder(
            paymentStatus: 'paid'
        );

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertNoPaymentCreated();
    }

    public function test_cancelled_order_cannot_initialize_payment(): void
    {
        $order = $this->createOrder(
            orderStatus: 'cancelled'
        );

        $this->initializePayment($order)
            ->assertStatus(422);

        $this->assertNoPaymentCreated();
    }

    /*
    |--------------------------------------------------------------------------
    | Duplicate payment and retry protection
    |--------------------------------------------------------------------------
    */

    public function test_existing_pending_payment_is_reused(): void
    {
        $order = $this->createOrder();

        $previous = $this->createPreviousPayment($order);

        Http::fake([
            self::BASE_URL . '/collect-money/' .
                $previous->provider_transaction_id =>
                    Http::response(
                        $this->collectionResponse(
                            $previous->provider_transaction_id,
                            $previous->transaction_reference,
                            '+256770000000',
                            100000,
                            'MTN',
                            'processing'
                        ),
                        200
                    ),
        ]);

        $this->initializePayment($order)
            ->assertOk()
            ->assertJsonPath('data.existing_payment', true)
            ->assertJsonPath('data.requires_redirect', false)
            ->assertJsonPath(
                'data.transaction_reference',
                $previous->transaction_reference
            );

        $this->assertDatabaseCount('payments', 1);

        Http::assertSentCount(1);

        Http::assertSent(function (Request $request) {
            return $request->method() === 'GET';
        });

        $this->assertOrderUnpaid($order);
    }

    public function test_verified_failed_payment_allows_new_attempt(): void
    {
        $order = $this->createOrder();

        $previous = $this->createPreviousPayment(
            $order,
            status: 'failed'
        );

        $newUuid = (string) Str::uuid();

        Http::fake([
            self::BASE_URL . '/collect-money/' .
                $previous->provider_transaction_id =>
                    Http::response(
                        $this->collectionResponse(
                            $previous->provider_transaction_id,
                            $previous->transaction_reference,
                            '+256770000000',
                            100000,
                            'MTN',
                            'failed'
                        ),
                        200
                    ),

            self::BASE_URL . '/collect-money' =>
                function (Request $request) use ($newUuid) {
                    $data = $request->data();

                    return Http::response(
                        $this->collectionResponse(
                            $newUuid,
                            $data['reference'],
                            $data['phone_number'],
                            (int) $data['amount']
                        ),
                        201
                    );
                },
        ]);

        $this->initializePayment($order)
            ->assertOk()
            ->assertJsonPath('data.existing_payment', false);

        $this->assertDatabaseCount('payments', 2);

        $this->assertSame(
            'failed',
            $previous->fresh()->status
        );

        $newPayment = Payment::query()
            ->where('provider_transaction_id', $newUuid)
            ->firstOrFail();

        $this->assertNotSame(
            $previous->transaction_reference,
            $newPayment->transaction_reference
        );

        $this->assertSame(
            'pending',
            $newPayment->status
        );

        Http::assertSentCount(2);
    }

    public function test_late_success_on_failed_attempt_blocks_retry(): void
    {
        $order = $this->createOrder();

        $previous = $this->createPreviousPayment(
            $order,
            status: 'failed'
        );

        Http::fake([
            self::BASE_URL . '/collect-money/' .
                $previous->provider_transaction_id =>
                    Http::response(
                        $this->collectionResponse(
                            $previous->provider_transaction_id,
                            $previous->transaction_reference,
                            '+256770000000',
                            100000,
                            'MTN',
                            'completed'
                        ),
                        200
                    ),
        ]);

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'payment_id' => $previous->id,

                'provider' => 'marzpay',

                'status' => 'open',
            ]
        );

        Http::assertSentCount(1);

        Http::assertSent(function (Request $request) {
            return $request->method() === 'GET';
        });
    }

    public function test_missing_provider_uuid_blocks_another_attempt(): void
    {
        $order = $this->createOrder();

        $this->createPreviousPayment(
            $order,
            withUuid: false
        );

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        Http::assertNothingSent();
    }

    public function test_existing_order_lock_blocks_initialization(): void
    {
        $order = $this->createOrder();

        $lock = Cache::lock(
            'jsb:payment-initialize:' . $order->id,
            120
        );

        $this->assertTrue($lock->get());

        try {
            $this->initializePayment($order)
                ->assertStatus(409);

            $this->assertNoPaymentCreated();
        } finally {
            $lock->release();
        }
    }

    public function test_open_reconciliation_alert_blocks_initialization(): void
    {
        $order = $this->createOrder();

        $previous = $this->createPreviousPayment($order);

        PaymentReconciliationAlert::create([
            'order_id' => $order->id,

            'payment_id' => $previous->id,

            'provider' => 'marzpay',

            'provider_transaction_id' =>
                $previous->provider_transaction_id,

            'reported_status' => 'pending',

            'reason' => 'payment_method_mismatch',

            'status' => 'open',
        ]);

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        Http::assertNothingSent();
    }

    /*
    |--------------------------------------------------------------------------
    | Provider failures and response protection
    |--------------------------------------------------------------------------
    */

    public function test_network_mismatch_preserves_uuid_and_blocks_retry(): void
    {
        $order = $this->createOrder();

        $uuid = (string) Str::uuid();

        $this->fakeInitialization(
            $uuid,
            provider: 'airteluganda'
        );

        $this->initializePayment($order)
            ->assertStatus(409);

        $payment = Payment::query()->firstOrFail();

        $this->assertSame(
            $uuid,
            $payment->provider_transaction_id
        );

        $this->assertSame(
            'pending',
            $payment->status
        );

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'payment_id' => $payment->id,

                'provider_transaction_id' => $uuid,

                'reason' => 'payment_method_mismatch',

                'status' => 'open',
            ]
        );

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        $this->assertOrderUnpaid($order);

        Http::assertSentCount(1);
    }

    public function test_provider_api_failure_preserves_uncertain_payment(): void
    {
        $order = $this->createOrder();

        Http::fake([
            self::BASE_URL . '/collect-money' =>
                Http::response([
                    'status' => 'error',

                    'message' => 'Service unavailable.',
                ], 503),
        ]);

        $this->initializePayment($order)
            ->assertStatus(503);

        $this->assertDatabaseCount('payments', 1);

        $payment = Payment::query()->firstOrFail();

        $this->assertSame(
            'pending',
            $payment->status
        );

        $this->assertNull(
            $payment->provider_transaction_id
        );

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        $this->assertOrderUnpaid($order);

        Http::assertSentCount(1);
    }

    public function test_connection_failure_does_not_trigger_another_collection(): void
    {
        $order = $this->createOrder();

        $attempts = 0;

        Http::fake([
            self::BASE_URL . '/collect-money' =>
                function () use (&$attempts) {
                    $attempts++;

                    throw new \Illuminate\Http\Client\ConnectionException(
                        'Simulated connection timeout.'
                    );
                },
        ]);

        $this->initializePayment($order)
            ->assertStatus(503);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,

            'status' => 'pending',

            'provider_transaction_id' => null,
        ]);

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        $this->assertSame(1, $attempts);

        $this->assertOrderUnpaid($order);
    }

    public function test_mismatched_initialization_amount_blocks_retry(): void
    {
        $order = $this->createOrder();

        $uuid = (string) Str::uuid();

        Http::fake([
            self::BASE_URL . '/collect-money' =>
                function (Request $request) use ($uuid) {
                    $data = $request->data();

                    return Http::response(
                        $this->collectionResponse(
                            $uuid,
                            $data['reference'],
                            $data['phone_number'],
                            50000
                        ),
                        201
                    );
                },
        ]);

        $this->initializePayment($order)
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,

            'amount' => 100000,

            'status' => 'pending',

            'provider_transaction_id' => $uuid,

            'paid_at' => null,
        ]);

        $payment = Payment::query()
            ->where('order_id', $order->id)
            ->firstOrFail();

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'provider' => 'marzpay',
                'provider_transaction_id' => $uuid,
                'reported_status' => 'pending',
                'reason' => 'initialization_amount_mismatch',
                'status' => 'open',
            ]
        );

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        $this->assertOrderUnpaid($order);

        Http::assertSentCount(1);
    }


    /*
    |--------------------------------------------------------------------------
    | Unified Mobile Money initialization
    |--------------------------------------------------------------------------
    */

    public function test_unified_mobile_money_detects_mtn(): void
    {
        $order = $this->createOrder(method: 'mobile_money');
        $uuid = (string) Str::uuid();

        $this->fakeInitialization($uuid, provider: 'mtnuganda');

        $this->initializePayment($order)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.provider', 'marzpay')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.requires_redirect', false)
            ->assertJsonPath('data.existing_payment', false);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'provider' => 'marzpay',
            'provider_transaction_id' => $uuid,
            'method' => 'mtn_mobile_money',
            'payment_phone_number' => '+256770000000',
            'status' => 'pending',
        ]);

        $this->assertSame(
            'mobile_money',
            $order->fresh()->payment_method
        );

        $this->assertOrderUnpaid($order);
        $this->assertDatabaseCount('payment_reconciliation_alerts', 0);

        Http::assertSent(function (Request $request) {
            return $request->method() === 'POST'
                && $request->data()['method'] === 'mobile_money';
        });

        Http::assertSentCount(1);
    }

    public function test_unified_mobile_money_detects_airtel(): void
    {
        $order = $this->createOrder(
            method: 'mobile_money',
            phone: '256750000000'
        );

        $uuid = (string) Str::uuid();

        $this->fakeInitialization($uuid, provider: 'airteluganda');

        $this->initializePayment($order)
            ->assertOk()
            ->assertJsonPath('data.provider', 'marzpay')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.requires_redirect', false);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'provider' => 'marzpay',
            'provider_transaction_id' => $uuid,
            'method' => 'airtel_money',
            'payment_phone_number' => '+256750000000',
            'status' => 'pending',
        ]);

        $this->assertSame(
            'mobile_money',
            $order->fresh()->payment_method
        );

        $this->assertOrderUnpaid($order);
        $this->assertDatabaseCount('payment_reconciliation_alerts', 0);

        Http::assertSentCount(1);
    }

    public function test_unified_payment_can_use_alternative_network(): void
    {
        $order = $this->createOrder(
            method: 'mobile_money',
            phone: '256770000000'
        );

        $uuid = (string) Str::uuid();

        $this->fakeInitialization($uuid, provider: 'airteluganda');

        $this->initializePayment($order, [
            'payment_phone_number' => '0751 234 567',
        ])->assertOk();

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'provider_transaction_id' => $uuid,
            'method' => 'airtel_money',
            'payment_phone_number' => '+256751234567',
            'status' => 'pending',
        ]);

        $this->assertSame(
            '256770000000',
            $order->fresh()->phone
        );

        $this->assertSame(
            'mobile_money',
            $order->fresh()->payment_method
        );

        Http::assertSent(function (Request $request) {
            return $request->data()['phone_number']
                === '+256751234567';
        });

        $this->assertOrderUnpaid($order);

        Http::assertSentCount(1);
    }

    public function test_unified_payment_rejects_unsupported_network(): void
    {
        $order = $this->createOrder(method: 'mobile_money');
        $uuid = (string) Str::uuid();

        $this->fakeInitialization(
            $uuid,
            provider: 'unsupported-network'
        );

        $this->initializePayment($order)->assertStatus(409);

        $payment = Payment::query()
            ->where('order_id', $order->id)
            ->firstOrFail();

        $this->assertSame($uuid, $payment->provider_transaction_id);
        $this->assertSame('mobile_money', $payment->method);
        $this->assertSame('pending', $payment->status);

        $this->assertDatabaseHas('payment_reconciliation_alerts', [
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'provider' => 'marzpay',
            'provider_transaction_id' => $uuid,
            'reason' => 'payment_method_mismatch',
            'status' => 'open',
        ]);

        $this->initializePayment($order)->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);
        $this->assertOrderUnpaid($order);

        Http::assertSentCount(1);
    }

    public function test_unified_initialization_cannot_mark_order_paid(): void
    {
        $order = $this->createOrder(method: 'mobile_money');
        $uuid = (string) Str::uuid();

        $this->fakeInitialization(
            $uuid,
            provider: 'mtnuganda',
            status: 'completed'
        );

        $this->initializePayment($order)
            ->assertOk()
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'provider_transaction_id' => $uuid,
            'method' => 'mtn_mobile_money',
            'status' => 'pending',
            'paid_at' => null,
        ]);

        $this->assertOrderUnpaid($order);

        Http::assertSentCount(1);
    }

    public function test_existing_unified_pending_payment_is_reused(): void
    {
        $order = $this->createOrder(method: 'mobile_money');

        $previous = $this->createPreviousPayment($order);

        $previous->update([
            'method' => 'mtn_mobile_money',
        ]);

        Http::fake([
            self::BASE_URL . '/collect-money/' .
                $previous->provider_transaction_id =>
                    Http::response(
                        $this->collectionResponse(
                            $previous->provider_transaction_id,
                            $previous->transaction_reference,
                            '+256770000000',
                            100000,
                            'MTN',
                            'processing'
                        ),
                        200
                    ),
        ]);

        $this->initializePayment($order)
            ->assertOk()
            ->assertJsonPath('data.existing_payment', true)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath(
                'data.transaction_reference',
                $previous->transaction_reference
            );

        $this->assertDatabaseCount('payments', 1);

        $this->assertSame(
            'mtn_mobile_money',
            $previous->fresh()->method
        );

        $this->assertSame(
            'mobile_money',
            $order->fresh()->payment_method
        );

        Http::assertSent(function (Request $request) {
            return $request->method() === 'GET';
        });

        Http::assertSentCount(1);

        $this->assertOrderUnpaid($order);
    }

    public function test_failed_unified_mtn_payment_can_retry_with_airtel(): void
    {
        $order = $this->createOrder(method: 'mobile_money');

        $previous = $this->createPreviousPayment(
            $order,
            status: 'failed'
        );

        $previous->update([
            'method' => 'mtn_mobile_money',
        ]);

        $newUuid = (string) Str::uuid();

        Http::fake([
            self::BASE_URL . '/collect-money/' .
                $previous->provider_transaction_id =>
                    Http::response(
                        $this->collectionResponse(
                            $previous->provider_transaction_id,
                            $previous->transaction_reference,
                            '+256770000000',
                            100000,
                            'MTN',
                            'failed'
                        ),
                        200
                    ),

            self::BASE_URL . '/collect-money' =>
                function (Request $request) use ($newUuid) {
                    $data = $request->data();

                    return Http::response(
                        $this->collectionResponse(
                            $newUuid,
                            $data['reference'],
                            $data['phone_number'],
                            (int) $data['amount'],
                            'airteluganda',
                            'processing'
                        ),
                        201
                    );
                },
        ]);

        $this->initializePayment($order, [
            'payment_phone_number' => '0750000000',
        ])->assertOk()
            ->assertJsonPath('data.existing_payment', false)
            ->assertJsonPath('data.status', 'pending');

        $this->assertDatabaseCount('payments', 2);

        $this->assertSame('failed', $previous->fresh()->status);
        $this->assertSame('mtn_mobile_money', $previous->fresh()->method);

        $newPayment = Payment::query()
            ->where('provider_transaction_id', $newUuid)
            ->firstOrFail();

        $this->assertSame('airtel_money', $newPayment->method);

        $this->assertSame(
            '+256750000000',
            $newPayment->payment_phone_number
        );

        $this->assertSame('pending', $newPayment->status);

        $this->assertNotSame(
            $previous->transaction_reference,
            $newPayment->transaction_reference
        );

        $this->assertSame(
            'mobile_money',
            $order->fresh()->payment_method
        );

        $this->assertDatabaseCount('payment_reconciliation_alerts', 0);
        $this->assertOrderUnpaid($order);

        Http::assertSentCount(2);
    }

    public function test_unified_payment_without_uuid_blocks_duplicate_collection(): void
    {
        $order = $this->createOrder(method: 'mobile_money');

        $previous = $this->createPreviousPayment(
            $order,
            withUuid: false
        );

        $this->initializePayment($order)->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        $this->assertSame('mobile_money', $previous->fresh()->method);
        $this->assertNull($previous->fresh()->provider_transaction_id);
        $this->assertSame('pending', $previous->fresh()->status);

        $this->assertOrderUnpaid($order);

        Http::assertNothingSent();
    }

    public function test_pesapal_cannot_initialize_new_unified_payment(): void
    {
        config([
            'services.payment_gateway' => 'pesapal',
            'services.pesapal.consumer_key' => 'test-consumer-key',
            'services.pesapal.consumer_secret' => 'test-consumer-secret',
        ]);

        $order = $this->createOrder(method: 'mobile_money');

        $this->initializePayment($order)->assertStatus(422);

        $this->assertNoPaymentCreated();
        $this->assertOrderUnpaid($order);
    }

    public function test_early_unified_webhook_confirmation_is_preserved(): void
    {
        $order = $this->createOrder(method: 'mobile_money');
        $uuid = (string) Str::uuid();

        Http::fake([
            self::BASE_URL . '/collect-money/' . $uuid =>
                function () use ($order, $uuid) {
                    $payment = Payment::query()
                        ->where('order_id', $order->id)
                        ->firstOrFail();

                    return Http::response(
                        $this->collectionResponse(
                            $uuid,
                            $payment->transaction_reference,
                            '+256770000000',
                            100000,
                            'MTN',
                            'completed'
                        ),
                        200
                    );
                },

            self::BASE_URL . '/collect-money' =>
                function (Request $request) use ($order, $uuid) {
                    $data = $request->data();

                    $payment = Payment::query()
                        ->where('order_id', $order->id)
                        ->firstOrFail();

                    $this->assertSame('mobile_money', $payment->method);
                    $this->assertNull($payment->provider_transaction_id);

                    $verification = app(
                        \App\Services\Payments\MarzPayVerificationService::class
                    )->verify($payment, $uuid);

                    $this->assertSame('paid', $verification['status']);

                    return Http::response(
                        $this->collectionResponse(
                            $uuid,
                            $data['reference'],
                            $data['phone_number'],
                            (int) $data['amount'],
                            'mtnuganda',
                            'processing'
                        ),
                        201
                    );
                },
        ]);

        $this->initializePayment($order)
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->assertDatabaseCount('payments', 1);

        $payment = Payment::query()
            ->where('order_id', $order->id)
            ->firstOrFail();

        $this->assertSame($uuid, $payment->provider_transaction_id);
        $this->assertSame('mtn_mobile_money', $payment->method);
        $this->assertSame('paid', $payment->status);
        $this->assertSame('paid', $order->fresh()->payment_status);

        $this->assertSame(
            'mobile_money',
            $order->fresh()->payment_method
        );

        $this->assertNotNull($payment->paid_at);
        $this->assertNotNull($order->fresh()->paid_at);

        $this->assertDatabaseCount('payment_reconciliation_alerts', 0);

        Http::assertSentCount(2);
    }



    /*
    |--------------------------------------------------------------------------
    | Initialization transaction recovery
    |--------------------------------------------------------------------------
    */

    private function assertInitializationRecoveryConflict(
        Order $order,
        string $uuid,
        string $reason
    ): void {
        $this->initializePayment($order)
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('payments', 1);

        $payment = Payment::query()
            ->where('order_id', $order->id)
            ->firstOrFail();

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'provider' => 'marzpay',
            'provider_transaction_id' => $uuid,
            'amount' => 100000,
            'currency' => 'UGX',
            'payment_phone_number' => '+256770000000',
            'status' => 'pending',
            'paid_at' => null,
        ]);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'provider' => 'marzpay',
                'provider_transaction_id' => $uuid,
                'reported_status' => 'pending',
                'reason' => $reason,
                'status' => 'open',
            ]
        );

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertOrderUnpaid($order);

        Http::assertSentCount(1);
    }

    public function test_initialization_currency_mismatch_retains_uuid(): void
    {
        $order = $this->createOrder();

        $uuid = (string) Str::uuid();

        Http::fake([
            self::BASE_URL . '/collect-money' =>
                function (Request $request) use ($uuid) {
                    $data = $request->data();

                    return Http::response(
                        $this->collectionResponse(
                            $uuid,
                            $data['reference'],
                            $data['phone_number'],
                            (int) $data['amount'],
                            currency: 'USD'
                        ),
                        201
                    );
                },
        ]);

        $this->assertInitializationRecoveryConflict(
            $order,
            $uuid,
            'initialization_currency_mismatch'
        );
    }

    public function test_initialization_phone_mismatch_retains_uuid(): void
    {
        $order = $this->createOrder();

        $uuid = (string) Str::uuid();

        Http::fake([
            self::BASE_URL . '/collect-money' =>
                function (Request $request) use ($uuid) {
                    $data = $request->data();

                    return Http::response(
                        $this->collectionResponse(
                            $uuid,
                            $data['reference'],
                            '+256771111111',
                            (int) $data['amount']
                        ),
                        201
                    );
                },
        ]);

        $this->assertInitializationRecoveryConflict(
            $order,
            $uuid,
            'initialization_phone_mismatch'
        );
    }

    public function test_incomplete_initialization_response_retains_uuid(): void
    {
        $order = $this->createOrder();

        $uuid = (string) Str::uuid();

        Http::fake([
            self::BASE_URL . '/collect-money' =>
                function (Request $request) use ($uuid) {
                    $data = $request->data();

                    $response = $this->collectionResponse(
                        $uuid,
                        $data['reference'],
                        $data['phone_number'],
                        (int) $data['amount']
                    );

                    unset($response['data']['collection']);

                    return Http::response($response, 201);
                },
        ]);

        $this->assertInitializationRecoveryConflict(
            $order,
            $uuid,
            'initialization_incomplete_response'
        );
    }

    public function test_duplicate_provider_uuid_preserves_original_ownership(): void
    {
        $originalOrder = $this->createOrder();

        $originalOrder->update([
            'payment_access_token_hash' =>
                hash('sha256', str_repeat('b', 64)),
        ]);

        $originalPayment = $this->createPreviousPayment(
            $originalOrder
        );

        $uuid = $originalPayment->provider_transaction_id;

        $newOrder = $this->createOrder();

        $this->fakeInitialization($uuid);

        $this->initializePayment($newOrder)
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('payments', 2);

        $this->assertDatabaseHas('payments', [
            'id' => $originalPayment->id,
            'order_id' => $originalOrder->id,
            'provider_transaction_id' => $uuid,
            'status' => 'pending',
        ]);

        $newPayment = Payment::query()
            ->where('order_id', $newOrder->id)
            ->firstOrFail();

        $this->assertDatabaseHas('payments', [
            'id' => $newPayment->id,
            'provider_transaction_id' => null,
            'status' => 'pending',
            'paid_at' => null,
        ]);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'order_id' => $newOrder->id,
                'payment_id' => $newPayment->id,
                'provider' => 'marzpay',
                'provider_transaction_id' => null,
                'reported_status' => 'pending',
                'reason' => 'provider_transaction_id_already_assigned',
                'status' => 'open',
            ]
        );

        $this->initializePayment($newOrder)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 2);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertOrderUnpaid($originalOrder);

        $this->assertOrderUnpaid($newOrder);

        Http::assertSentCount(1);
    }



    public function test_initialization_reference_mismatch_blocks_retry(): void
    {
        $order = $this->createOrder();

        $uuid = (string) Str::uuid();

        $incorrectReference = (string) Str::uuid();

        Http::fake([
            self::BASE_URL . '/collect-money' =>
                function (Request $request) use (
                    $uuid,
                    $incorrectReference
                ) {
                    $data = $request->data();

                    return Http::response(
                        $this->collectionResponse(
                            $uuid,
                            $incorrectReference,
                            $data['phone_number'],
                            (int) $data['amount']
                        ),
                        201
                    );
                },
        ]);

        $this->initializePayment($order)
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('payments', 1);

        $payment = Payment::query()
            ->where('order_id', $order->id)
            ->firstOrFail();

        $this->assertNotSame(
            $incorrectReference,
            $payment->transaction_reference
        );

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'order_id' => $order->id,
            'provider' => 'marzpay',
            'provider_transaction_id' => null,
            'amount' => 100000,
            'status' => 'pending',
            'paid_at' => null,
        ]);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'provider' => 'marzpay',
                'provider_transaction_id' => null,
                'reported_status' => 'pending',
                'reason' => 'initialization_reference_mismatch',
                'status' => 'open',
            ]
        );

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertOrderUnpaid($order);

        Http::assertSentCount(1);
    }



    private function assertCancelledAttemptBlocksRetry(
        string $previousStatus
    ): void {
        $order = $this->createOrder();

        $previous = $this->createPreviousPayment(
            $order,
            status: $previousStatus
        );

        Http::fake([
            self::BASE_URL . '/collect-money/' .
                $previous->provider_transaction_id =>
                    Http::response(
                        $this->collectionResponse(
                            $previous->provider_transaction_id,
                            $previous->transaction_reference,
                            '+256770000000',
                            100000,
                            'MTN',
                            'cancelled'
                        ),
                        200
                    ),
        ]);

        $this->initializePayment($order)
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseHas('payments', [
            'id' => $previous->id,
            'order_id' => $order->id,
            'provider' => 'marzpay',
            'provider_transaction_id' =>
                $previous->provider_transaction_id,
            'transaction_reference' =>
                $previous->transaction_reference,
            'status' => $previousStatus,
            'amount' => 100000,
            'paid_at' => null,
        ]);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertDatabaseHas(
            'payment_reconciliation_alerts',
            [
                'order_id' => $order->id,
                'payment_id' => $previous->id,
                'provider' => 'marzpay',
                'provider_transaction_id' =>
                    $previous->provider_transaction_id,
                'reported_status' => 'cancelled',
                'reason' => 'payment_cancelled',
                'status' => 'open',
            ]
        );

        $this->initializePayment($order)
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('payments', 1);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );

        $this->assertOrderUnpaid($order);

        Http::assertSentCount(1);

        Http::assertSent(function (Request $request) {
            return $request->method() === 'GET';
        });

        Http::assertNotSent(function (Request $request) {
            return $request->method() === 'POST';
        });
    }

    public function test_cancelled_pending_attempt_blocks_retry(): void
    {
        $this->assertCancelledAttemptBlocksRetry('pending');
    }

    public function test_cancelled_failed_attempt_blocks_retry(): void
    {
        $this->assertCancelledAttemptBlocksRetry('failed');
    }



    public function test_cancelled_initialization_response_blocks_retry(): void
    {
        $order = $this->createOrder();

        $uuid = (string) Str::uuid();

        $this->fakeInitialization(
            $uuid,
            status: 'cancelled'
        );

        $this->assertInitializationRecoveryConflict(
            $order,
            $uuid,
            'initialization_payment_cancelled'
        );
    }


    public function test_unapproved_rejection_code_remains_unresolved(): void
    {
        $order = $this->createOrder();

        Http::fake([
            self::BASE_URL . '/collect-money' =>
                Http::response([
                    'status' => 'error',
                    'error_code' => 'IP_NOT_WHITELISTED',
                ], 403),
        ]);

        $this->initializePayment($order)
            ->assertStatus(503);

        $payment = Payment::query()->firstOrFail();

        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->provider_transaction_id);
        $this->assertNull($payment->initialization_rejection_code);
        $this->assertNull($payment->verified_at);

        $this->assertOrderUnpaid($order);

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        Http::assertSentCount(1);
    }

    public function test_server_error_does_not_allow_duplicate_initialization(): void
    {
        $order = $this->createOrder();

        Http::fake([
            self::BASE_URL . '/collect-money' =>
                Http::response([
                    'status' => 'error',
                ], 500),
        ]);

        $this->initializePayment($order)
            ->assertStatus(503);

        $payment = Payment::query()->firstOrFail();

        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->provider_transaction_id);
        $this->assertNull($payment->initialization_rejection_code);

        $this->assertOrderUnpaid($order);

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);

        Http::assertSentCount(1);
    }

    public function test_connection_failure_does_not_allow_duplicate_initialization(): void
    {
        $order = $this->createOrder();

        Http::fake([
            self::BASE_URL . '/collect-money' =>
                Http::failedConnection(),
        ]);

        $this->initializePayment($order)
            ->assertStatus(503);

        $payment = Payment::query()->firstOrFail();

        $this->assertSame('pending', $payment->status);
        $this->assertNull($payment->provider_transaction_id);
        $this->assertNull($payment->initialization_rejection_code);

        $this->assertOrderUnpaid($order);

        $this->initializePayment($order)
            ->assertStatus(409);

        $this->assertDatabaseCount('payments', 1);
    }

}
