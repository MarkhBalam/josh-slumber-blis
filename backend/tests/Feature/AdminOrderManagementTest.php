<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentReconciliationAlert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class AdminOrderManagementTest extends TestCase
{
    use RefreshDatabase;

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

        Http::preventStrayRequests();
        Http::fake([]);
    }

    private function createOrder(array $overrides = []): Order
    {
        return Order::create(array_merge([
            'order_number' => 'JSB-ADMIN-TEST-' . strtoupper(bin2hex(random_bytes(4))),
            'customer_name' => 'Test Customer',
            'phone' => '256700123456',
            'email' => 'test@example.com',
            'delivery_address' => 'Test Address',
            'district' => 'Kampala',
            'delivery_notes' => 'Test order only',
            'subtotal' => 150000,
            'delivery_fee' => 0,
            'total' => 150000,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ], $overrides));
    }

    private function actingAsAdmin(): void
    {
        Sanctum::actingAs(
            User::factory()->create(['is_admin' => true])
        );
    }

    public function test_guest_cannot_access_admin_orders(): void
    {
        $this->getJson('/api/admin/orders')
            ->assertUnauthorized();
    }

    public function test_guest_cannot_collect_cod_payment(): void
    {
        $order = $this->createOrder();

        $this->postJson(
            "/api/admin/orders/{$order->id}/collect-payment",
            ['confirm_collected' => true]
        )->assertUnauthorized();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_non_admin_cannot_access_admin_orders_or_collect_payment(): void
    {
        $order = $this->createOrder();

        Sanctum::actingAs(
            User::factory()->create(['is_admin' => false])
        );

        $this->getJson('/api/admin/orders')
            ->assertForbidden();

        $this->postJson(
            "/api/admin/orders/{$order->id}/collect-payment",
            ['confirm_collected' => true]
        )->assertForbidden();

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_admin_can_view_orders(): void
    {
        $order = $this->createOrder();
        $this->actingAsAdmin();

        $this->getJson('/api/admin/orders')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment([
                'order_number' => $order->order_number,
            ]);
    }

    public function test_valid_order_transition_records_confirmation_timestamp(): void
    {
        $order = $this->createOrder();
        $this->actingAsAdmin();

        $this->putJson("/api/admin/orders/{$order->id}", [
            'order_status' => 'confirmed',
        ])->assertOk()
            ->assertJsonPath('data.order_status', 'confirmed');

        $order->refresh();

        $this->assertNotNull($order->confirmed_at);
    }

    public function test_invalid_order_transition_is_rejected(): void
    {
        $order = $this->createOrder();
        $this->actingAsAdmin();

        $this->putJson("/api/admin/orders/{$order->id}", [
            'order_status' => 'delivered',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $this->assertSame('pending', $order->fresh()->order_status);
    }

    public function test_payment_status_cannot_be_manually_updated(): void
    {
        $order = $this->createOrder([
            'payment_method' => 'pesapal',
        ]);

        $this->actingAsAdmin();

        $this->putJson("/api/admin/orders/{$order->id}", [
            'order_status' => 'confirmed',
            'payment_status' => 'paid',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payment_status');

        $order->refresh();

        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('pending', $order->order_status);
    }

    public function test_cod_collection_creates_payment_record(): void
    {
        $order = $this->createOrder();
        $this->actingAsAdmin();

        $this->postJson(
            "/api/admin/orders/{$order->id}/collect-payment",
            ['confirm_collected' => true]
        )->assertOk()
            ->assertJsonPath('data.payment_status', 'paid');

        $order->refresh();
        $payment = Payment::where('order_id', $order->id)->firstOrFail();

        $this->assertSame('paid', $order->payment_status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame('cash_on_delivery', $payment->method);
        $this->assertSame('paid', $payment->status);
        $this->assertSame('manual_cod', $payment->provider);
        $this->assertSame('UGX', $payment->currency);
        $this->assertEquals(150000, $payment->amount);
        $this->assertNotNull($payment->paid_at);
        $this->assertStringStartsWith(
            'JSB-COD-',
            $payment->transaction_reference
        );
    }

    public function test_cod_payment_cannot_be_collected_twice(): void
    {
        $order = $this->createOrder();
        $this->actingAsAdmin();

        $endpoint = "/api/admin/orders/{$order->id}/collect-payment";

        $this->postJson($endpoint, [
            'confirm_collected' => true,
        ])->assertOk();

        $this->postJson($endpoint, [
            'confirm_collected' => true,
        ])->assertUnprocessable();

        $this->assertSame(
            1,
            Payment::where('order_id', $order->id)->count()
        );
    }

    public function test_cancelled_order_cannot_collect_cod_payment(): void
    {
        $order = $this->createOrder([
            'order_status' => 'cancelled',
        ]);

        $this->actingAsAdmin();

        $this->postJson(
            "/api/admin/orders/{$order->id}/collect-payment",
            ['confirm_collected' => true]
        )->assertUnprocessable();

        $this->assertDatabaseCount('payments', 0);
        $this->assertSame('pending', $order->fresh()->payment_status);
    }


    private function createOnlinePayment(
        Order $order,
        string $status = 'pending'
    ): Payment {
        return Payment::create([
            'order_id' => $order->id,
            'method' => 'mtn_mobile_money',
            'payment_phone_number' => '+256770000000',
            'amount' => $order->total,
            'transaction_reference' => (string) Str::uuid(),
            'provider_transaction_id' => (string) Str::uuid(),
            'provider' => 'marzpay',
            'currency' => 'UGX',
            'status' => $status,
            'paid_at' => $status === 'paid' ? now() : null,
        ]);
    }

    private function createOpenPaymentAlert(
        Payment $payment
    ): void {
        PaymentReconciliationAlert::create([
            'order_id' => $payment->order_id,
            'payment_id' => $payment->id,
            'provider' => 'marzpay',
            'provider_transaction_id' =>
                $payment->provider_transaction_id,
            'reported_status' => 'unknown',
            'reason' => 'test_payment_conflict',
            'status' => 'open',
        ]);
    }

    private function assertTransitionBlocked(
        Order $order,
        string $next
    ): void {
        $originalStatus = $order->order_status;
        $originalPaymentStatus = $order->payment_status;

        $this->putJson("/api/admin/orders/{$order->id}", [
            'order_status' => $next,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('order_status');

        $order->refresh();

        $this->assertSame(
            $originalStatus,
            $order->order_status
        );

        $this->assertSame(
            $originalPaymentStatus,
            $order->payment_status
        );

        Http::assertNothingSent();
    }

    private function assertCashCollectionBlocked(
        Order $order
    ): void {
        $originalPaymentStatus = $order->payment_status;

        $paymentCount = Payment::where(
            'order_id',
            $order->id
        )->count();

        $this->postJson(
            "/api/admin/orders/{$order->id}/collect-payment",
            ['confirm_collected' => true]
        )->assertUnprocessable()
            ->assertJsonValidationErrors('payment');

        $this->assertSame(
            $originalPaymentStatus,
            $order->fresh()->payment_status
        );

        $this->assertSame(
            $paymentCount,
            Payment::where('order_id', $order->id)->count()
        );

        Http::assertNothingSent();
    }

    public function test_unpaid_online_order_cannot_be_fulfilled(): void
    {
        $this->actingAsAdmin();

        $transitions = [
            'pending' => 'confirmed',
            'confirmed' => 'processing',
            'processing' => 'out_for_delivery',
            'out_for_delivery' => 'delivered',
        ];

        foreach ($transitions as $current => $next) {
            $order = $this->createOrder([
                'payment_method' => 'mobile_money',
                'order_status' => $current,
            ]);

            $this->assertTransitionBlocked($order, $next);
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_paid_online_order_can_be_confirmed(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
            'payment_status' => 'paid',
            'paid_at' => now(),
        ]);

        $this->createOnlinePayment($order, 'paid');

        $this->putJson("/api/admin/orders/{$order->id}", [
            'order_status' => 'confirmed',
        ])->assertOk()
            ->assertJsonPath('data.order_status', 'confirmed')
            ->assertJsonPath('data.payment_status', 'paid');

        $this->assertNotNull($order->fresh()->confirmed_at);

        $this->assertDatabaseCount('payments', 1);

        Http::assertNothingSent();
    }

    public function test_online_order_without_payment_attempts_can_be_cancelled(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $this->putJson("/api/admin/orders/{$order->id}", [
            'order_status' => 'cancelled',
        ])->assertOk()
            ->assertJsonPath('data.order_status', 'cancelled');

        $this->assertNotNull($order->fresh()->cancelled_at);

        $this->assertDatabaseCount('payments', 0);

        Http::assertNothingSent();
    }

    public function test_order_with_pending_online_payment_cannot_be_cancelled(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $payment = $this->createOnlinePayment($order);

        $this->assertTransitionBlocked($order, 'cancelled');

        $this->assertSame('pending', $payment->fresh()->status);

        $this->assertNull($order->fresh()->cancelled_at);
    }

    public function test_order_with_only_failed_payments_can_be_cancelled(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $payment = $this->createOnlinePayment($order, 'failed');

        $this->mock(
            \App\Services\Payments\MarzPayVerificationService::class,
            function ($mock) use ($payment) {
                $mock->shouldReceive('verify')
                    ->once()
                    ->withArgs(function ($candidate) use ($payment) {
                        return $candidate instanceof Payment &&
                            $candidate->id === $payment->id;
                    })
                    ->andReturn(['status' => 'failed']);
            }
        );

        $this->putJson("/api/admin/orders/{$order->id}", [
            'order_status' => 'cancelled',
        ])->assertOk()
            ->assertJsonPath('data.order_status', 'cancelled');

        $this->assertSame('failed', $payment->fresh()->status);

        $this->assertNotNull($order->fresh()->cancelled_at);

        Http::assertNothingSent();
    }

    public function test_paid_online_order_cannot_be_cancelled(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
            'payment_status' => 'paid',
            'paid_at' => now(),
        ]);

        $payment = $this->createOnlinePayment($order, 'paid');

        $this->assertTransitionBlocked($order, 'cancelled');

        $this->assertSame('paid', $payment->fresh()->status);

        $this->assertNull($order->fresh()->cancelled_at);
    }

    public function test_paid_order_with_open_alert_cannot_be_confirmed(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
            'payment_status' => 'paid',
            'paid_at' => now(),
        ]);

        $payment = $this->createOnlinePayment($order, 'paid');

        $this->createOpenPaymentAlert($payment);

        $this->assertTransitionBlocked($order, 'confirmed');

        $this->assertNull($order->fresh()->confirmed_at);

        $this->assertDatabaseCount(
            'payment_reconciliation_alerts',
            1
        );
    }

    public function test_cod_collection_is_blocked_by_open_payment_alert(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder();

        $payment = $this->createOnlinePayment($order, 'failed');

        $this->createOpenPaymentAlert($payment);

        $this->assertCashCollectionBlocked($order);

        $this->assertSame('failed', $payment->fresh()->status);

        $this->assertNull($order->fresh()->paid_at);
    }

    public function test_cod_collection_is_blocked_by_pending_online_payment(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder();

        $payment = $this->createOnlinePayment($order);

        $this->assertCashCollectionBlocked($order);

        $this->assertSame('pending', $payment->fresh()->status);

        $this->assertNull($order->fresh()->paid_at);
    }

    public function test_online_order_cannot_be_collected_manually(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $this->assertCashCollectionBlocked($order);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_unpaid_cod_order_can_complete_fulfilment(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder();

        foreach ([
            'confirmed',
            'processing',
            'out_for_delivery',
            'delivered',
        ] as $next) {
            $this->putJson("/api/admin/orders/{$order->id}", [
                'order_status' => $next,
            ])->assertOk()
                ->assertJsonPath('data.order_status', $next)
                ->assertJsonPath('data.payment_status', 'pending');
        }

        $order->refresh();

        $this->assertNotNull($order->confirmed_at);
        $this->assertNotNull($order->out_for_delivery_at);
        $this->assertNotNull($order->delivered_at);

        $this->assertDatabaseCount('payments', 0);

        Http::assertNothingSent();
    }

    public function test_paid_cod_order_cannot_be_cancelled(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder();

        $this->postJson(
            "/api/admin/orders/{$order->id}/collect-payment",
            ['confirm_collected' => true]
        )->assertOk();

        $order->refresh();

        $this->assertTransitionBlocked($order, 'cancelled');

        $this->assertDatabaseCount('payments', 1);

        $this->assertNull($order->fresh()->cancelled_at);
    }


    public function test_cancellation_is_blocked_when_provider_reports_paid(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $this->createOnlinePayment($order, 'failed');

        $this->mock(
            \App\Services\Payments\MarzPayVerificationService::class,
            function ($mock) {
                $mock->shouldReceive('verify')
                    ->once()
                    ->andReturn(['status' => 'paid']);
            }
        );

        $this->assertTransitionBlocked($order, 'cancelled');
        $this->assertNull($order->fresh()->cancelled_at);
    }

    public function test_cancellation_is_blocked_when_verification_is_unavailable(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $this->createOnlinePayment($order, 'failed');

        $this->mock(
            \App\Services\Payments\MarzPayVerificationService::class,
            function ($mock) {
                $mock->shouldReceive('verify')
                    ->once()
                    ->andThrow(
                        new RuntimeException('Provider unavailable')
                    );
            }
        );

        $this->assertTransitionBlocked($order, 'cancelled');
        $this->assertNull($order->fresh()->cancelled_at);
    }

    public function test_cancellation_is_blocked_when_transaction_id_is_missing(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $payment = $this->createOnlinePayment($order, 'failed');

        $payment->update([
            'provider_transaction_id' => null,
        ]);

        $this->assertTransitionBlocked($order, 'cancelled');
        $this->assertNull($order->fresh()->cancelled_at);
    }

    public function test_cancellation_is_blocked_during_payment_initialization(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $lock = \Illuminate\Support\Facades\Cache::lock(
            'jsb:payment-initialize:' . $order->id,
            120
        );

        $this->assertTrue($lock->get());

        try {
            $this->assertTransitionBlocked($order, 'cancelled');
            $this->assertNull($order->fresh()->cancelled_at);
        } finally {
            $lock->release();
        }
    }

    public function test_cancellation_is_blocked_by_open_reconciliation_alert(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $payment = $this->createOnlinePayment($order, 'failed');

        $this->createOpenPaymentAlert($payment);

        $this->assertTransitionBlocked($order, 'cancelled');
        $this->assertNull($order->fresh()->cancelled_at);
    }

    public function test_unpaid_cod_order_can_be_cancelled(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder();

        $this->putJson("/api/admin/orders/{$order->id}", [
            'order_status' => 'cancelled',
        ])->assertOk()
            ->assertJsonPath('data.order_status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'pending');

        $this->assertNotNull($order->fresh()->cancelled_at);
        $this->assertDatabaseCount('payments', 0);

        Http::assertNothingSent();
    }


    public function test_verified_failed_pesapal_payment_can_be_cancelled(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mtn_mobile_money',
        ]);

        $payment = $this->createOnlinePayment($order, 'failed');

        $payment->update([
            'provider' => 'pesapal',
        ]);

        $this->mock(
            \App\Services\Payments\PesapalVerificationService::class,
            function ($mock) use ($payment) {
                $mock->shouldReceive('verify')
                    ->once()
                    ->withArgs(function ($candidate) use ($payment) {
                        return $candidate instanceof Payment &&
                            $candidate->id === $payment->id;
                    })
                    ->andReturn(['status' => 'failed']);
            }
        );

        $this->putJson("/api/admin/orders/{$order->id}", [
            'order_status' => 'cancelled',
        ])->assertOk()
            ->assertJsonPath('data.order_status', 'cancelled');

        $this->assertNotNull($order->fresh()->cancelled_at);

        Http::assertNothingSent();
    }

    public function test_cancellation_is_blocked_when_new_payment_appears_during_verification(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $this->createOnlinePayment($order, 'failed');

        $this->mock(
            \App\Services\Payments\MarzPayVerificationService::class,
            function ($mock) use ($order) {
                $mock->shouldReceive('verify')
                    ->once()
                    ->andReturnUsing(function () use ($order) {
                        $this->createOnlinePayment($order, 'failed');

                        return ['status' => 'failed'];
                    });
            }
        );

        $this->assertTransitionBlocked($order, 'cancelled');

        $this->assertNull($order->fresh()->cancelled_at);
        $this->assertDatabaseCount('payments', 2);
    }

    public function test_cancellation_is_blocked_when_payment_status_changes_during_verification(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $payment = $this->createOnlinePayment($order, 'failed');

        $this->mock(
            \App\Services\Payments\MarzPayVerificationService::class,
            function ($mock) use ($payment) {
                $mock->shouldReceive('verify')
                    ->once()
                    ->andReturnUsing(function () use ($payment) {
                        $payment->update([
                            'status' => 'pending',
                        ]);

                        return ['status' => 'failed'];
                    });
            }
        );

        $this->assertTransitionBlocked($order, 'cancelled');

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertNull($order->fresh()->cancelled_at);
    }

    public function test_cancellation_releases_lock_after_verification_failure(): void
    {
        $this->actingAsAdmin();

        $order = $this->createOrder([
            'payment_method' => 'mobile_money',
        ]);

        $this->createOnlinePayment($order, 'failed');

        $this->mock(
            \App\Services\Payments\MarzPayVerificationService::class,
            function ($mock) {
                $mock->shouldReceive('verify')
                    ->once()
                    ->andThrow(
                        new RuntimeException('Provider unavailable')
                    );
            }
        );

        $this->assertTransitionBlocked($order, 'cancelled');

        $lock = \Illuminate\Support\Facades\Cache::lock(
            'jsb:payment-initialize:' . $order->id,
            120
        );

        $this->assertTrue($lock->get());

        $lock->release();
    }

}
