<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentReconciliationAlert;
use App\Services\Payments\MarzPayVerificationService;
use App\Services\Payments\PesapalVerificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminOrderController extends Controller
{
    private const TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['processing', 'cancelled'],
        'processing' => ['out_for_delivery', 'cancelled'],
        'out_for_delivery' => ['delivered', 'cancelled'],
        'delivered' => [],
        'cancelled' => [],
    ];

    private function loadDetails(Order $order): Order
    {
        return $order->load([
            'items.product.images',
            'items.variant',
        ]);
    }

    private function hasOpenPaymentAlert(Order $order): bool
    {
        return PaymentReconciliationAlert::query()
            ->where('order_id', $order->id)
            ->where('status', 'open')
            ->exists();
    }

    private function verifyCancellationPayments(
        Order $order
    ): array {
        $payments = Payment::query()
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();

        $verifiedFailedIds = [];

        foreach ($payments as $payment) {
            if ($payment->isDefinitivelyRejected()) {
                $verifiedFailedIds[] = $payment->id;

                continue;
            }

            if (
                $payment->status !== 'failed' ||
                ! in_array(
                    $payment->provider,
                    ['marzpay', 'pesapal'],
                    true
                ) ||
                empty($payment->provider_transaction_id) ||
                $payment->initialization_rejection_code !== null
            ) {
                throw ValidationException::withMessages([
                    'order_status' =>
                        'Outstanding payments must be reconciled before cancellation.',
                ]);
            }

            try {
                $verification = match ($payment->provider) {
                    'marzpay' => app(
                        MarzPayVerificationService::class
                    )->verify($payment),

                    'pesapal' => app(
                        PesapalVerificationService::class
                    )->verify($payment),

                    default => throw new RuntimeException(
                        'Unsupported payment provider.'
                    ),
                };
            } catch (Throwable $exception) {
                Log::warning(
                    'Admin cancellation payment verification failed.',
                    [
                        'order_id' => $order->id,
                        'payment_id' => $payment->id,
                        'exception_type' => get_class($exception),
                    ]
                );

                throw ValidationException::withMessages([
                    'order_status' =>
                        'Previous payment status could not be confirmed.',
                ]);
            }

            if (($verification['status'] ?? null) !== 'failed') {
                throw ValidationException::withMessages([
                    'order_status' =>
                        'A previous payment requires reconciliation.',
                ]);
            }

            $verifiedFailedIds[] = $payment->id;
        }

        return $verifiedFailedIds;
    }

    public function index(): JsonResponse
    {
        $orders = Order::query()
            ->with([
                'items.product.images',
                'items.variant',
            ])
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'data' => $orders,
        ]);
    }

    public function show(Order $order): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->loadDetails($order),
        ]);
    }

    public function update(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'order_status' => [
                'required',
                'string',
                'in:pending,confirmed,processing,out_for_delivery,delivered,cancelled',
            ],
            'payment_status' => ['prohibited'],
        ]);

        $lock = null;
        $verifiedFailedIds = [];

        try {
            if ($validated['order_status'] === 'cancelled') {
                $lock = Cache::lock(
                    'jsb:payment-initialize:' . $order->id,
                    120
                );

                if (! $lock->get()) {
                    throw ValidationException::withMessages([
                        'order_status' =>
                            'A payment request is already being processed.',
                    ]);
                }

                $order->refresh();

                if ($order->order_status !== 'cancelled') {
                    if (
                        ! in_array(
                            'cancelled',
                            self::TRANSITIONS[$order->order_status] ?? [],
                            true
                        ) ||
                        $order->payment_status !== 'pending' ||
                        $this->hasOpenPaymentAlert($order)
                    ) {
                        throw ValidationException::withMessages([
                            'order_status' =>
                                'This order cannot be safely cancelled.',
                        ]);
                    }

                    $verifiedFailedIds =
                        $this->verifyCancellationPayments($order);
                }
            }

        $result = DB::transaction(function () use (
            $order,
            $validated,
            $verifiedFailedIds
        ) {
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            $current = $lockedOrder->order_status;
            $next = $validated['order_status'];

            if ($current === $next) {
                return $lockedOrder;
            }

            if (! in_array($next, self::TRANSITIONS[$current] ?? [], true)) {
                throw ValidationException::withMessages([
                    'order_status' =>
                        "Cannot change order status from {$current} to {$next}.",
                ]);
            }

            if ($this->hasOpenPaymentAlert($lockedOrder)) {
                throw ValidationException::withMessages([
                    'order_status' =>
                        'Resolve outstanding payment conflicts before updating this order.',
                ]);
            }

            if ($next === 'cancelled') {
                if ($lockedOrder->payment_status !== 'pending') {
                    throw ValidationException::withMessages([
                        'order_status' =>
                            'Outstanding or completed payments must be reconciled before cancellation.',
                    ]);
                }

                $payments = Payment::query()
                    ->where('order_id', $lockedOrder->id)
                    ->lockForUpdate()
                    ->get();

                foreach ($payments as $payment) {
                    if (
                        $payment->status !== 'failed' ||
                        ! in_array(
                            $payment->provider,
                            ['marzpay', 'pesapal'],
                            true
                        ) ||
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
                        throw ValidationException::withMessages([
                            'order_status' =>
                                'Payment records require reconciliation before cancellation.',
                        ]);
                    }
                }
            } elseif (
                $lockedOrder->payment_method !== 'cash_on_delivery' &&
                $lockedOrder->payment_status !== 'paid'
            ) {
                throw ValidationException::withMessages([
                    'order_status' =>
                        'Online payment must be confirmed before order fulfilment.',
                ]);
            }

            $updates = ['order_status' => $next];

            if ($next === 'confirmed' && ! $lockedOrder->confirmed_at) {
                $updates['confirmed_at'] = now();
            }

            if (
                $next === 'out_for_delivery' &&
                ! $lockedOrder->out_for_delivery_at
            ) {
                $updates['out_for_delivery_at'] = now();
            }

            if ($next === 'delivered' && ! $lockedOrder->delivered_at) {
                $updates['delivered_at'] = now();
            }

            if ($next === 'cancelled' && ! $lockedOrder->cancelled_at) {
                $updates['cancelled_at'] = now();
            }

            $lockedOrder->update($updates);

            return $lockedOrder;
        });
        } finally {
            if ($lock !== null) {
                $lock->release();
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Order status updated successfully.',
            'data' => $this->loadDetails($result),
        ]);
    }

    public function collectPayment(
        Request $request,
        Order $order
    ): JsonResponse {
        $request->validate([
            'confirm_collected' => ['required', 'accepted'],
        ]);

        $result = DB::transaction(function () use ($order) {
            $lockedOrder = Order::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->payment_method !== 'cash_on_delivery') {
                throw ValidationException::withMessages([
                    'payment' =>
                        'Only Cash on Delivery payments can be collected manually.',
                ]);
            }

            if ($lockedOrder->order_status === 'cancelled') {
                throw ValidationException::withMessages([
                    'payment' =>
                        'Cannot collect payment for a cancelled order.',
                ]);
            }

            if ($lockedOrder->payment_status !== 'pending') {
                throw ValidationException::withMessages([
                    'payment' =>
                        'This order is not awaiting a Cash on Delivery payment.',
                ]);
            }

            if (
                Payment::query()
                    ->where('order_id', $lockedOrder->id)
                    ->where('status', 'paid')
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'payment' =>
                        'A successful payment already exists for this order.',
                ]);
            }

            if ($this->hasOpenPaymentAlert($lockedOrder)) {
                throw ValidationException::withMessages([
                    'payment' =>
                        'Resolve outstanding payment conflicts before collecting cash.',
                ]);
            }

            if (
                Payment::query()
                    ->where('order_id', $lockedOrder->id)
                    ->whereIn('status', ['pending', 'paid'])
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'payment' =>
                        'An outstanding or completed payment already exists for this order.',
                ]);
            }

            $now = now();

            Payment::create([
                'order_id' => $lockedOrder->id,
                'method' => 'cash_on_delivery',
                'amount' => $lockedOrder->total,
                'transaction_reference' => 'JSB-COD-' . Str::uuid(),
                'status' => 'paid',
                'paid_at' => $now,
                'provider' => 'manual_cod',
                'currency' => 'UGX',
            ]);

            $lockedOrder->update([
                'payment_status' => 'paid',
                'paid_at' => $now,
            ]);

            return $lockedOrder;
        });

        return response()->json([
            'success' => true,
            'message' => 'Cash on Delivery payment recorded successfully.',
            'data' => $this->loadDetails($result),
        ]);
    }
}
