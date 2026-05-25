<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class IdempotencyKey extends Model
{
    use HasUlids;

    const UPDATED_AT = null;

    protected $fillable = [
        'key',
        'request_fingerprint',
        'response_status',
        'response_headers',
        'response_body',
        'locked_at',
        'completed_at',
        'expires_at',
    ];

    protected $casts = [
        'response_headers' => 'array',
        'response_body'    => 'array',
        'locked_at'        => 'datetime',
        'completed_at'     => 'datetime',
        'expires_at'       => 'datetime',
    ];

    public function isLocked(): bool
    {
        return $this->locked_at !== null && $this->completed_at === null;
    }

    public function isCompleted(): bool
    {
        return $this->completed_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function scopeExpired($query)
    {
        return $query->where('expires_at', '<', now());
    }
}
