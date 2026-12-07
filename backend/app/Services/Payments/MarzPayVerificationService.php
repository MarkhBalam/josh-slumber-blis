<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentReconciliationAlert;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MarzPayVerificationService
{
    public function __construct(
        private readonly MarzPayGateway $gateway
    ) {
    }

    /**
     * Independently verify a MarzPay payment.
     *
     * An authenticated webhook may supply a transaction
     * UUID when the original initialization response
     * was not successfully received.
     */
    public function verify(
        Payment $payment,
        ?string $webhookTransactionUuid = null
    ): array {
        if ($payment->provider !== 'marzpay') {
            throw new RuntimeException(
                'Invalid payment provider.'
            );
        }

        $storedUuid = $payment->provider_transaction_id;

        /*
         * Validate any UUID supplied by the webhook.
         */
        if (
            $webhookTransactionUuid !== null &&
            ! $this->isValidUuid($webhookTransactionUuid)
        ) {
            throw new RuntimeException(
                'Invalid webhook transaction UUID.'
            );
        }

        /*
         * Never replace an existing provider UUID
         * with a different webhook UUID.
         */
        if (
            ! empty($storedUuid) &&
            $webhookTransactionUuid !== null &&
            $storedUuid !== $webhookTransactionUuid
        ) {
            DB::transaction(function () use (
                $payment,
                $webhookTransactionUuid
            ) {
                $order = Order::query()
                    ->lockForUpdate()
                    ->findOrFail($payment->order_id);

                $lockedPayment = Payment::query()
                    ->lockForUpdate()
                    ->findOrFail($payment->id);

                if (
                    $lockedPayment->order_id !== $order->id ||
                    $lockedPayment->provider !== 'marzpay' ||
                    $lockedPayment->transaction_reference
                        !== $payment->transaction_reference
                ) {
                    throw new RuntimeException(
                        'Payment details changed during verification.'
                    );
                }

                if (
                    ! empty($lockedPayment->provider_transaction_id) &&
                    $lockedPayment->provider_transaction_id
                        !== $webhookTransactionUuid
                ) {
                    $alert = PaymentReconciliationAlert::query()
                        ->firstOrCreate(
                            [
                                'payment_id' => $lockedPayment->id,
                                'reported_status' => 'unknown',
                                'reason' => 'webhook_transaction_uuid_conflict',
                            ],
                            [
                                'order_id' => $order->id,
                                'provider' => 'marzpay',
                                'provider_transaction_id' =>
                                    $lockedPayment->provider_transaction_id,
                                'status' => 'open',
                            ]
                        );

                    if ($alert->status !== 'open') {
                        $alert->update([
                            'status' => 'open',
                            'resolved_at' => null,
                        ]);
                    }
                }
            }, 3);

            throw new RuntimeException(
                'Webhook transaction UUID does not match.'
            );
        }

        $transactionUuid = ! empty($storedUuid)
            ? $storedUuid
            : $webhookTransactionUuid;

        if (
            ! is_string($transactionUuid) ||
            ! $this->isValidUuid($transactionUuid)
        ) {
            throw new RuntimeException(
                'MarzPay transaction UUID is missing or invalid.'
            );
        }

        /*
         * Independently contact MarzPay before acquiring
         * database locks.
         */
        $verified = $this->gateway->verify(
            $transactionUuid
        );

        $result = DB::transaction(function () use (
            $payment,
            $verified,
            $transactionUuid
        ) {
            /*
             * Always lock the order first, followed
             * by the payment.
             */
            $order = Order::query()
                ->lockForUpdate()
                ->findOrFail($payment->order_id);

            $lockedPayment = Payment::query()
                ->lockForUpdate()
                ->findOrFail($payment->id);

            if (
                $lockedPayment->order_id !== $order->id ||
                $lockedPayment->provider !== 'marzpay' ||
                $lockedPayment->transaction_reference
                    !== $payment->transaction_reference
            ) {
                throw new RuntimeException(
                    'Payment details changed during verification.'
                );
            }

            $reportedStatus = $verified['status'] ?? 'unknown';

            /*
             * Another request may have stored the UUID
             * while the API verification was in progress.
             */
            if (
                ! empty($lockedPayment->provider_transaction_id) &&
                $lockedPayment->provider_transaction_id
                    !== $transactionUuid
            ) {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'provider_transaction_id_conflict'
                );
            }

            /*
             * Validate the provider.
             */
            if (($verified['provider'] ?? null) !== 'marzpay') {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'provider_mismatch'
                );
            }

            /*
             * Validate the independently verified UUID.
             */
            if (
                ($verified['provider_transaction_id'] ?? null)
                    !== $transactionUuid
            ) {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'provider_transaction_id_mismatch'
                );
            }

            /*
             * Validate our internal merchant reference.
             */
            if (
                ($verified['transaction_reference'] ?? null)
                    !== $lockedPayment->transaction_reference
            ) {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'transaction_reference_mismatch'
                );
            }

            /*
             * Validate currency.
             */
            if (
                ($verified['currency'] ?? null) !== 'UGX' ||
                $lockedPayment->currency !== 'UGX'
            ) {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'currency_mismatch'
                );
            }

            /*
             * Validate the amount against both the
             * payment record and the order total.
             */
            $verifiedAmount = $this->normalizeAmount(
                $verified['amount'] ?? null
            );

            $paymentAmount = $this->normalizeAmount(
                $lockedPayment->amount
            );

            $orderAmount = $this->normalizeAmount(
                $order->total
            );

            if (
                $verifiedAmount === null ||
                $paymentAmount === null ||
                $orderAmount === null ||
                $verifiedAmount !== $paymentAmount ||
                $verifiedAmount !== $orderAmount
            ) {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'amount_mismatch'
                );
            }

            /*
             * Validate the independently detected
             * mobile money network.
             *
             * Unified Mobile Money orders accept either
             * supported network.
             *
             * Once a payment has an established network,
             * subsequent verification must match it.
             */
            $detectedNetwork =
                $verified['payment_method'] ?? null;

            if (
                ! $this->gateway->networkMatches(
                    (string) $order->payment_method,
                    $detectedNetwork
                ) ||
                ! $this->gateway->networkMatches(
                    (string) $lockedPayment->method,
                    $detectedNetwork
                )
            ) {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'payment_method_mismatch'
                );
            }

            /*
             * Validate the actual payment phone number.
             */
            if (
                empty($lockedPayment->payment_phone_number) ||
                ($verified['payment_phone_number'] ?? null)
                    !== $lockedPayment->payment_phone_number
            ) {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'payment_phone_number_mismatch'
                );
            }

            /*
             * All transaction identity checks have passed.
             *
             * Recover a missing provider UUID and establish
             * the actual payment network when necessary.
             *
             * Both operations occur under the same
             * database transaction and payment lock.
             */
            $identityUpdates = [];

            if (empty($lockedPayment->provider_transaction_id)) {
                $uuidAlreadyAssigned = Payment::query()
                    ->where(
                        'provider_transaction_id',
                        $transactionUuid
                    )
                    ->where('id', '!=', $lockedPayment->id)
                    ->exists();

                if ($uuidAlreadyAssigned) {
                    return $this->recordConflict(
                        $order,
                        $lockedPayment,
                        $reportedStatus,
                        'provider_transaction_id_already_assigned'
                    );
                }

                $identityUpdates['provider_transaction_id'] =
                    $transactionUuid;
            }

            /*
             * Only replace a generic Mobile Money method.
             *
             * Never overwrite an already established
             * MTN or Airtel payment method.
             *
             * The order itself remains mobile_money.
             */
            if ($lockedPayment->method === 'mobile_money') {
                $identityUpdates['method'] = $detectedNetwork;
            }

            if ($identityUpdates !== []) {
                $lockedPayment->update($identityUpdates);
            }

            /*
             * A provider transaction associated with a
             * definitively rejected initialization is
             * contradictory and requires reconciliation.
             *
             * Preserve the recovered transaction identity
             * without automatically changing payment status.
             */
            if ($lockedPayment->initialization_rejection_code !== null) {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'rejected_initialization_transaction_conflict'
                );
            }

            /*
             * Never automatically downgrade a payment
             * that was previously confirmed as paid.
             */
            if ($lockedPayment->status === 'paid') {
                if (
                    in_array(
                        $reportedStatus,
                        ['failed', 'reversed', 'cancelled'],
                        true
                    )
                ) {
                    return $this->recordConflict(
                        $order,
                        $lockedPayment,
                        $reportedStatus,
                        'previously_paid_status_conflict'
                    );
                }

                if ($order->payment_status !== 'paid') {
                    return $this->recordConflict(
                        $order,
                        $lockedPayment,
                        $reportedStatus,
                        'order_payment_status_conflict'
                    );
                }

                /*
                 * A previously paid transaction must not
                 * bypass unresolved reconciliation alerts.
                 */
                $hasOpenAlert = PaymentReconciliationAlert::query()
                    ->where('order_id', $order->id)
                    ->where('status', 'open')
                    ->exists();

                if ($hasOpenAlert) {
                    return [
                        'status' => 'reconciliation_required',
                        'reason' => 'unresolved_payment_conflict',
                    ];
                }

                $lockedPayment->update([
                    'verified_at' => now(),
                ]);

                return $this->buildResult(
                    $order,
                    $lockedPayment,
                    'paid'
                );
            }

            /*
             * Handle reversals without automatically
             * changing the order's payment status.
             */
            if ($reportedStatus === 'reversed') {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'payment_reversed'
                );
            }

            /*
             * A cancelled transaction does not establish
             * whether the customer's funds are safe.
             *
             * Preserve the existing payment status and
             * require reconciliation before another attempt.
             */
            if ($reportedStatus === 'cancelled') {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'payment_cancelled'
                );
            }

            /*
             * Never automatically restore a refunded payment.
             */
            if ($lockedPayment->status === 'refunded') {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'refunded_payment_status_conflict'
                );
            }

            /*
             * Existing unresolved conflicts require
             * manual reconciliation.
             */
            $hasOpenAlert = PaymentReconciliationAlert::query()
                ->where('order_id', $order->id)
                ->where('status', 'open')
                ->exists();

            if ($hasOpenAlert) {
                return [
                    'status' => 'reconciliation_required',
                    'reason' => 'unresolved_payment_conflict',
                ];
            }

            /*
             * Handle successfully completed payments.
             */
            if ($reportedStatus === 'paid') {
                if ($order->order_status === 'cancelled') {
                    return $this->recordConflict(
                        $order,
                        $lockedPayment,
                        $reportedStatus,
                        'order_cancelled'
                    );
                }

                if ($order->payment_status === 'paid') {
                    return $this->recordConflict(
                        $order,
                        $lockedPayment,
                        $reportedStatus,
                        'order_already_paid'
                    );
                }

                /*
                 * Additional duplicate-payment protection.
                 */
                $anotherPaidPayment = Payment::query()
                    ->where('order_id', $order->id)
                    ->where('id', '!=', $lockedPayment->id)
                    ->where('status', 'paid')
                    ->exists();

                if ($anotherPaidPayment) {
                    return $this->recordConflict(
                        $order,
                        $lockedPayment,
                        $reportedStatus,
                        'another_payment_already_paid'
                    );
                }

                /*
                 * A previously failed attempt that later
                 * completes requires manual review.
                 */
                if ($lockedPayment->status === 'failed') {
                    return $this->recordConflict(
                        $order,
                        $lockedPayment,
                        $reportedStatus,
                        'previously_failed_payment_completed'
                    );
                }

                $paidAt = now();

                $lockedPayment->update([
                    'status' => 'paid',
                    'paid_at' => $paidAt,
                    'verified_at' => $paidAt,
                ]);

                $order->update([
                    'payment_status' => 'paid',
                    'paid_at' => $paidAt,
                ]);

                return $this->buildResult(
                    $order,
                    $lockedPayment,
                    'paid'
                );
            }

            /*
             * Handle confirmed failed payments.
             */
            if ($reportedStatus === 'failed') {
                $lockedPayment->update([
                    'status' => 'failed',
                    'verified_at' => now(),
                ]);

                return $this->buildResult(
                    $order,
                    $lockedPayment,
                    'failed'
                );
            }

            /*
             * A previously failed payment unexpectedly
             * returning to processing requires review.
             */
            if (
                $lockedPayment->status === 'failed' &&
                $reportedStatus === 'pending'
            ) {
                return $this->recordConflict(
                    $order,
                    $lockedPayment,
                    $reportedStatus,
                    'previously_failed_status_conflict'
                );
            }

            /*
             * Processing and unknown statuses are not
             * proof of payment or definitive failure.
             */
            $lockedPayment->update([
                'verified_at' => now(),
            ]);

            return $this->buildResult(
                $order,
                $lockedPayment,
                'pending'
            );
        }, 3);

        /*
         * Throw only after the transaction commits
         * so reconciliation alerts are retained.
         */
        if (
            ($result['status'] ?? null)
                === 'reconciliation_required'
        ) {
            throw new RuntimeException(
                'Payment requires manual reconciliation.'
            );
        }

        return $result;
    }

    /**
     * Validate a provider transaction UUID.
     */
    private function isValidUuid(string $uuid): bool
    {
        return preg_match(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i',
            $uuid
        ) === 1;
    }

    /**
     * Normalize whole-number UGX amounts.
     */
    private function normalizeAmount(mixed $amount): ?int
    {
        if (
            ! is_numeric($amount) ||
            ! is_finite((float) $amount) ||
            (float) $amount <= 0 ||
            (float) $amount > 10000000 ||
            floor((float) $amount) !== (float) $amount
        ) {
            return null;
        }

        return (int) $amount;
    }

    /**
     * Record a reconciliation conflict.
     *
     * Must be called within the database transaction.
     */
    private function recordConflict(
        Order $order,
        Payment $payment,
        string $reportedStatus,
        string $reason
    ): array {
        $alert = PaymentReconciliationAlert::query()
            ->firstOrCreate(
                [
                    'payment_id' => $payment->id,
                    'reported_status' => $reportedStatus,
                    'reason' => $reason,
                ],
                [
                    'order_id' => $order->id,
                    'provider' => 'marzpay',
                    'provider_transaction_id' =>
                        $payment->provider_transaction_id,
                    'status' => 'open',
                ]
            );

        /*
         * Reopen a resolved conflict if the provider
         * continues to report the conflicting state.
         */
        if ($alert->status !== 'open') {
            $alert->update([
                'status' => 'open',
                'resolved_at' => null,
            ]);
        }

        $payment->update([
            'verified_at' => now(),
        ]);

        return [
            'status' => 'reconciliation_required',
            'reason' => $reason,
        ];
    }

    /**
     * Build a normalized verification result.
     *
     * Do not expose the customer's payment phone
     * number or raw provider response.
     */
    private function buildResult(
        Order $order,
        Payment $payment,
        string $status
    ): array {
        return [
            'provider' => 'marzpay',

            'order_number' => $order->order_number,

            'transaction_reference' =>
                $payment->transaction_reference,

            'provider_transaction_id' =>
                $payment->provider_transaction_id,

            'status' => $status,

            'payment_status' => $order->payment_status,

            'amount' => $payment->amount,

            'currency' => $payment->currency,

            'paid_at' => $payment->paid_at?->toISOString(),

            'verified_at' =>
                $payment->verified_at?->toISOString(),
        ];
    }
}