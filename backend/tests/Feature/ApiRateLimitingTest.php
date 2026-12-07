<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApiRateLimitingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'cache.limiter' => 'array',
        ]);

        Http::preventStrayRequests();
        Http::fake([]);
    }

    public function test_admin_login_is_rate_limited(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/admin/login', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/admin/login', [])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        Http::assertNothingSent();
    }

    public function test_order_creation_is_rate_limited(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson('/api/orders', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/orders', [])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        Http::assertNothingSent();
    }

    public function test_login_and_order_creation_have_independent_limits(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/admin/login', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/admin/login', [])
            ->assertStatus(429);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson('/api/orders', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/orders', [])
            ->assertStatus(429);

        Http::assertNothingSent();
    }

    public function test_different_ip_addresses_have_independent_limits(): void
    {
        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.10',
        ]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/admin/login', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/admin/login', [])
            ->assertStatus(429);

        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.20',
        ]);

        $this->postJson('/api/admin/login', [])
            ->assertUnprocessable();

        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.10',
        ]);

        $this->postJson('/api/admin/login', [])
            ->assertStatus(429);

        Http::assertNothingSent();
    }

    public function test_login_limit_resets_after_expiration(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/admin/login', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/admin/login', [])
            ->assertStatus(429);

        $this->travel(61)->seconds();

        try {
            $this->postJson('/api/admin/login', [])
                ->assertUnprocessable();
        } finally {
            $this->travelBack();
        }

        Http::assertNothingSent();
    }

    public function test_order_creation_limit_resets_after_expiration(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson('/api/orders', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/orders', [])
            ->assertStatus(429);

        $this->travel(61)->seconds();

        try {
            $this->postJson('/api/orders', [])
                ->assertUnprocessable();
        } finally {
            $this->travelBack();
        }

        Http::assertNothingSent();
    }

    public function test_new_limits_do_not_block_payment_endpoints(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/admin/login', [])
                ->assertUnprocessable();
        }

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson('/api/orders', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/admin/login', [])
            ->assertStatus(429);

        $this->postJson('/api/orders', [])
            ->assertStatus(429);

        $this->postJson('/api/payments/initialize', [])
            ->assertUnprocessable();

        $this->postJson('/api/payments/verify', [])
            ->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_new_limits_do_not_block_order_tracking(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson('/api/orders', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/orders', [])
            ->assertStatus(429);

        $this->postJson('/api/orders/customer', [])
            ->assertUnprocessable();

        $this->postJson('/api/orders/confirmation', [])
            ->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_order_confirmation_is_rate_limited(): void
    {
        for ($attempt = 1; $attempt <= 30; $attempt++) {
            $this->postJson('/api/orders/confirmation', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/orders/confirmation', [])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        Http::assertNothingSent();
    }

    public function test_payment_verification_is_rate_limited(): void
    {
        for ($attempt = 1; $attempt <= 30; $attempt++) {
            $this->postJson('/api/payments/verify', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/payments/verify', [])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        Http::assertNothingSent();
    }

    public function test_payment_initialization_is_rate_limited(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson('/api/payments/initialize', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/payments/initialize', [])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        Http::assertNothingSent();
    }

    public function test_customer_order_lookup_is_rate_limited(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson('/api/orders/customer', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/orders/customer', [])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        Http::assertNothingSent();
    }

    public function test_payment_cancellation_is_rate_limited(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/payments/cancel-order', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/payments/cancel-order', [])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        Http::assertNothingSent();
    }

    public function test_payment_and_order_endpoints_have_independent_limits(): void
    {
        // Simulate repeated confirmation and verification cycles.
        for ($attempt = 1; $attempt <= 30; $attempt++) {
            $this->postJson('/api/orders/confirmation', [])
                ->assertUnprocessable();

            $this->postJson('/api/payments/verify', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/orders/confirmation', [])
            ->assertStatus(429);

        $this->postJson('/api/payments/verify', [])
            ->assertStatus(429);

        // Exhausted polling counters must not block initialization.
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postJson('/api/payments/initialize', [])
                ->assertUnprocessable();

            $this->postJson('/api/orders/customer', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/payments/initialize', [])
            ->assertStatus(429);

        $this->postJson('/api/orders/customer', [])
            ->assertStatus(429);

        // Cancellation must retain its own allowance.
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/payments/cancel-order', [])
                ->assertUnprocessable();
        }

        $this->postJson('/api/payments/cancel-order', [])
            ->assertStatus(429);

        // Order creation must remain independent.
        $this->postJson('/api/orders', [])
            ->assertUnprocessable();

        // Admin authentication must remain independent.
        $this->postJson('/api/admin/login', [])
            ->assertUnprocessable();

        Http::assertNothingSent();
    }
}
