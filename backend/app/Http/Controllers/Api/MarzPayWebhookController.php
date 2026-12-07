<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Payments\MarzPayVerificationService;
use App\Services\Payments\MarzPayWebhookSignatureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

class MarzPayWebhookController extends Controller
{
    /**
     * Handle incoming MarzPay collection callbacks.
     */
    public function __invoke(
        Request $request,
        MarzPayWebhookSignatureService $signatureService
    ): JsonResponse {
        /*
         * Authenticate the original request before
         * processing any transaction information.
         */
        if (! $signatureService->verify($request)) {
            Log::warning(
                'MarzPay webhook signature verification failed.'
            );

            return response()->json([
                'success' => false,
                'message' => 'Invalid webhook signature.',
            ], 401);
        }

        /*
         * Decode the authenticated raw JSON payload.
         */
        try {
            $payload = json_decode(
                $request->getContent(),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid webhook payload.',
            ], 400);
        }

        if (! is_array($payload)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid webhook payload.',
            ], 400);
        }

        $eventType = $payload['event_type'] ?? null;

        /*
         * Validate the event type.
         */
        if (
            ! is_string($eventType) ||
            $eventType === ''
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Missing webhook event type.',
            ], 400);
        }

        /*
         * Ignore unrelated events such as disbursements
         * and bill payments.
         */
        if (! str_starts_with($eventType, 'collection.')) {
            return response()->json([
                'success' => true,
                'message' => 'Event acknowledged.',
            ], 200);
        }

        /*
         * Extract the transaction identification details.
         */
        $transaction = $payload['transaction'] ?? null;

        if (! is_array($transaction)) {
            return response()->json([
                'success' => false,
                'message' => 'Missing transaction details.',
            ], 400);
        }

        $transactionUuid = $transaction['uuid'] ?? null;

        $merchantReference = $transaction['reference'] ?? null;

        $reportedStatus = $transaction['status'] ?? null;

        /*
         * Validate the MarzPay transaction UUID.
         */
        if (
            ! is_string($transactionUuid) ||
            ! $this->isValidUuid($transactionUuid)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid transaction UUID.',
            ], 400);
        }

        /*
         * Our MarzPay merchant references use UUID v4.
         */
        if (
            ! is_string($merchantReference) ||
            ! $this->isValidUuidV4($merchantReference)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid merchant reference.',
            ], 400);
        }

        /*
         * Validate the presence of the reported status.
         *
         * This status is never used directly to mark
         * a local payment as paid or failed.
         */
        if (
            ! is_string($reportedStatus) ||
            trim($reportedStatus) === '' ||
            strlen($reportedStatus) > 50
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid transaction status.',
            ], 400);
        }

        /*
         * Locate the local payment using our merchant
         * reference and the expected payment provider.
         */
        $payment = Payment::query()
            ->where('provider', 'marzpay')
            ->where(
                'transaction_reference',
                $merchantReference
            )
            ->first();

        /*
         * The MarzPay account may also contain transactions
         * initiated outside this e-commerce application.
         */
        if (! $payment) {
            Log::notice(
                'MarzPay webhook received for an unknown payment.',
                [
                    'transaction_reference' =>
                        $merchantReference,

                    'provider_transaction_id' =>
                        $transactionUuid,
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Event acknowledged.',
            ], 200);
        }

        /*
         * Independently verify the transaction.
         *
         * The verification service also supports recovering
         * a missing provider transaction UUID.
         */
        try {
            $verificationService = app(
                MarzPayVerificationService::class
            );

            $result = $verificationService->verify(
                $payment,
                $transactionUuid
            );

            /*
             * A callback may arrive before the transaction
             * status API reflects the final outcome.
             */
            if (
                ! in_array(
                    $result['status'] ?? null,
                    ['paid', 'failed'],
                    true
                )
            ) {
                Log::notice(
                    'MarzPay webhook verification remains unresolved.',
                    [
                        'payment_id' => $payment->id,

                        'transaction_reference' =>
                            $merchantReference,
                    ]
                );

                return response()->json([
                    'success' => false,
                    'message' => 'Transaction verification pending.',
                ], 503);
            }

            /*
             * Acknowledge only after independent
             * verification has completed.
             */
            return response()->json([
                'success' => true,
                'message' => 'Webhook processed successfully.',
            ], 200);

        } catch (Throwable $exception) {
            /*
             * Never log raw callback bodies, signing secrets,
             * API credentials or customer phone numbers.
             */
            Log::error(
                'MarzPay webhook processing failed.',
                [
                    'payment_id' => $payment->id,

                    'transaction_reference' =>
                        $merchantReference,

                    'provider_transaction_id' =>
                        $transactionUuid,

                    'exception_type' =>
                        get_class($exception),
                ]
            );

            /*
             * Do not acknowledge unsuccessful verification
             * as a successfully processed payment.
             */
            return response()->json([
                'success' => false,
                'message' => 'Transaction verification unavailable.',
            ], 503);
        }
    }

    /**
     * Validate a standard transaction UUID.
     */
    private function isValidUuid(string $uuid): bool
    {
        return preg_match(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i',
            $uuid
        ) === 1;
    }

    /**
     * Validate our UUID v4 merchant references.
     */
    private function isValidUuidV4(string $uuid): bool
    {
        return preg_match(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
            $uuid
        ) === 1;
    }
}