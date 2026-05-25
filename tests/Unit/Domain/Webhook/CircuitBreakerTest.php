<?php

namespace Tests\Unit\Domain\Webhook;

use App\Domain\Webhook\Enums\CircuitState;
use App\Domain\Webhook\Services\CircuitBreaker;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CircuitBreakerTest extends TestCase
{
    use RefreshDatabase;

    private CircuitBreaker $breaker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->breaker = new CircuitBreaker();
    }

    #[Test]
    public function closed_circuit_allows_attempts(): void
    {
        $endpoint = $this->makeEndpoint(['circuit_state' => CircuitState::Closed]);

        $this->assertTrue($this->breaker->canAttempt($endpoint));
    }

    #[Test]
    public function open_circuit_blocks_attempts(): void
    {
        $endpoint = $this->makeEndpoint([
            'circuit_state'     => CircuitState::Open,
            'circuit_opened_at' => now(), // Just opened, cooldown not elapsed
        ]);

        $this->assertFalse($this->breaker->canAttempt($endpoint));
    }

    #[Test]
    public function open_circuit_transitions_to_half_open_after_cooldown(): void
    {
        $endpoint = $this->makeEndpoint([
            'circuit_state'     => CircuitState::Open,
            'circuit_opened_at' => now()->subSeconds(1801), // Past 30min cooldown
        ]);

        $this->assertTrue($this->breaker->canAttempt($endpoint));
        $endpoint->refresh();
        $this->assertEquals(CircuitState::HalfOpen, $endpoint->circuit_state);
    }

    #[Test]
    public function half_open_allows_attempt(): void
    {
        $endpoint = $this->makeEndpoint(['circuit_state' => CircuitState::HalfOpen]);

        $this->assertTrue($this->breaker->canAttempt($endpoint));
    }

    #[Test]
    public function five_consecutive_failures_open_the_circuit(): void
    {
        $endpoint = $this->makeEndpoint(['circuit_state' => CircuitState::Closed]);

        for ($i = 0; $i < 5; $i++) {
            $this->breaker->recordFailure($endpoint);
            $endpoint->refresh();
        }

        $this->assertEquals(CircuitState::Open, $endpoint->circuit_state);
        $this->assertFalse($this->breaker->canAttempt($endpoint));
    }

    #[Test]
    public function success_in_half_open_closes_the_circuit(): void
    {
        $endpoint = $this->makeEndpoint([
            'circuit_state'         => CircuitState::HalfOpen,
            'circuit_failure_count' => 5,
        ]);

        $this->breaker->recordSuccess($endpoint);
        $endpoint->refresh();

        $this->assertEquals(CircuitState::Closed, $endpoint->circuit_state);
        $this->assertSame(0, $endpoint->circuit_failure_count);
    }

    #[Test]
    public function success_resets_failure_count(): void
    {
        $endpoint = $this->makeEndpoint([
            'circuit_state'         => CircuitState::Closed,
            'circuit_failure_count' => 3,
        ]);

        $this->breaker->recordSuccess($endpoint);
        $endpoint->refresh();

        $this->assertSame(0, $endpoint->circuit_failure_count);
    }

    private function makeEndpoint(array $attributes = []): WebhookEndpoint
    {
        return WebhookEndpoint::create(array_merge([
            'url'    => 'https://example.com/webhook',
            'secret' => 'test_secret',
            'events' => ['payment.*'],
        ], $attributes));
    }
}
