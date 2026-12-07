<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentReconciliationAlert;
use App\Services\Payments\MarzPayGateway;
use App\Services\Payments\MarzPayInitializationRejectedException;
use App\Services\Payments\MarzPayVerificationService;
use App\Services\Payments\PaymentGatewayInterface;
use App\Services\Payments\PaymentGatewayResolver;
use App\Services\Payments\PesapalVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PaymentController extends Controller
{
    private const ONLINE_PROVIDERS = [
        'pesapal',
        'marzpay',
    ];

    /*
    |--------------------------------------------------------------------------
    | Initialize Online Payment
    |--------------------------------------------------------------------------
    */

    public function initialize(
        Request $request,
        PaymentGatewayResolver $resolver
    ): JsonResponse {
        $validated = $request->validate([
            'order_number' => [
                'required',
                'string',
                'max:100',
            ],

            'payment_access_token' => [
                'required',
                'string',
                'size:64',
                'regex:/\A[a-fA-F0-9]{64}\z/',
            ],

            'payment_phone_number' => [
                'nullable',
                'string',
                'max:30',
            ],
        ]);

        $order = Order::query()
            ->where('order_number', $validated['order_number'])
            ->first();

        if (
            ! $order ||
            ! $this->authorizedForPayment(
                $order,
                $validated['payment_access_token']
            )
        ) {
            return $this->failure(
                'Invalid payment authorization.',
                403
            );
        }

        if ($order->payment_method === 'cash_on_delivery') {
            return $this->failure(
                'This order uses Cash on Delivery.',
                422
            );
        }

        if ($order->payment_status === 'paid') {
            return $this->failure(
                'This order has already been paid.',
                409
            );
        }

        if ($order->order_status === 'cancelled') {
            return $this->failure(
                'Cancelled orders cannot be paid.',
                422
            );
        }

        if (
            ! in_array(
                $order->payment_method,
                [
                    'mobile_money',
                    'mtn_mobile_money',
                    'airtel_money',
                    'card',
                ],
                true
            )
        ) {
            return $this->failure(
                'Unsupported payment method.',
                422
            );
        }

        $provider = config('services.payment_gateway');

        if (
            ! in_array(
                $provider,
                self::ONLINE_PROVIDERS,
                true
            )
        ) {
            return $this->failure(
                'Payment provider is not supported.',
                503
            );
        }

        try {
            $gateway = $resolver->resolveProvider($provider);
        } catch (Throwable $exception) {
            Log::error('Payment gateway resolution failed.', [
                'order_id' => $order->id,
                'provider' => $provider,
                'exception_type' => get_class($exception),
            ]);

            return $this->failure(
                'Online payments are unavailable.',
                503
            );
        }

        $retryLock = Cache::lock(
            'jsb:payment-initialize:' . $order->id,
            120
        );

        if (! $retryLock->get()) {
            return $this->failure(
                'A payment request is already being processed.',
                409
            );
        }

        try {
            if ($this->hasOpenAlert($order->id)) {
                return $this->failure(
                    'Payment requires manual reconciliation before another attempt.',
                    409
                );
            }

            /*
             * Check previous attempts across all providers.
             * Never assume an old payment failed simply
             * because the active gateway has changed.
             */
            $previousAttempts = Payment::query()
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->get();

            $reusablePayment = null;
            $verifiedFailedIds = [];

            foreach ($previousAttempts as $previous) {
                if ($previous->isDefinitivelyRejected()) {
                    $verifiedFailedIds[] = $previous->id;

                    continue;
                }

                if ($previous->status === 'paid') {
                    return $this->failure(
                        'A previous payment has already succeeded.',
                        409
                    );
                }

                if (
                    ! in_array(
                        $previous->provider,
                        self::ONLINE_PROVIDERS,
                        true
                    ) ||
                    $previous->status === 'refunded' ||
                    empty($previous->provider_transaction_id)
                ) {
                    return $this->failure(
                        'An earlier payment attempt requires reconciliation.',
                        409
                    );
                }

                try {
                    $verification = $this->verifyPayment(
                        $previous
                    );
                } catch (Throwable $exception) {
                    Log::warning(
                        'Previous payment could not be reconciled.',
                        [
                            'order_id' => $order->id,
                            'payment_id' => $previous->id,
                            'provider' => $previous->provider,
                            'exception_type' =>
                                get_class($exception),
                        ]
                    );

                    return $this->failure(
                        'Previous payment status could not be confirmed. Please contact support before retrying.',
                        409
                    );
                }

                if (
                    ($verification['status'] ?? null)
                        === 'pending'
                ) {
                    if (
                        $previous->status !== 'pending' ||
                        $reusablePayment !== null
                    ) {
                        return $this->failure(
                            'Previous payment attempts require reconciliation.',
                            409
                        );
                    }

                    if (
                        $previous->provider === 'pesapal' &&
                        empty($previous->checkout_url)
                    ) {
                        return $this->failure(
                            'The previous checkout session is unavailable.',
                            409
                        );
                    }

                    $reusablePayment = $previous;

                    continue;
                }

                if (
                    ($verification['status'] ?? null)
                        !== 'failed'
                ) {
                    return $this->failure(
                        'A previous payment is paid or requires reconciliation.',
                        409
                    );
                }

                $verifiedFailedIds[] = $previous->id;
            }

            if ($reusablePayment) {
                if ($this->hasOpenAlert($order->id)) {
                    return $this->failure(
                        'Payment requires manual reconciliation.',
                        409
                    );
                }

                $reusablePayment->refresh();
                $order->refresh();

                if (
                    $reusablePayment->status !== 'pending' ||
                    $order->payment_status === 'paid' ||
                    $order->order_status === 'cancelled'
                ) {
                    return $this->failure(
                        'The payment or order status has changed. Please check the payment status.',
                        409
                    );
                }

                return $this->initializationResponse(
                    $reusablePayment,
                    true
                );
            }

            /*
             * Unified Mobile Money currently belongs
             * to the MarzPay collection flow.
             *
             * Existing attempts have already been checked
             * before reaching this restriction.
             */
            if (
                $provider !== 'marzpay' &&
                $order->payment_method === 'mobile_money'
            ) {
                return $this->failure(
                    'Mobile Money is currently unavailable for this order. Please contact support.',
                    422
                );
            }

            /*
             * Validate MarzPay-specific requirements
             * before reserving a new payment attempt.
             */
            $paymentPhone = null;

            if ($provider === 'marzpay') {
                if (
                    ! in_array(
                        $order->payment_method,
                        [
                            'mobile_money',
                            'mtn_mobile_money',
                            'airtel_money',
                        ],
                        true
                    )
                ) {
                    return $this->failure(
                        'Card payments are currently unavailable. Please use Mobile Money.',
                        422
                    );
                }

                if (! $gateway instanceof MarzPayGateway) {
                    return $this->failure(
                        'Mobile Money gateway is unavailable.',
                        503
                    );
                }

                try {
                    $paymentPhone = $gateway->normalizePhone(
                        $validated['payment_phone_number']
                            ?? $order->phone
                    );
                } catch (Throwable $exception) {
                    return $this->failure(
                        'Please provide a valid Uganda Mobile Money number.',
                        422
                    );
                }

                $amount = (float) $order->total;

                if (
                    ! is_finite($amount) ||
                    $amount < 500 ||
                    $amount > 10000000 ||
                    floor($amount) !== $amount
                ) {
                    return $this->failure(
                        'Mobile Money payments must be whole UGX amounts between UGX 500 and UGX 10,000,000.',
                        422
                    );
                }
            }

            return $this->reserveAndInitializePayment(
                $order,
                $gateway,
                $provider,
                $paymentPhone,
                $verifiedFailedIds
            );
        } finally {
            $retryLock->release();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Reserve and Initialize Payment
    |--------------------------------------------------------------------------
    */

    private function reserveAndInitializePayment(
        Order $order,
        PaymentGatewayInterface $gateway,
        string $provider,
        ?string $paymentPhone,
        array $verifiedFailedIds
    ): JsonResponse {
        /*
         * Reserve the payment under a database lock.
         * Commit before contacting the payment provider.
         */
        $reservation = DB::transaction(function () use (
            $order,
            $provider,
            $paymentPhone,
            $verifiedFailedIds
        ) {
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                $lockedOrder->payment_status !== 'pending' ||
                $lockedOrder->order_status === 'cancelled' ||
                $lockedOrder->payment_method
                    !== $order->payment_method ||
                (string) $lockedOrder->total
                    !== (string) $order->total
            ) {
                return ['state' => 'blocked'];
            }

            if ($this->hasOpenAlert($lockedOrder->id)) {
                return ['state' => 'reconciliation_required'];
            }

            /*
             * Recheck every payment while holding the
             * order lock. This protects against another
             * request creating a payment after our
             * initial reconciliation checks.
             */
            $existingPayments = Payment::query()
                ->where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->get();

            foreach ($existingPayments as $existing) {
                if (
                    $existing->status !== 'failed' ||
                    ! in_array(
                        $existing->id,
                        $verifiedFailedIds,
                        true
                    ) ||
                    (
                        ! $existing->isDefinitivelyRejected() &&
                        (
                            empty($existing->provider_transaction_id) ||
                            $existing->initialization_rejection_code !== null
                        )
                    )
                ) {
                    return ['state' => 'unresolved'];
                }
            }

            $reference = $provider === 'marzpay'
                ? (string) Str::uuid()
                : 'JSB-' . Str::uuid();

            $payment = Payment::create([
                'order_id' => $lockedOrder->id,

                // Unified Mobile Money remains generic
                // until MarzPay identifies the network.
                'method' => $lockedOrder->payment_method,

                'payment_phone_number' => $paymentPhone,

                'amount' => $lockedOrder->total,

                'transaction_reference' => $reference,

                'status' => 'pending',

                'provider' => $provider,

                'currency' => $provider === 'marzpay'
                    ? 'UGX'
                    : config(
                        'services.payments.currency',
                        'UGX'
                    ),
            ]);

            return [
                'state' => 'new',
                'payment_id' => $payment->id,
                'transaction_reference' => $reference,
            ];
        }, 3);

        if ($reservation['state'] === 'blocked') {
            return $this->failure(
                'This order cannot accept payment.',
                409
            );
        }

        if (
            $reservation['state']
                === 'reconciliation_required'
        ) {
            return $this->failure(
                'Payment requires manual reconciliation.',
                409
            );
        }

        if ($reservation['state'] === 'unresolved') {
            return $this->failure(
                'A previous payment attempt requires verification before continuing.',
                409
            );
        }

        try {
            /*
             * MarzPay uses a direct phone prompt.
             * Pesapal retains its hosted checkout flow.
             */
            if ($gateway instanceof MarzPayGateway) {
                $result = $gateway->initialize(
                    $order,
                    $reservation['transaction_reference'],
                    $paymentPhone
                );
            } else {
                $result = $gateway->initialize(
                    $order,
                    $reservation['transaction_reference']
                );
            }

            $referenceConflict =
                $provider === 'marzpay' &&
                $gateway instanceof MarzPayGateway &&
                ($result['initialization_conflict'] ?? null)
                    === 'initialization_reference_mismatch' &&
                array_key_exists(
                    'provider_transaction_id',
                    $result
                ) &&
                $result['provider_transaction_id'] === null;

            if (
                ($result['provider'] ?? null) !== $provider ||
                ($result['transaction_reference'] ?? null)
                    !== $reservation['transaction_reference'] ||
                (
                    empty($result['provider_transaction_id']) &&
                    ! $referenceConflict
                )
            ) {
                throw new RuntimeException(
                    'Invalid gateway initialization result.'
                );
            }

            if (
                $provider === 'pesapal' &&
                empty($result['checkout_url'])
            ) {
                throw new RuntimeException(
                    'Pesapal checkout URL is missing.'
                );
            }

            $payment = DB::transaction(function () use (
                $order,
                $reservation,
                $result,
                $provider,
                $gateway,
                $referenceConflict
            ) {
                $lockedOrder = Order::query()
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $payment = Payment::query()
                    ->whereKey($reservation['payment_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    $payment->order_id !== $lockedOrder->id ||
                    $payment->provider !== $provider ||
                    $payment->transaction_reference
                        !== $reservation['transaction_reference'] ||
                    (
                        ! $referenceConflict &&
                        ! empty($payment->provider_transaction_id) &&
                        $payment->provider_transaction_id
                            !== $result['provider_transaction_id']
                    )
                ) {
                    throw new RuntimeException(
                        'Reserved payment details changed.'
                    );
                }

                /*
                 * Never associate an untrusted provider
                 * UUID with the reserved payment.
                 *
                 * Preserve any identity independently
                 * established by an earlier webhook.
                 */
                if ($referenceConflict) {
                    $this->recordInitializationConflict(
                        $payment,
                        'initialization_reference_mismatch'
                    );

                    return $payment;
                }

                /*
                 * Store the provider transaction UUID
                 * before handling network conflicts.
                 *
                 * Do not overwrite payment status or
                 * verification timestamps established
                 * by an independently verified webhook.
                 */
                $uuidAlreadyAssigned = Payment::query()
                    ->where(
                        'provider_transaction_id',
                        $result['provider_transaction_id']
                    )
                    ->where('id', '!=', $payment->id)
                    ->exists();

                if ($uuidAlreadyAssigned) {
                    $this->recordInitializationConflict(
                        $payment,
                        'provider_transaction_id_already_assigned'
                    );

                    return $payment;
                }

                $payment->update([
                    'provider_transaction_id' =>
                        $result['provider_transaction_id'],

                    'checkout_url' =>
                        $result['checkout_url'] ?? null,
                ]);

                if ($provider === 'marzpay') {
                    $initializationConflict =
                        $result['initialization_conflict'] ?? null;

                    if ($initializationConflict !== null) {
                        $this->recordInitializationConflict(
                            $payment,
                            $initializationConflict
                        );

                        return $payment;
                    }

                    $detectedNetwork =
                        $result['payment_method'] ?? null;

                    /*
                     * Check compatibility against both
                     * the order and the locked payment.
                     *
                     * The payment may already contain
                     * a network established by a webhook.
                     */
                    $networkMatches =
                        $gateway instanceof MarzPayGateway &&
                        ($result['network_matches'] ?? false)
                            === true &&
                        $gateway->networkMatches(
                            (string) $lockedOrder->payment_method,
                            $detectedNetwork
                        ) &&
                        $gateway->networkMatches(
                            (string) $payment->method,
                            $detectedNetwork
                        );

                    if (! $networkMatches) {
                        $alert =
                            PaymentReconciliationAlert::query()
                                ->firstOrCreate(
                                    [
                                        'payment_id' => $payment->id,
                                        'reported_status' => 'pending',
                                        'reason' => 'payment_method_mismatch',
                                    ],
                                    [
                                        'order_id' => $payment->order_id,
                                        'provider' => 'marzpay',
                                        'provider_transaction_id' =>
                                            $payment->provider_transaction_id,
                                        'status' => 'open',
                                    ]
                                );

                        /*
                         * A repeated conflict must not
                         * remain hidden by an old
                         * resolved reconciliation alert.
                         */
                        if ($alert->status !== 'open') {
                            $alert->update([
                                'status' => 'open',
                                'resolved_at' => null,
                                'provider_transaction_id' =>
                                    $payment->provider_transaction_id,
                            ]);
                        }
                    } elseif (
                        $payment->method === 'mobile_money'
                    ) {
                        /*
                         * Record the actual detected
                         * network on the payment only.
                         *
                         * Keep the order payment method
                         * as unified Mobile Money.
                         */
                        $payment->update([
                            'method' => $detectedNetwork,
                        ]);
                    }
                }

                return $payment;
            }, 3);

            if ($this->hasOpenAlert($order->id)) {
                return $this->failure(
                    'Payment requires reconciliation. Do not approve an unexpected payment prompt or initiate another payment.',
                    409
                );
            }

            return $this->initializationResponse(
                $payment,
                false
            );
        } catch (MarzPayInitializationRejectedException $exception) {
            $payment = DB::transaction(function () use (
                $order,
                $reservation,
                $provider,
                $exception
            ) {
                $lockedOrder = Order::query()
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $payment = Payment::query()
                    ->whereKey($reservation['payment_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    $provider !== 'marzpay' ||
                    $payment->provider !== 'marzpay' ||
                    $payment->order_id !== $lockedOrder->id ||
                    $payment->transaction_reference
                        !== $reservation['transaction_reference'] ||
                    $payment->status !== 'pending' ||
                    $payment->provider_transaction_id !== null ||
                    $payment->paid_at !== null ||
                    $payment->verified_at !== null ||
                    $payment->initialization_rejection_code !== null ||
                    $lockedOrder->payment_status !== 'pending' ||
                    $lockedOrder->order_status !== 'pending' ||
                    $this->hasOpenAlert($lockedOrder->id) ||
                    ! in_array(
                        $exception->rejectionCode,
                        Payment::SAFE_INITIALIZATION_REJECTION_CODES,
                        true
                    )
                ) {
                    return null;
                }

                $payment->update([
                    'status' => 'failed',
                    'initialization_rejection_code' =>
                        $exception->rejectionCode,
                ]);

                return $payment;
            }, 3);

            if ($payment === null) {
                return $this->failure(
                    'Payment requires reconciliation before retrying.',
                    409
                );
            }

            Log::warning('MarzPay initialization rejected.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'rejection_code' => $exception->rejectionCode,
            ]);

            return $this->initializationResponse(
                $payment,
                false
            );
        } catch (Throwable $exception) {
            Log::error('Payment initialization failed.', [
                'order_id' => $order->id,
                'payment_id' => $reservation['payment_id'],
                'provider' => $provider,
                'exception_type' => get_class($exception),
            ]);

            /*
             * Never automatically retry an uncertain
             * collection request. The provider may have
             * accepted it before the connection failed.
             */
            return $this->failure(
                'Payment initialization could not be confirmed. Please contact support before retrying.',
                503
            );
        }
    }

    public function cancelOrder(
        Request $request
    ): JsonResponse {
        $validated = $request->validate([
            'order_number' => [
                'required',
                'string',
                'max:100',
            ],
            'payment_access_token' => [
                'required',
                'string',
                'size:64',
                'regex:/\A[a-fA-F0-9]{64}\z/',
            ],
        ]);

        $order = Order::query()
            ->where('order_number', $validated['order_number'])
            ->first();

        if (
            ! $order ||
            ! $this->authorizedForPayment(
                $order,
                $validated['payment_access_token']
            )
        ) {
            return $this->failure(
                'Invalid payment authorization.',
                403
            );
        }

        if ($order->payment_method !== 'mobile_money') {
            return $this->failure(
                'This order is not eligible for online cancellation.',
                422
            );
        }

        // Share the same lock used by payment initialization.
        $lock = Cache::lock(
            'jsb:payment-initialize:' . $order->id,
            120
        );

        if (! $lock->get()) {
            return $this->failure(
                'A payment request is already being processed.',
                409
            );
        }

        try {
            $order->refresh();

            if (
                ! in_array(
                    $order->order_status,
                    ['pending', 'cancelled'],
                    true
                ) ||
                $order->payment_status !== 'pending' ||
                $this->hasOpenAlert($order->id)
            ) {
                return $this->failure(
                    'This order cannot be safely cancelled.',
                    409
                );
            }

            $previousAttempts = Payment::query()
                ->where('order_id', $order->id)
                ->orderBy('id')
                ->get();

            $verifiedFailedIds = [];

            foreach ($previousAttempts as $payment) {
                if ($payment->isDefinitivelyRejected()) {
                    $verifiedFailedIds[] = $payment->id;

                    continue;
                }

                if (
                    $payment->status !== 'failed' ||
                    $payment->provider !== 'marzpay' ||
                    empty($payment->provider_transaction_id)
                ) {
                    return $this->failure(
                        'An outstanding payment must be resolved before cancellation.',
                        409
                    );
                }

                try {
                    $verification = $this->verifyPayment(
                        $payment
                    );
                } catch (Throwable $exception) {
                    Log::warning(
                        'Cancellation payment verification failed.',
                        [
                            'order_id' => $order->id,
                            'payment_id' => $payment->id,
                            'exception_type' =>
                                get_class($exception),
                        ]
                    );

                    return $this->failure(
                        'Previous payment status could not be confirmed.',
                        409
                    );
                }

                if (
                    ($verification['status'] ?? null)
                        !== 'failed'
                ) {
                    return $this->failure(
                        'A previous payment requires reconciliation.',
                        409
                    );
                }

                $verifiedFailedIds[] = $payment->id;
            }

            $cancelled = DB::transaction(function () use (
                $order,
                $validated,
                $verifiedFailedIds
            ) {
                $lockedOrder = Order::query()
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (
                    ! $this->authorizedForPayment(
                        $lockedOrder,
                        $validated['payment_access_token']
                    ) ||
                    $lockedOrder->payment_method !== 'mobile_money' ||
                    $lockedOrder->payment_status !== 'pending' ||
                    ! in_array(
                        $lockedOrder->order_status,
                        ['pending', 'cancelled'],
                        true
                    ) ||
                    $this->hasOpenAlert($lockedOrder->id)
                ) {
                    return false;
                }

                $payments = Payment::query()
                    ->where('order_id', $lockedOrder->id)
                    ->lockForUpdate()
                    ->get();

                foreach ($payments as $payment) {
                    if (
                        $payment->status !== 'failed' ||
                        $payment->provider !== 'marzpay' ||
                        ! in_array(
                            $payment->id,
                            $verifiedFailedIds,
                            true
                        ) ||
                        (
                            ! $payment->isDefinitivelyRejected() &&
                            (
                                empty($payment->provider_transaction_id) ||
                                $payment->initialization_rejection_code !== null
                            )
                        )
                    ) {
                        return false;
                    }
                }

                if ($lockedOrder->order_status !== 'cancelled') {
                    $lockedOrder->update([
                        'order_status' => 'cancelled',
                        'cancelled_at' => now(),
                    ]);
                }

                return true;
            }, 3);

            if (! $cancelled) {
                return $this->failure(
                    'The order or payment status has changed. Please verify again.',
                    409
                );
            }

            return response()->json([
                'success' => true,
                'message' => 'Order cancelled successfully.',
                'data' => [
                    'order_number' => $order->order_number,
                    'order_status' => 'cancelled',
                ],
            ]);
        } finally {
            $lock->release();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Verify Online Payment
    |--------------------------------------------------------------------------
    */

    public function verify(
        Request $request
    ): JsonResponse {
        $validated = $request->validate([
            'order_number' => [
                'required',
                'string',
                'max:100',
            ],

            'payment_access_token' => [
                'required',
                'string',
                'size:64',
                'regex:/\A[a-fA-F0-9]{64}\z/',
            ],
        ]);

        $order = Order::query()
            ->where('order_number', $validated['order_number'])
            ->first();

        if (
            ! $order ||
            ! $this->authorizedForPayment(
                $order,
                $validated['payment_access_token']
            )
        ) {
            return $this->failure(
                'Invalid payment authorization.',
                403
            );
        }

        /*
         * Do not skip the latest payment attempt
         * simply because its provider UUID is missing.
         */
        $payment = Payment::query()
            ->where('order_id', $order->id)
            ->whereIn('provider', self::ONLINE_PROVIDERS)
            ->orderByDesc('id')
            ->first();

        if (! $payment) {
            return $this->failure(
                'No initialized online payment found.',
                404
            );
        }

        if ($payment->isDefinitivelyRejected()) {
            if (
                $this->hasOpenAlert($order->id) ||
                $order->payment_status !== 'pending'
            ) {
                return $this->failure(
                    'Payment requires manual reconciliation.',
                    409
                );
            }

            return response()->json([
                'success' => true,
                'message' => 'Payment initialization was rejected.',
                'data' => [
                    'provider' => 'marzpay',
                    'order_number' => $order->order_number,
                    'transaction_reference' =>
                        $payment->transaction_reference,
                    'provider_transaction_id' => null,
                    'status' => 'failed',
                    'payment_status' => $order->payment_status,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                    'paid_at' => null,
                    'verified_at' => null,
                ],
            ]);
        }

        if (empty($payment->provider_transaction_id)) {
            return $this->failure(
                'Payment initialization has not yet been confirmed.',
                409
            );
        }

        try {
            $result = $this->verifyPayment($payment);
        } catch (Throwable $exception) {
            Log::warning('Payment verification unsuccessful.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'provider' => $payment->provider,
                'exception_type' => get_class($exception),
            ]);

            if ($this->hasOpenAlert($order->id)) {
                return $this->failure(
                    'Payment requires manual reconciliation.',
                    409
                );
            }

            return $this->failure(
                'Payment could not be verified. Please try again later.',
                503
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment status checked.',
            'data' => $result,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Provider-Specific Verification
    |--------------------------------------------------------------------------
    */

    private function verifyPayment(
        Payment $payment
    ): array {
        return match ($payment->provider) {
            'pesapal' => app(
                PesapalVerificationService::class
            )->verify($payment),

            'marzpay' => app(
                MarzPayVerificationService::class
            )->verify($payment),

            default => throw new RuntimeException(
                'Unsupported payment provider.'
            ),
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Provider Webhooks
    |--------------------------------------------------------------------------
    */

    public function webhook(
        Request $request,
        string $provider
    ): JsonResponse {
        /*
         * Preserve the existing Pesapal IPN endpoint.
         *
         * MarzPay signed webhooks are handled separately
         * by MarzPayWebhookController.
         */
        if ($provider !== 'pesapal') {
            return $this->failure(
                'Unsupported payment provider.',
                404
            );
        }

        $trackingId = $request->input('OrderTrackingId');

        $merchantReference = $request->input(
            'OrderMerchantReference'
        );

        if (
            ! is_string($trackingId) ||
            ! preg_match(
                '/\A[0-9a-fA-F-]{36}\z/',
                $trackingId
            ) ||
            ! is_string($merchantReference) ||
            $merchantReference === ''
        ) {
            return $this->failure(
                'Invalid Pesapal notification.',
                400
            );
        }

        $payment = Payment::query()
            ->where('provider', 'pesapal')
            ->where('provider_transaction_id', $trackingId)
            ->where(
                'transaction_reference',
                $merchantReference
            )
            ->first();

        if (! $payment) {
            return $this->failure(
                'Payment transaction not found.',
                404
            );
        }

        try {
            $this->verifyPayment($payment);
        } catch (Throwable $exception) {
            Log::warning('Pesapal IPN verification failed.', [
                'payment_id' => $payment->id,
                'exception_type' => get_class($exception),
            ]);

            return $this->failure(
                'Payment verification failed.',
                503
            );
        }

        return response()->json([
            'orderNotificationType' =>
                $request->input(
                    'OrderNotificationType',
                    'IPNCHANGE'
                ),

            'orderTrackingId' => $trackingId,

            'orderMerchantReference' => $merchantReference,

            'status' => 200,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Initialization Response
    |--------------------------------------------------------------------------
    */

    private function initializationResponse(
        Payment $payment,
        bool $existing
    ): JsonResponse {
        $isMarzPay = $payment->provider === 'marzpay';

        if ($isMarzPay) {
            $message = match ($payment->status) {
                'paid' =>
                    'Mobile Money payment confirmed.',

                'failed' =>
                    'The Mobile Money payment was unsuccessful.',

                default => $existing
                    ? 'An existing Mobile Money payment is awaiting confirmation.'
                    : 'Mobile Money payment initiated. Check your phone for the payment prompt.',
            };
        } else {
            $message = $existing
                ? 'Existing checkout session retrieved.'
                : 'Payment checkout initialized.';
        }

        return response()->json([
            'success' => true,

            'message' => $message,

            'data' => [
                'provider' => $payment->provider,

                'checkout_url' => $payment->checkout_url,

                'transaction_reference' =>
                    $payment->transaction_reference,

                'status' => $payment->status,

                'requires_redirect' => ! $isMarzPay,

                'existing_payment' => $existing,
            ],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Reconciliation Protection
    |--------------------------------------------------------------------------
    */

    private function recordInitializationConflict(
        Payment $payment,
        string $reason
    ): void {
        $alert = PaymentReconciliationAlert::query()
            ->firstOrCreate(
                [
                    'payment_id' => $payment->id,
                    'reported_status' => 'pending',
                    'reason' => $reason,
                ],
                [
                    'order_id' => $payment->order_id,
                    'provider' => $payment->provider,
                    'provider_transaction_id' =>
                        $payment->provider_transaction_id,
                    'status' => 'open',
                ]
            );

        $alert->update([
            'status' => 'open',
            'resolved_at' => null,
            'provider_transaction_id' =>
                $payment->provider_transaction_id,
        ]);
    }

    private function hasOpenAlert(
        int $orderId
    ): bool {
        return PaymentReconciliationAlert::query()
            ->where('order_id', $orderId)
            ->where('status', 'open')
            ->exists();
    }

    /*
    |--------------------------------------------------------------------------
    | Guest Payment Authorization
    |--------------------------------------------------------------------------
    */

    private function authorizedForPayment(
        Order $order,
        string $token
    ): bool {
        if (empty($order->payment_access_token_hash)) {
            return false;
        }

        return hash_equals(
            $order->payment_access_token_hash,
            hash('sha256', $token)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Standard Error Response
    |--------------------------------------------------------------------------
    */

    private function failure(
        string $message,
        int $status
    ): JsonResponse {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status);
    }
}