<?php

namespace App\Models;

use App\Domain\Webhook\Enums\DeliveryStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebhookDelivery extends Model
{
    use HasUlids;

    protected $fillable = [
        'endpoint_id',
        'event_type',
        'payload',
        'status',
        'attempt_count',
        'max_attempts',
        'next_retry_at',
        'last_response_status',
        'last_response_body',
        'last_error',
        'delivered_at',
        'dead_lettered_at',
    ];

    protected $casts = [
        'payload'            => 'array',
        'status'             => DeliveryStatus::class,
        'attempt_count'      => 'integer',
        'max_attempts'       => 'integer',
        'next_retry_at'      => 'datetime',
        'delivered_at'       => 'datetime',
        'dead_lettered_at'   => 'datetime',
    ];

    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'endpoint_id');
    }
}
