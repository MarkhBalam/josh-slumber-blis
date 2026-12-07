<?php

namespace App\Services\Payments;

use Illuminate\Http\Request;

class MarzPayWebhookSignatureService
{
    /**
     * Maximum permitted timestamp difference in seconds.
     */
    private const TIMESTAMP_TOLERANCE = 300;

    /**
     * Authenticate an incoming MarzPay webhook.
     */
    public function verify(Request $request): bool
    {
        $secret = config(
            'services.marzpay.webhook_secret'
        );

        /*
         * Reject requests if webhook signing has
         * not been properly configured.
         */
        if (
            ! is_string($secret) ||
            trim($secret) === ''
        ) {
            return false;
        }

        /*
         * Retrieve the original signature headers.
         */
        $timestamp = $request->header(
            'X-MarzPay-Timestamp'
        );

        $signatureHeader = $request->header(
            'X-MarzPay-Signature'
        );

        if (
            ! is_string($timestamp) ||
            ! is_string($signatureHeader)
        ) {
            return false;
        }

        /*
         * Validate the Unix timestamp format.
         */
        if (
            ! preg_match(
                '/\A[0-9]{10}\z/',
                $timestamp
            )
        ) {
            return false;
        }

        /*
         * Reject excessively old timestamps and
         * timestamps too far in the future.
         */
        if (
            abs(time() - (int) $timestamp)
                > self::TIMESTAMP_TOLERANCE
        ) {
            return false;
        }

        /*
         * Expected signature format:
         *
         * t=1712345678,v1=<64-character hex signature>
         */
        if (
            ! preg_match(
                '/\At=([0-9]{10}),v1=([a-f0-9]{64})\z/',
                $signatureHeader,
                $matches
            )
        ) {
            return false;
        }

        $signatureTimestamp = $matches[1];

        $receivedSignature = $matches[2];

        /*
         * Ensure the timestamp embedded in the
         * signature matches the timestamp header.
         */
        if ($signatureTimestamp !== $timestamp) {
            return false;
        }

        /*
         * Retrieve the raw request body.
         *
         * Never reconstruct the JSON using
         * json_encode() or $request->all().
         */
        $rawBody = $request->getContent();

        if (
            ! is_string($rawBody) ||
            $rawBody === ''
        ) {
            return false;
        }

        /*
         * Compute the expected HMAC-SHA256 signature.
         */
        $expectedSignature = hash_hmac(
            'sha256',
            $timestamp . '.' . $rawBody,
            $secret
        );

        /*
         * Use constant-time comparison to reduce
         * timing-based attacks.
         */
        return hash_equals(
            $expectedSignature,
            $receivedSignature
        );
    }
}