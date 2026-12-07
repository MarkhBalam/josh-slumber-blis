<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MarzPayGateway implements PaymentGatewayInterface
{
    private string $baseUrl;

    private string $apiKey;

    private string $apiSecret;

    private string $country;

    private string $currency;

    public function __construct()
    {
        $this->baseUrl = rtrim(
            (string) config('services.marzpay.base_url'),
            '/'
        );

        $this->apiKey = (string) config(
            'services.marzpay.api_key'
        );

        $this->apiSecret = (string) config(
            'services.marzpay.api_secret'
        );

        $this->country = strtoupper(
            (string) config('services.marzpay.country', 'UG')
        );

        $this->currency = strtoupper(
            (string) config('services.marzpay.currency', 'UGX')
        );

        if (
            $this->baseUrl !==
            'https://wallet.wearemarz.com/api/v1'
        ) {
            throw new RuntimeException(
                'Invalid MarzPay API URL.'
            );
        }

        if ($this->apiKey === '' || $this->apiSecret === '') {
            throw new RuntimeException(
                'MarzPay credentials are missing.'
            );
        }

        if (
            $this->country !== 'UG' ||
            $this->currency !== 'UGX'
        ) {
            throw new RuntimeException(
                'Only Uganda UGX payments are supported.'
            );
        }
    }

    /**
     * Create an authenticated MarzPay HTTP client.
     */
    private function client(): PendingRequest
    {
        return Http::withBasicAuth(
                $this->apiKey,
                $this->apiSecret
            )
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(30)
            ->withoutRedirecting();
    }

    /**
     * Validate a UUID version 4.
     */
    private function isUuidV4(string $value): bool
    {
        return preg_match(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i',
            $value
        ) === 1;
    }

    /**
     * Validate a provider transaction UUID.
     */
    private function isUuid(string $value): bool
    {
        return preg_match(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i',
            $value
        ) === 1;
    }

    /**
     * Normalize a Ugandan phone number to E.164.
     */
    public function normalizePhone(string $phone): string
    {
        $phone = preg_replace(
            '/[\s()-]+/',
            '',
            trim($phone)
        );

        if (preg_match('/\A0[0-9]{9}\z/', $phone)) {
            $phone = '+256' . substr($phone, 1);
        } elseif (preg_match('/\A256[0-9]{9}\z/', $phone)) {
            $phone = '+' . $phone;
        } elseif (preg_match('/\A[0-9]{9}\z/', $phone)) {
            $phone = '+256' . $phone;
        }

        if (! preg_match('/\A\+256[0-9]{9}\z/', $phone)) {
            throw new RuntimeException(
                'Invalid Ugandan payment phone number.'
            );
        }

        return $phone;
    }

    /**
     * Normalize MarzPay transaction statuses.
     */
    private function normalizeStatus(string $status): string
    {
        return match (strtolower(trim($status))) {
            'completed' => 'paid',
            'processing', 'pending' => 'pending',
            'failed' => 'failed',
            'reversed' => 'reversed',
            'cancelled', 'canceled' => 'cancelled',
            default => 'unknown',
        };
    }

    /**
     * Normalize the mobile money network.
     */
    private function normalizeNetwork(string $provider): ?string
    {
        return match (strtolower(trim($provider))) {
            'mtn', 'mtnuganda' => 'mtn_mobile_money',
            'airtel', 'airteluganda' => 'airtel_money',
            default => null,
        };
    }

    /**
     * Determine whether the detected network is compatible
     * with the expected payment method.
     *
     * Unified Mobile Money accepts either supported network.
     *
     * Historical network-specific orders and payments
     * must still match their original network.
     */
    public function networkMatches(
        string $expectedMethod,
        ?string $detectedNetwork
    ): bool {
        if (
            ! in_array(
                $detectedNetwork,
                ['mtn_mobile_money', 'airtel_money'],
                true
            )
        ) {
            return false;
        }

        return match ($expectedMethod) {
            'mobile_money' => true,

            'mtn_mobile_money',
            'airtel_money' => $expectedMethod === $detectedNetwork,

            default => false,
        };
    }

    /**
     * Initialize a MarzPay mobile money collection.
     *
     * The optional payment phone allows the customer
     * to pay using a different number from their
     * delivery contact.
     */
    public function initialize(
        Order $order,
        string $transactionReference,
        ?string $paymentPhone = null
    ): array {
        if (! $this->isUuidV4($transactionReference)) {
            throw new RuntimeException(
                'MarzPay requires a valid UUID v4 reference.'
            );
        }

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
            throw new RuntimeException(
                'Unsupported MarzPay payment method.'
            );
        }

        $amount = $order->total;

        if (
            ! is_numeric($amount) ||
            ! is_finite((float) $amount) ||
            (float) $amount < 500 ||
            (float) $amount > 10000000 ||
            floor((float) $amount) !== (float) $amount
        ) {
            throw new RuntimeException(
                'Invalid MarzPay collection amount.'
            );
        }

        $phone = $this->normalizePhone(
            $paymentPhone ?? (string) $order->phone
        );

        $payload = [
            'amount' => (int) $amount,

            'phone_number' => $phone,

            'country' => $this->country,

            'currency' => $this->currency,

            'method' => 'mobile_money',

            'reference' => $transactionReference,

            'description' => substr(
                'Josh Slumber Bliss Order '
                    . $order->order_number,
                0,
                255
            ),
        ];

        $callbackUrl = (string) config(
            'services.marzpay.callback_url'
        );

        if ($callbackUrl !== '') {
            if (
                ! filter_var(
                    $callbackUrl,
                    FILTER_VALIDATE_URL
                ) ||
                ! str_starts_with($callbackUrl, 'https://') ||
                strlen($callbackUrl) > 255
            ) {
                throw new RuntimeException(
                    'Invalid MarzPay callback URL.'
                );
            }

            $payload['callback_url'] = $callbackUrl;
        }

        /*
         * Never automatically retry a collection request.
         *
         * MarzPay may have accepted the request even
         * when our connection times out.
         */
        $response = $this->client()
            ->asForm()
            ->post(
                $this->baseUrl . '/collect-money',
                $payload
            );

        if (! $response->successful()) {
            $rejectionCode = $response->json('error_code');

            if (
                $response->status() === 403 &&
                is_string($rejectionCode) &&
                in_array(
                    $rejectionCode,
                    Payment::SAFE_INITIALIZATION_REJECTION_CODES,
                    true
                ) &&
                $response->json('data.transaction') === null
            ) {
                throw new MarzPayInitializationRejectedException(
                    $rejectionCode
                );
            }

            throw new RuntimeException(
                'MarzPay collection initialization could not be confirmed.'
            );
        }

        $body = $response->json();

        /*
         * Establish transaction identity before validating
         * the remaining collection details.
         */
        $uuid = data_get($body, 'data.transaction.uuid');
        $reference = data_get(
            $body,
            'data.transaction.reference'
        );

        if (
            ! is_array($body) ||
            ($body['status'] ?? null) !== 'success' ||
            ! is_string($uuid) ||
            ! $this->isUuid($uuid)
        ) {
            throw new RuntimeException(
                'MarzPay initialization transaction identity could not be confirmed.'
            );
        }

        /*
         * A mismatched merchant reference means the
         * returned UUID cannot safely be associated
         * with our reserved payment.
         */
        if ($reference !== $transactionReference) {
            return [
                'provider' => 'marzpay',
                'provider_transaction_id' => null,
                'transaction_reference' =>
                    $transactionReference,
                'checkout_url' => null,
                'status' => 'pending',
                'network_matches' => false,
                'initialization_conflict' =>
                    'initialization_reference_mismatch',
            ];
        }

        /*
         * A valid UUID and matching merchant reference
         * allow us to retain a transaction identifier
         * for reconciliation, even when other details
         * are incomplete or inconsistent.
         */
        try {
            $result = $this->parseCollection($body);
        } catch (RuntimeException $exception) {
            return [
                'provider' => 'marzpay',
                'provider_transaction_id' => $uuid,
                'transaction_reference' => $reference,
                'checkout_url' => null,
                'status' => 'pending',
                'network_matches' => false,
                'initialization_conflict' =>
                    'initialization_incomplete_response',
            ];
        }

        $conflict = match (true) {
            (float) $result['amount'] !== (float) $amount =>
                'initialization_amount_mismatch',

            $result['currency'] !== $this->currency =>
                'initialization_currency_mismatch',

            $result['payment_phone_number'] !== $phone =>
                'initialization_phone_mismatch',

            $result['status'] === 'cancelled' =>
                'initialization_payment_cancelled',

            default => null,
        };

        if ($conflict !== null) {
            return [
                ...$result,
                'checkout_url' => null,
                'status' => 'pending',
                'network_matches' => false,
                'initialization_conflict' => $conflict,
            ];
        }

        /*
         * Return the provider transaction UUID even
         * when the reported network is incompatible.
         *
         * The controller must persist the UUID and
         * reconcile the mismatch before allowing retries.
         */
        return [
            ...$result,

            'checkout_url' => null,

            'network_matches' => $this->networkMatches(
                $order->payment_method,
                $result['payment_method']
            ),

            // Initialization alone is not proof of payment.
            'status' => 'pending',
        ];
    }

    /**
     * Independently verify a MarzPay collection.
     *
     * The argument is the MarzPay transaction UUID,
     * not our internal merchant reference.
     */
    public function verify(
        string $transactionReference
    ): array {
        if (! $this->isUuid($transactionReference)) {
            throw new RuntimeException(
                'Invalid MarzPay transaction UUID.'
            );
        }

        $response = $this->client()
            ->get(
                $this->baseUrl
                    . '/collect-money/'
                    . $transactionReference
            );

        if (! $response->successful()) {
            throw new RuntimeException(
                'Unable to verify MarzPay transaction.'
            );
        }

        $result = $this->parseCollection(
            $response->json()
        );

        if (
            $result['provider_transaction_id']
                !== $transactionReference
        ) {
            throw new RuntimeException(
                'MarzPay transaction UUID mismatch.'
            );
        }

        return $result;
    }

    /**
     * Normalize a MarzPay collection response.
     */
    private function parseCollection(mixed $body): array
    {
        if (
            ! is_array($body) ||
            ($body['status'] ?? null) !== 'success'
        ) {
            throw new RuntimeException(
                'Invalid MarzPay API response.'
            );
        }

        $transaction = data_get(
            $body,
            'data.transaction'
        );

        $collection = data_get(
            $body,
            'data.collection'
        );

        if (
            ! is_array($transaction) ||
            ! is_array($collection)
        ) {
            throw new RuntimeException(
                'MarzPay collection data is missing.'
            );
        }

        $uuid = $transaction['uuid'] ?? null;

        $reference = $transaction['reference'] ?? null;

        $providerStatus = $transaction['status'] ?? null;

        $amount = data_get(
            $collection,
            'amount.raw'
        );

        $currency = data_get(
            $collection,
            'amount.currency'
        );

        $network = $collection['provider'] ?? null;

        $phone = $collection['phone_number'] ?? null;

        if (
            ! is_string($uuid) ||
            ! $this->isUuid($uuid) ||
            ! is_string($reference) ||
            ! $this->isUuidV4($reference) ||
            ! is_string($providerStatus) ||
            $providerStatus === '' ||
            ! is_numeric($amount) ||
            ! is_finite((float) $amount) ||
            (float) $amount <= 0 ||
            ! is_string($currency) ||
            ! is_string($network) ||
            ! is_string($phone)
        ) {
            throw new RuntimeException(
                'MarzPay returned incomplete transaction details.'
            );
        }

        return [
            'provider' => 'marzpay',

            'provider_transaction_id' => $uuid,

            'transaction_reference' => $reference,

            'status' => $this->normalizeStatus(
                $providerStatus
            ),

            'provider_status' => $providerStatus,

            'amount' => $amount,

            'currency' => strtoupper($currency),

            'payment_method' => $this->normalizeNetwork(
                $network
            ),

            'payment_phone_number' => $this->normalizePhone(
                $phone
            ),

            'confirmation_code' =>
                $collection['provider_transaction_id'] ?? null,
        ];
    }
}