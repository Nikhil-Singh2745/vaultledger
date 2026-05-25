<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Ledger\Services\LedgerService;
use App\Models\IdempotencyKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(LedgerService::class)->ensureSystemAccounts();
    }

    #[Test]
    public function same_key_same_request_returns_cached_response(): void
    {
        $key = 'test-idempotency-key-001';

        $first = $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ], ['Idempotency-Key' => $key]);

        $first->assertStatus(201);

        $second = $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ], ['Idempotency-Key' => $key]);

        $second->assertStatus(201);

        // Same response, only one payment created
        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertDatabaseCount('payments', 1);
    }

    #[Test]
    public function same_key_different_request_returns_422(): void
    {
        $key = 'test-idempotency-key-002';

        $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ], ['Idempotency-Key' => $key])->assertStatus(201);

        $this->postJson('/api/v1/payments', [
            'amount' => 9999, 'currency' => 'usd', // Different body
        ], ['Idempotency-Key' => $key])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'idempotency_key_reuse');
    }

    #[Test]
    public function locked_key_returns_409(): void
    {
        $key = 'test-locked-key-003';

        // Manually insert a locked (in-progress) key
        IdempotencyKey::create([
            'key'                 => $key,
            'request_fingerprint' => hash('sha256', 'POST|api/v1/payments|{"amount":5000}'),
            'locked_at'           => now(),
            'expires_at'          => now()->addHours(24),
        ]);

        $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ], ['Idempotency-Key' => $key])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'idempotency_key_in_progress');
    }

    #[Test]
    public function expired_key_allows_new_request(): void
    {
        $key = 'test-expired-key-004';

        // Manually insert an expired key
        IdempotencyKey::create([
            'key'                 => $key,
            'request_fingerprint' => 'old_fingerprint',
            'locked_at'           => now()->subHours(48),
            'completed_at'        => now()->subHours(48),
            'expires_at'          => now()->subHours(1), // Expired
        ]);

        // Should process as a new request
        $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ], ['Idempotency-Key' => $key])->assertStatus(201);
    }

    #[Test]
    public function requests_without_key_are_not_idempotent(): void
    {
        $this->postJson('/api/v1/payments', ['amount' => 5000, 'currency' => 'usd'])
            ->assertStatus(201);

        $this->postJson('/api/v1/payments', ['amount' => 5000, 'currency' => 'usd'])
            ->assertStatus(201);

        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('idempotency_keys', 0);
    }

    #[Test]
    public function get_requests_skip_idempotency(): void
    {
        $payment = $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ])->json('id');

        $this->getJson("/api/v1/payments/{$payment}", ['Idempotency-Key' => 'should-be-ignored'])
            ->assertOk();

        $this->assertDatabaseCount('idempotency_keys', 0);
    }
}
