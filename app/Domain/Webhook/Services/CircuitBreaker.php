<?php

namespace App\Domain\Webhook\Services;

use App\Domain\Webhook\Enums\CircuitState;
use App\Models\WebhookEndpoint;

class CircuitBreaker
{
    private const FAILURE_THRESHOLD   = 5;
    private const COOLDOWN_SECONDS    = 1800; // 30 minutes

    public function canAttempt(WebhookEndpoint $endpoint): bool
    {
        $state = $this->resolveCurrentState($endpoint);

        return $state !== CircuitState::Open;
    }

    public function recordSuccess(WebhookEndpoint $endpoint): void
    {
        $endpoint->update([
            'circuit_state'         => CircuitState::Closed,
            'circuit_failure_count' => 0,
        ]);
    }

    public function recordFailure(WebhookEndpoint $endpoint): void
    {
        $newCount = $endpoint->circuit_failure_count + 1;
        $updates  = [
            'circuit_failure_count'  => $newCount,
            'circuit_last_failure_at' => now(),
        ];

        if ($newCount >= self::FAILURE_THRESHOLD && $endpoint->circuit_state === CircuitState::Closed) {
            $updates['circuit_state']      = CircuitState::Open;
            $updates['circuit_opened_at']  = now();
        }

        $endpoint->update($updates);
    }

    public function getState(WebhookEndpoint $endpoint): CircuitState
    {
        return $this->resolveCurrentState($endpoint);
    }

    /**
     * Resolves the effective state, applying the Open → HalfOpen auto-transition
     * when the cooldown has elapsed. Persists the transition if it occurs.
     */
    private function resolveCurrentState(WebhookEndpoint $endpoint): CircuitState
    {
        if ($endpoint->circuit_state !== CircuitState::Open) {
            return $endpoint->circuit_state;
        }

        $openedAt = $endpoint->circuit_opened_at;

        if ($openedAt !== null && $openedAt->diffInSeconds(now()) >= self::COOLDOWN_SECONDS) {
            $endpoint->update(['circuit_state' => CircuitState::HalfOpen]);
            return CircuitState::HalfOpen;
        }

        return CircuitState::Open;
    }
}
