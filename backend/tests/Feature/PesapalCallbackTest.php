<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PesapalCallbackTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake([]);
    }

    public function test_local_frontend_redirect(): void
    {
        $this->app->instance('env', 'local');

        config([
            'app.frontend_url' => 'http://localhost:3000',
        ]);

        $this->get('/api/payments/callback/pesapal')
            ->assertRedirect(
                'http://localhost:3000/payment-return'
            );

        Http::assertNothingSent();
    }

    public function test_production_https_frontend_redirect(): void
    {
        $this->app->instance('env', 'production');

        config([
            'app.frontend_url' => 'https://shop.example.com',
        ]);

        $this->get('/api/payments/callback/pesapal')
            ->assertRedirect(
                'https://shop.example.com/payment-return'
            );

        Http::assertNothingSent();
    }

    public function test_trailing_slash_is_handled_correctly(): void
    {
        $this->app->instance('env', 'production');

        config([
            'app.frontend_url' => 'https://shop.example.com/',
        ]);

        $this->get('/api/payments/callback/pesapal')
            ->assertRedirect(
                'https://shop.example.com/payment-return'
            );

        Http::assertNothingSent();
    }

    #[DataProvider('invalidFrontendUrls')]
    public function test_invalid_frontend_configuration_is_rejected(
        ?string $frontendUrl
    ): void {
        $this->app->instance('env', 'production');

        config([
            'app.frontend_url' => $frontendUrl,
        ]);

        $this->get('/api/payments/callback/pesapal')
            ->assertStatus(503);

        Http::assertNothingSent();
    }

    public static function invalidFrontendUrls(): array
    {
        return [
            'missing URL' => [null],

            'empty URL' => [''],

            'malformed URL' => ['not-a-valid-url'],

            'production HTTP URL' => [
                'http://shop.example.com',
            ],

            'unsupported protocol' => [
                'ftp://shop.example.com',
            ],

            'embedded username' => [
                'https://user@shop.example.com',
            ],

            'embedded credentials' => [
                'https://user:password@shop.example.com',
            ],

            'query parameters' => [
                'https://shop.example.com?redirect=other',
            ],

            'URL fragment' => [
                'https://shop.example.com#section',
            ],
        ];
    }

    public function test_callback_parameters_cannot_override_redirect(): void
    {
        $this->app->instance('env', 'production');

        config([
            'app.frontend_url' => 'https://shop.example.com',
        ]);

        $this->get(
            '/api/payments/callback/pesapal?' .
            http_build_query([
                'redirect' => 'https://other.example.com',
                'OrderTrackingId' => 'test-tracking-id',
                'OrderMerchantReference' => 'test-reference',
            ])
        )->assertRedirect(
            'https://shop.example.com/payment-return'
        );

        Http::assertNothingSent();
    }
}
