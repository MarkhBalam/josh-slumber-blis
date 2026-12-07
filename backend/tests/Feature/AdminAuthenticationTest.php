<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class AdminAuthenticationTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_token_expiration_is_configured(): void
    {
        $this->assertSame(1440, config('sanctum.expiration'));
    }

    public function test_valid_admin_token_can_access_session(): void
    {
        $user = User::factory()->create([
            'is_admin' => true,
        ]);

        $token = $user->createToken('admin-test');

        $this->withToken($token->plainTextToken)
            ->getJson('/api/admin/me')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.is_admin', true)
            ->assertJsonMissingPath('user.password');
    }

    public function test_missing_token_is_rejected(): void
    {
        $this->getJson('/api/admin/me')
            ->assertUnauthorized();
    }

    public function test_invalid_token_is_rejected(): void
    {
        $this->withToken('invalid-test-token')
            ->getJson('/api/admin/me')
            ->assertUnauthorized();
    }

    public function test_expired_admin_token_is_rejected(): void
    {
        config(['sanctum.expiration' => 1440]);

        $user = User::factory()->create([
            'is_admin' => true,
        ]);

        $token = $user->createToken('admin-test');

        $token->accessToken->forceFill([
            'created_at' => now()->subMinutes(1441),
        ])->save();

        $this->withToken($token->plainTextToken)
            ->getJson('/api/admin/me')
            ->assertUnauthorized();
    }

    public function test_token_within_expiration_period_is_accepted(): void
    {
        config(['sanctum.expiration' => 1440]);

        $user = User::factory()->create([
            'is_admin' => true,
        ]);

        $token = $user->createToken('admin-test');

        $token->accessToken->forceFill([
            'created_at' => now()->subMinutes(1439),
        ])->save();

        $this->withToken($token->plainTextToken)
            ->getJson('/api/admin/me')
            ->assertOk();
    }

    public function test_revoked_token_is_rejected(): void
    {
        $user = User::factory()->create([
            'is_admin' => true,
        ]);

        $token = $user->createToken('admin-test');

        $token->accessToken->delete();

        $this->withToken($token->plainTextToken)
            ->getJson('/api/admin/me')
            ->assertUnauthorized();
    }

    public function test_non_admin_token_is_rejected(): void
    {
        $user = User::factory()->create([
            'is_admin' => false,
        ]);

        $token = $user->createToken('admin-test');

        $this->withToken($token->plainTextToken)
            ->getJson('/api/admin/me')
            ->assertForbidden();
    }

    public function test_removed_admin_privileges_prevent_access(): void
    {
        $user = User::factory()->create([
            'is_admin' => true,
        ]);

        $token = $user->createToken('admin-test');

        $user->update([
            'is_admin' => false,
        ]);

        $this->withToken($token->plainTextToken)
            ->getJson('/api/admin/me')
            ->assertForbidden();
    }
}
