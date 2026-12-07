<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class OrderCreationTest extends TestCase
{
    use RefreshDatabase;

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

        Http::preventStrayRequests();
        Http::fake([]);
    }

    /*
    |--------------------------------------------------------------------------
    | Test helpers
    |--------------------------------------------------------------------------
    */

    private function createTestVariant(
        array $overrides = []
    ): ProductVariant {
        $identifier = (string) Str::uuid();

        $category = Category::create([
            'name' => 'Test Mattresses',
            'slug' => 'test-category-' . $identifier,
            'is_active' => true,
        ]);

        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Test Mattress',
            'slug' => 'test-product-' . $identifier,
            'is_active' => true,
        ]);

        return ProductVariant::create(array_merge([
            'product_id' => $product->id,
            'sku' => 'TEST-' . $identifier,
            'label' => '6×8',
            'size_label' => '6×8',
            'price' => 100000,
            'stock_status' => 'in_stock',
            'is_active' => true,
        ], $overrides));
    }

    private function checkoutPayload(
        ProductVariant $variant,
        string $paymentMethod = 'mobile_money',
        int $quantity = 1
    ): array {
        return [
            'customer_name' => 'Test Customer',
            'phone' => '0770000000',
            'email' => 'test@example.com',
            'delivery_address' => 'Test Delivery Address',
            'district' => 'Kampala',
            'delivery_notes' => 'Test order only',
            'payment_method' => $paymentMethod,
            'items' => [
                [
                    'variant_id' => $variant->id,
                    'quantity' => $quantity,
                ],
            ],
        ];
    }

    private function assertNoOrderCreated(): void
    {
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('payments', 0);

        Http::assertNothingSent();
    }

    /*
    |--------------------------------------------------------------------------
    | Gateway-specific payment method combinations
    |--------------------------------------------------------------------------
    */

    public static function paymentMethodCases(): array
    {
        return [
            // MarzPay

            'marzpay accepts cash on delivery' => [
                'marzpay',
                'cash_on_delivery',
                true,
            ],

            'marzpay accepts unified mobile money' => [
                'marzpay',
                'mobile_money',
                true,
            ],

            'marzpay accepts legacy MTN' => [
                'marzpay',
                'mtn_mobile_money',
                true,
            ],

            'marzpay accepts legacy Airtel' => [
                'marzpay',
                'airtel_money',
                true,
            ],

            'marzpay rejects card' => [
                'marzpay',
                'card',
                false,
            ],

            'marzpay rejects invalid method' => [
                'marzpay',
                'invalid_payment_method',
                false,
            ],

            // Pesapal

            'pesapal accepts cash on delivery' => [
                'pesapal',
                'cash_on_delivery',
                true,
            ],

            'pesapal rejects unified mobile money' => [
                'pesapal',
                'mobile_money',
                false,
            ],

            'pesapal accepts MTN' => [
                'pesapal',
                'mtn_mobile_money',
                true,
            ],

            'pesapal accepts Airtel' => [
                'pesapal',
                'airtel_money',
                true,
            ],

            'pesapal accepts card' => [
                'pesapal',
                'card',
                true,
            ],

            'pesapal rejects invalid method' => [
                'pesapal',
                'invalid_payment_method',
                false,
            ],

            // Unsupported gateway

            'unsupported gateway accepts cash on delivery' => [
                'unsupported_gateway',
                'cash_on_delivery',
                true,
            ],

            'unsupported gateway rejects unified mobile money' => [
                'unsupported_gateway',
                'mobile_money',
                false,
            ],

            'unsupported gateway rejects MTN' => [
                'unsupported_gateway',
                'mtn_mobile_money',
                false,
            ],

            'unsupported gateway rejects Airtel' => [
                'unsupported_gateway',
                'airtel_money',
                false,
            ],

            'unsupported gateway rejects card' => [
                'unsupported_gateway',
                'card',
                false,
            ],

            'unsupported gateway rejects invalid method' => [
                'unsupported_gateway',
                'invalid_payment_method',
                false,
            ],
        ];
    }

    #[DataProvider('paymentMethodCases')]
    public function test_gateway_specific_payment_method_validation(
        string $gateway,
        string $paymentMethod,
        bool $allowed
    ): void {
        config([
            'services.payment_gateway' => $gateway,
        ]);

        $variant = $this->createTestVariant();

        $response = $this->postJson(
            '/api/orders',
            $this->checkoutPayload(
                $variant,
                $paymentMethod
            )
        );

        if (! $allowed) {
            $response->assertUnprocessable()
                ->assertJsonValidationErrors('payment_method');

            $this->assertNoOrderCreated();

            return;
        }

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath(
                'data.payment_method',
                $paymentMethod
            )
            ->assertJsonPath(
                'data.payment_status',
                'pending'
            )
            ->assertJsonPath(
                'data.order_status',
                'pending'
            )
            ->assertJsonPath(
                'data.phone',
                '256770000000'
            )
            ->assertJsonCount(1, 'data.items')
            ->assertJsonCount(0, 'data.payments');

        $order = Order::query()
            ->where(
                'order_number',
                $response->json('data.order_number')
            )
            ->firstOrFail();

        $this->assertSame(
            $paymentMethod,
            $order->payment_method
        );

        $this->assertSame(
            'pending',
            $order->payment_status
        );

        $this->assertSame(
            'pending',
            $order->order_status
        );

        $this->assertNull($order->paid_at);

        $this->assertEquals(
            100000,
            $order->total
        );

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('payments', 0);

        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_id' => $variant->product_id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_price' => 100000,
            'subtotal' => 100000,
        ]);

        Http::assertNothingSent();
    }

    /*
    |--------------------------------------------------------------------------
    | Order pricing and security
    |--------------------------------------------------------------------------
    */

    public function test_order_totals_use_database_prices(): void
    {
        config([
            'services.payment_gateway' => 'marzpay',
        ]);

        $variant = $this->createTestVariant([
            'price' => 125000,
        ]);

        $payload = $this->checkoutPayload(
            $variant,
            'mobile_money',
            3
        );

        // Simulate a customer attempting to manipulate prices.

        $payload['subtotal'] = 1;
        $payload['delivery_fee'] = 0;
        $payload['total'] = 1;

        $payload['items'][0]['price'] = 1;
        $payload['items'][0]['unit_price'] = 1;
        $payload['items'][0]['subtotal'] = 1;

        $response = $this->postJson(
            '/api/orders',
            $payload
        );

        $response->assertCreated();

        $order = Order::query()
            ->where(
                'order_number',
                $response->json('data.order_number')
            )
            ->firstOrFail();

        $this->assertEquals(
            375000,
            $order->subtotal
        );

        $this->assertEquals(
            0,
            $order->delivery_fee
        );

        $this->assertEquals(
            375000,
            $order->total
        );

        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_variant_id' => $variant->id,
            'quantity' => 3,
            'unit_price' => 125000,
            'subtotal' => 375000,
        ]);

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('payments', 0);

        Http::assertNothingSent();
    }

    public function test_order_creation_returns_secure_payment_access_token(): void
    {
        config([
            'services.payment_gateway' => 'marzpay',
        ]);

        $variant = $this->createTestVariant();

        $response = $this->postJson(
            '/api/orders',
            $this->checkoutPayload(
                $variant,
                'mobile_money'
            )
        );

        $response->assertCreated();

        $token = $response->json('payment_access_token');

        $this->assertIsString($token);

        $this->assertMatchesRegularExpression(
            '/\A[a-f0-9]{64}\z/',
            $token
        );

        $order = Order::query()
            ->where(
                'order_number',
                $response->json('data.order_number')
            )
            ->firstOrFail();

        $this->assertSame(
            hash('sha256', $token),
            $order->payment_access_token_hash
        );

        $this->assertNotSame(
            $token,
            $order->payment_access_token_hash
        );

        $this->assertArrayNotHasKey(
            'payment_access_token_hash',
            $response->json('data')
        );

        $this->assertArrayNotHasKey(
            'payment_access_token',
            $response->json('data')
        );

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('payments', 0);

        Http::assertNothingSent();
    }

    /*
    |--------------------------------------------------------------------------
    | Product availability
    |--------------------------------------------------------------------------
    */

    public function test_inactive_product_variant_cannot_be_ordered(): void
    {
        config([
            'services.payment_gateway' => 'marzpay',
        ]);

        $variant = $this->createTestVariant([
            'is_active' => false,
        ]);

        $this->postJson(
            '/api/orders',
            $this->checkoutPayload(
                $variant,
                'mobile_money'
            )
        )->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertNoOrderCreated();
    }

    public function test_out_of_stock_product_variant_cannot_be_ordered(): void
    {
        config([
            'services.payment_gateway' => 'marzpay',
        ]);

        $variant = $this->createTestVariant([
            'stock_status' => 'out_of_stock',
        ]);

        $this->postJson(
            '/api/orders',
            $this->checkoutPayload(
                $variant,
                'mobile_money'
            )
        )->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertNoOrderCreated();
    }


    /*
    |--------------------------------------------------------------------------
    | Final checkout validation
    |--------------------------------------------------------------------------
    */

    public function test_inactive_parent_product_cannot_be_ordered(): void
    {
        config(['services.payment_gateway' => 'marzpay']);

        $variant = $this->createTestVariant();

        $variant->product()->update([
            'is_active' => false,
        ]);

        $this->postJson(
            '/api/orders',
            $this->checkoutPayload($variant)
        )->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertNoOrderCreated();
    }

    public static function invalidPriceCases(): array
    {
        return [
            'null price' => [null],
            'zero price' => [0],
            'negative price' => [-1000],
        ];
    }

    #[DataProvider('invalidPriceCases')]
    public function test_invalid_product_price_is_rejected(
        int|float|null $price
    ): void {
        config(['services.payment_gateway' => 'marzpay']);

        $variant = $this->createTestVariant([
            'price' => $price,
        ]);

        $this->postJson(
            '/api/orders',
            $this->checkoutPayload(
                $variant,
                'cash_on_delivery'
            )
        )->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertNoOrderCreated();
    }

    public function test_quantity_exceeding_database_limit_is_rejected(): void
    {
        config(['services.payment_gateway' => 'marzpay']);

        $variant = $this->createTestVariant();

        $this->postJson(
            '/api/orders',
            $this->checkoutPayload(
                $variant,
                'cash_on_delivery',
                4294967296
            )
        )->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.quantity');

        $this->assertNoOrderCreated();
    }

    public function test_individual_item_subtotal_overflow_is_rejected(): void
    {
        config(['services.payment_gateway' => 'marzpay']);

        $variant = $this->createTestVariant([
            'price' => 5000000000,
        ]);

        $this->postJson(
            '/api/orders',
            $this->checkoutPayload(
                $variant,
                'cash_on_delivery',
                2
            )
        )->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertNoOrderCreated();
    }

    public function test_combined_order_total_overflow_is_rejected(): void
    {
        config(['services.payment_gateway' => 'marzpay']);

        $first = $this->createTestVariant([
            'price' => 6000000000,
        ]);

        $second = $this->createTestVariant([
            'price' => 4000000000,
        ]);

        $payload = $this->checkoutPayload(
            $first,
            'cash_on_delivery'
        );

        $payload['items'][] = [
            'variant_id' => $second->id,
            'quantity' => 1,
        ];

        $this->postJson(
            '/api/orders',
            $payload
        )->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertNoOrderCreated();
    }

    public static function gatewayAmountCases(): array
    {
        return [
            'marzpay below minimum' => [
                'marzpay', 'mobile_money', 499, false,
            ],
            'marzpay minimum boundary' => [
                'marzpay', 'mobile_money', 500, true,
            ],
            'marzpay maximum boundary' => [
                'marzpay', 'mobile_money', 10000000, true,
            ],
            'marzpay above maximum' => [
                'marzpay', 'mobile_money', 10000001, false,
            ],
            'marzpay fractional amount' => [
                'marzpay', 'mobile_money', 150000.50, false,
            ],
            'marzpay legacy MTN below minimum' => [
                'marzpay', 'mtn_mobile_money', 499, false,
            ],
            'marzpay legacy Airtel above maximum' => [
                'marzpay', 'airtel_money', 10000001, false,
            ],
            'COD below marzpay minimum' => [
                'marzpay', 'cash_on_delivery', 499, true,
            ],
            'COD above marzpay maximum' => [
                'marzpay', 'cash_on_delivery', 10000001, true,
            ],
            'COD fractional amount' => [
                'marzpay', 'cash_on_delivery', 150000.50, true,
            ],
            'Pesapal unaffected by marzpay maximum' => [
                'pesapal', 'mtn_mobile_money', 10000001, true,
            ],
            'Pesapal unaffected by marzpay fractional restriction' => [
                'pesapal', 'card', 150000.50, true,
            ],
        ];
    }

    #[DataProvider('gatewayAmountCases')]
    public function test_gateway_specific_order_amount_validation(
        string $gateway,
        string $method,
        int|float $price,
        bool $allowed
    ): void {
        config(['services.payment_gateway' => $gateway]);

        $variant = $this->createTestVariant([
            'price' => $price,
        ]);

        $response = $this->postJson(
            '/api/orders',
            $this->checkoutPayload($variant, $method)
        );

        if (! $allowed) {
            $response->assertUnprocessable()
                ->assertJsonValidationErrors('payment_method');

            $this->assertNoOrderCreated();

            return;
        }

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment_method', $method)
            ->assertJsonPath('data.payment_status', 'pending');

        $order = Order::query()->firstOrFail();

        $this->assertEquals($price, $order->subtotal);
        $this->assertEquals($price, $order->total);
        $this->assertEquals(0, $order->delivery_fee);

        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_variant_id' => $variant->id,
            'quantity' => 1,
            'unit_price' => $price,
            'subtotal' => $price,
        ]);

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('payments', 0);

        Http::assertNothingSent();
    }

    public static function phoneNumberCases(): array
    {
        return [
            'local mobile number' => [
                '0770123456', '256770123456',
            ],
            'international with plus' => [
                '+256770123456', '256770123456',
            ],
            'international without plus' => [
                '256770123456', '256770123456',
            ],
            'bare mobile number' => [
                '770123456', '256770123456',
            ],
            'spaces' => [
                '0770 123 456', '256770123456',
            ],
            'hyphens' => [
                '0770-123-456', '256770123456',
            ],
            'parentheses' => [
                '(0770) 123 456', '256770123456',
            ],
            'local fixed line' => [
                '0414123456', '256414123456',
            ],
            'international fixed line' => [
                '+256414123456', '256414123456',
            ],
            'too short' => [
                '12345', null,
            ],
            'too long' => [
                '0770123456789', null,
            ],
            'alphabetic characters' => [
                'abcdefgh', null,
            ],
            'letters mixed with valid digits' => [
                '0770abc123456', null,
            ],
            'foreign country code' => [
                '+254712345678', null,
            ],
            'invalid international prefix' => [
                '256070123456', null,
            ],
            'multiple plus signs' => [
                '++256770123456', null,
            ],
            'punctuation only' => [
                '---', null,
            ],
        ];
    }

    #[DataProvider('phoneNumberCases')]
    public function test_customer_phone_number_validation(
        string $phone,
        ?string $expected
    ): void {
        config(['services.payment_gateway' => 'marzpay']);

        $variant = $this->createTestVariant();

        $payload = $this->checkoutPayload(
            $variant,
            'cash_on_delivery'
        );

        $payload['phone'] = $phone;

        $response = $this->postJson(
            '/api/orders',
            $payload
        );

        if ($expected === null) {
            $response->assertUnprocessable()
                ->assertJsonValidationErrors('phone');

            $this->assertNoOrderCreated();

            return;
        }

        $response->assertCreated()
            ->assertJsonPath('data.phone', $expected);

        $this->assertDatabaseHas('orders', [
            'phone' => $expected,
            'payment_status' => 'pending',
            'order_status' => 'pending',
        ]);

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('payments', 0);

        Http::assertNothingSent();
    }

    public function test_decimal_prices_are_calculated_accurately(): void
    {
        config(['services.payment_gateway' => 'marzpay']);

        $first = $this->createTestVariant([
            'price' => 125000.15,
        ]);

        $second = $this->createTestVariant([
            'price' => 75000.35,
        ]);

        $payload = $this->checkoutPayload(
            $first,
            'cash_on_delivery',
            3
        );

        $payload['items'][] = [
            'variant_id' => $second->id,
            'quantity' => 2,
        ];

        $this->postJson(
            '/api/orders',
            $payload
        )->assertCreated();

        $order = Order::query()->firstOrFail();

        $this->assertEquals(525001.15, $order->subtotal);
        $this->assertEquals(525001.15, $order->total);
        $this->assertEquals(0, $order->delivery_fee);

        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_variant_id' => $first->id,
            'quantity' => 3,
            'unit_price' => 125000.15,
            'subtotal' => 375000.45,
        ]);

        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_variant_id' => $second->id,
            'quantity' => 2,
            'unit_price' => 75000.35,
            'subtotal' => 150000.70,
        ]);

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 2);
        $this->assertDatabaseCount('payments', 0);

        Http::assertNothingSent();
    }

    public function test_maximum_database_amount_is_accepted_for_cod(): void
    {
        config(['services.payment_gateway' => 'marzpay']);

        $variant = $this->createTestVariant([
            'price' => '9999999999.99',
        ]);

        $this->postJson(
            '/api/orders',
            $this->checkoutPayload(
                $variant,
                'cash_on_delivery'
            )
        )->assertCreated();

        $order = Order::query()->firstOrFail();

        $this->assertSame(
            '9999999999.99',
            (string) $order->total
        );

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('payments', 0);

        Http::assertNothingSent();
    }

    public function test_marzpay_validates_combined_order_amount(): void
    {
        config(['services.payment_gateway' => 'marzpay']);

        $first = $this->createTestVariant([
            'price' => 6000000,
        ]);

        $second = $this->createTestVariant([
            'price' => 5000000,
        ]);

        $payload = $this->checkoutPayload($first);

        $payload['items'][] = [
            'variant_id' => $second->id,
            'quantity' => 1,
        ];

        $this->postJson(
            '/api/orders',
            $payload
        )->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');

        $this->assertNoOrderCreated();
    }

}
