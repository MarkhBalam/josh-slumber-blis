<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    private const MAX_AMOUNT_MINOR = 999999999999;
    private const MAX_QUANTITY = 4294967295;

    /*
    |--------------------------------------------------------------------------
    | Create Order
    |--------------------------------------------------------------------------
    */

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],

            'delivery_address' => ['required', 'string', 'max:255'],
            'district' => ['nullable', 'string', 'max:255'],
            'delivery_notes' => ['nullable', 'string'],

            'payment_method' => [
                'required',
                'string',
                Rule::in($this->allowedPaymentMethods()),
            ],

            'items' => ['required', 'array', 'min:1'],

            'items.*.variant_id' => [
                'required',
                'integer',
                'exists:product_variants,id',
            ],

            'items.*.quantity' => [
                'required',
                'integer',
                'min:1',
                'max:' . self::MAX_QUANTITY,
            ],
        ]);

        // The raw token is only returned once to the checkout.
        // Never store this raw value in the database.
        $paymentAccessToken = bin2hex(random_bytes(32));

        $order = DB::transaction(function () use (
            $validated,
            $paymentAccessToken
        ) {
            $subtotalMinor = 0;
            $preparedItems = [];

            foreach ($validated['items'] as $item) {
                $variant = ProductVariant::query()
                    ->with('product')
                    ->findOrFail($item['variant_id']);

                if (
                    ! $variant->is_active ||
                    ! $variant->product->is_active ||
                    $variant->stock_status !== 'in_stock'
                ) {
                    throw ValidationException::withMessages([
                        'items' => [
                            "{$variant->product->name} - {$variant->label} is currently unavailable.",
                        ],
                    ]);
                }

                if (
                    $variant->price === null ||
                    ! is_numeric($variant->price) ||
                    (float) $variant->price <= 0
                ) {
                    throw ValidationException::withMessages([
                        'items' => [
                            "{$variant->product->name} - {$variant->label} does not have a valid price.",
                        ],
                    ]);
                }

                $quantity = (int) $item['quantity'];

                $unitPriceMinor = (int) round(
                    (float) $variant->price * 100
                );

                if (
                    $unitPriceMinor <= 0 ||
                    $unitPriceMinor > self::MAX_AMOUNT_MINOR ||
                    $quantity > intdiv(
                        self::MAX_AMOUNT_MINOR,
                        $unitPriceMinor
                    )
                ) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'An order item exceeds the supported monetary limit.',
                        ],
                    ]);
                }

                $lineSubtotalMinor = $unitPriceMinor * $quantity;

                if (
                    $lineSubtotalMinor >
                    self::MAX_AMOUNT_MINOR - $subtotalMinor
                ) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'The order total exceeds the supported monetary limit.',
                        ],
                    ]);
                }

                $subtotalMinor += $lineSubtotalMinor;

                $unitPrice = $unitPriceMinor / 100;
                $lineSubtotal = $lineSubtotalMinor / 100;

                $preparedItems[] = [
                    'product_id' => $variant->product_id,
                    'product_variant_id' => $variant->id,
                    'product_name' => $variant->product->name,
                    'variant_name' => $variant->label,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'subtotal' => $lineSubtotal,
                ];
            }

            if (
                config('services.payment_gateway') === 'marzpay' &&
                $validated['payment_method'] !== 'cash_on_delivery'
            ) {
                if (
                    $subtotalMinor < 50000 ||
                    $subtotalMinor > 1000000000
                ) {
                    throw ValidationException::withMessages([
                        'payment_method' => [
                            'Mobile Money payments must be between UGX 500 and UGX 10,000,000. Please adjust your order or choose Cash on Delivery.',
                        ],
                    ]);
                }

                if ($subtotalMinor % 100 !== 0) {
                    throw ValidationException::withMessages([
                        'payment_method' => [
                            'Mobile Money payments require a whole-number UGX amount. Please choose Cash on Delivery.',
                        ],
                    ]);
                }
            }

            $subtotal = $subtotalMinor / 100;

            // Delivery is currently free within Uganda.
            $deliveryFee = 0;

            $rawPhone = trim($validated['phone']);

            if (
                ! preg_match(
                    '/^\+?[0-9\s()-]+$/D',
                    $rawPhone
                )
            ) {
                throw ValidationException::withMessages([
                    'phone' => [
                        'Please enter a valid Ugandan phone number.',
                    ],
                ]);
            }

            $phone = $this->normalizePhone($rawPhone);

            if (
                ! preg_match(
                    '/^256[1-9][0-9]{8}$/D',
                    $phone
                )
            ) {
                throw ValidationException::withMessages([
                    'phone' => [
                        'Please enter a valid Ugandan phone number.',
                    ],
                ]);
            }

            $order = Order::create([
                'order_number' => $this->generateOrderNumber(),

                'customer_name' => $validated['customer_name'],
                'phone' => $phone,
                'email' => $validated['email'] ?? null,

                'delivery_address' => $validated['delivery_address'],
                'district' => $validated['district'] ?? null,
                'delivery_notes' => $validated['delivery_notes'] ?? null,

                'subtotal' => $subtotal,
                'delivery_fee' => $deliveryFee,
                'total' => $subtotal + $deliveryFee,

                'payment_method' => $validated['payment_method'],
                'payment_status' => 'pending',
                'order_status' => 'pending',

                'payment_access_token_hash' => hash(
                    'sha256',
                    $paymentAccessToken
                ),
            ]);

            $order->items()->createMany($preparedItems);

            return $order->load([
                'items',
                'payments',
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Order created successfully.',
            'data' => $order,

            // Treat this like a password.
            // The frontend must never place it in a URL.
            'payment_access_token' => $paymentAccessToken,
        ], 201);
    }

    /*
    |--------------------------------------------------------------------------
    | Allowed Payment Methods
    |--------------------------------------------------------------------------
    */

    private function allowedPaymentMethods(): array
    {
        return match (config('services.payment_gateway')) {
            'marzpay' => [
                'cash_on_delivery',
                'mobile_money',

                // Retain compatibility with existing payment methods.
                'mtn_mobile_money',
                'airtel_money',
            ],

            'pesapal' => [
                'cash_on_delivery',
                'mtn_mobile_money',
                'airtel_money',
                'card',
            ],

            // Do not accept online payment methods when the
            // configured gateway is unsupported or unavailable.
            default => [
                'cash_on_delivery',
            ],
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Guest Customer Orders — Limited Public Tracking
    |--------------------------------------------------------------------------
    */

    public function customerOrders(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:50'],
        ]);

        $normalizedPhone = $this->normalizePhone($validated['phone']);

        $localPhone = $normalizedPhone;

        if (str_starts_with($normalizedPhone, '256')) {
            $localPhone = '0' . substr($normalizedPhone, 3);
        }

        $internationalPhone = '+' . $normalizedPhone;

        $orders = Order::query()
            ->where(function ($query) use (
                $normalizedPhone,
                $localPhone,
                $internationalPhone
            ) {
                $query
                    ->where('phone', $normalizedPhone)
                    ->orWhere('phone', $localPhone)
                    ->orWhere('phone', $internationalPhone);
            })
            ->with(['items.product.images'])
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'count' => $orders->count(),
            'data' => $orders->map(
                fn (Order $order) => $this->trackingData($order)
            ),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Show One Order — Limited Public Tracking
    |--------------------------------------------------------------------------
    */

    public function show(string $orderNumber): JsonResponse
    {
        $order = Order::query()
            ->where('order_number', $orderNumber)
            ->with(['items.product.images'])
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => $this->trackingData($order),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Explicitly Allowed Public Tracking Fields
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | Authorized Guest Order Confirmation
    |--------------------------------------------------------------------------
    */

    public function confirmationDetails(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_number' => ['required', 'string', 'max:100'],
            'payment_access_token' => [
                'required',
                'string',
                'regex:/^[a-fA-F0-9]{64}$/',
            ],
        ]);

        $order = Order::query()
            ->where('order_number', $validated['order_number'])
            ->first();

        if (
            ! $order ||
            empty($order->payment_access_token_hash) ||
            ! hash_equals(
                $order->payment_access_token_hash,
                hash('sha256', $validated['payment_access_token'])
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Order confirmation details are unavailable.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'order_number' => $order->order_number,
                'payment_method' => $order->payment_method,
                'payment_status' => $order->payment_status,
                'order_status' => $order->order_status,
            ],
        ]);
    }

    private function trackingData(Order $order): array
    {
        return [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'order_status' => $order->order_status,
            'created_at' => $order->created_at,
            'confirmed_at' => $order->confirmed_at,
            'out_for_delivery_at' => $order->out_for_delivery_at,
            'delivered_at' => $order->delivered_at,
            'cancelled_at' => $order->cancelled_at,
            'items' => $order->items->map(function ($item) {
                $product = $item->product;

                return [
                    'id' => $item->id,
                    'product_name' => $item->product_name,
                    'variant_name' => $item->variant_name,
                    'quantity' => $item->quantity,
                    'product' => $product ? [
                        'slug' => $product->slug,
                        'images' => $product->images->map(
                            fn ($image) => [
                                'image_path' => $image->image_path,
                                'is_primary' => $image->is_primary,
                            ]
                        )->values()->all(),
                    ] : null,
                ];
            })->values()->all(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Generate Unique Order Number
    |--------------------------------------------------------------------------
    */

    private function generateOrderNumber(): string
    {
        do {
            $orderNumber =
                'JSB-' .
                now()->format('Ymd') .
                '-' .
                strtoupper(Str::random(6));
        } while (
            Order::where(
                'order_number',
                $orderNumber
            )->exists()
        );

        return $orderNumber;
    }

    /*
    |--------------------------------------------------------------------------
    | Normalize Uganda Phone Number
    |--------------------------------------------------------------------------
    */

    private function normalizePhone(
        string $phone
    ): string {
        $phone = preg_replace(
            '/\D+/',
            '',
            $phone
        );

        // 07XXXXXXXX -> 2567XXXXXXXX
        if (
            strlen($phone) === 10 &&
            str_starts_with($phone, '0')
        ) {
            return '256' . substr($phone, 1);
        }

        // 7XXXXXXXX -> 2567XXXXXXXX
        if (
            strlen($phone) === 9 &&
            str_starts_with($phone, '7')
        ) {
            return '256' . $phone;
        }

        // Already in international format
        if (
            strlen($phone) === 12 &&
            str_starts_with($phone, '256')
        ) {
            return $phone;
        }

        return $phone;
    }
}