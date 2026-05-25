<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class PaymentEvent extends Model
{
    use HasUlids;

    const UPDATED_AT = null;

    protected $fillable = [
        'payment_id',
        'type',
        'payload',
        'event_metadata',
    ];

    protected $casts = [
        'payload'        => 'array',
        'event_metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException("Payment events are immutable and cannot be updated.");
        });

        static::deleting(function (): void {
            throw new RuntimeException("Payment events are immutable and cannot be deleted.");
        });
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
