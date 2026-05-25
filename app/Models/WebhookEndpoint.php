<?php

namespace App\Models;

use App\Domain\Webhook\Enums\CircuitState;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WebhookEndpoint extends Model
{
    use HasUlids;

    protected $fillable = [
        'url',
        'secret',
        'events',
        'is_active',
        'description',
        'circuit_state',
        'circuit_failure_count',
        'circuit_last_failure_at',
        'circuit_opened_at',
    ];

    protected $casts = [
        'events'                 => 'array',
        'is_active'              => 'boolean',
        'circuit_state'          => CircuitState::class,
        'circuit_failure_count'  => 'integer',
        'circuit_last_failure_at' => 'datetime',
        'circuit_opened_at'      => 'datetime',
    ];

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'endpoint_id');
    }

    /**
     * Checks if this endpoint has subscribed to the given event type.
     * Supports wildcard patterns like "payment.*".
     */
    public function subscribesTo(string $eventType): bool
    {
        foreach ($this->events ?? [] as $pattern) {
            if ($this->matchesPattern($pattern, $eventType)) {
                return true;
            }
        }

        return false;
    }

    private function matchesPattern(string $pattern, string $eventType): bool
    {
        if ($pattern === '*') {
            return true;
        }

        if (str_ends_with($pattern, '.*')) {
            $prefix = substr($pattern, 0, -2);
            return str_starts_with($eventType, $prefix . '.');
        }

        return $pattern === $eventType;
    }
}
