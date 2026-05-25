<?php

namespace App\Models;

use App\Domain\Payment\Enums\PaymentMethod;
use App\Domain\Payment\Enums\PaymentState;
use App\Domain\Payment\ValueObjects\Money;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Payment extends Model
{
    use HasUlids;

    protected $fillable = [
        'external_id',
        'amount',
        'currency',
        'status',
        'payment_method',
        'description',
        'metadata',
        'authorized_amount',
        'captured_amount',
        'refunded_amount',
        'three_d_secure_status',
        'gateway_reference',
        'failure_reason',
        'canceled_at',
        'expires_at',
    ];

    protected $casts = [
        'status'           => PaymentState::class,
        'payment_method'   => PaymentMethod::class,
        'metadata'         => 'array',
        'authorized_amount' => 'integer',
        'captured_amount'  => 'integer',
        'refunded_amount'  => 'integer',
        'amount'           => 'integer',
        'canceled_at'      => 'datetime',
        'expires_at'       => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Payment $payment): void {
            if (empty($payment->external_id)) {
                $payment->external_id = 'pay_' . Str::lower(Str::random(24));
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'external_id';
    }

    public function events(): HasMany
    {
        return $this->hasMany(PaymentEvent::class)->orderBy('created_at');
    }

    public function toMoney(): Money
    {
        return Money::of($this->amount, $this->currency);
    }

    public function authorizedMoney(): Money
    {
        return Money::of($this->authorized_amount, $this->currency);
    }

    public function capturedMoney(): Money
    {
        return Money::of($this->captured_amount, $this->currency);
    }

    public function refundedMoney(): Money
    {
        return Money::of($this->refunded_amount, $this->currency);
    }

    public function remainingCapturable(): Money
    {
        return Money::of($this->authorized_amount - $this->captured_amount, $this->currency);
    }

    public function remainingRefundable(): Money
    {
        return Money::of($this->captured_amount - $this->refunded_amount, $this->currency);
    }

    public function isAuthorizationExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function toWebhookPayload(): array
    {
        return [
            'id'                    => $this->external_id,
            'object'                => 'payment',
            'amount'                => $this->amount,
            'currency'              => strtolower($this->currency),
            'status'                => $this->status->value,
            'payment_method'        => $this->payment_method?->value,
            'description'           => $this->description,
            'authorized_amount'     => $this->authorized_amount,
            'captured_amount'       => $this->captured_amount,
            'refunded_amount'       => $this->refunded_amount,
            'three_d_secure_status' => $this->three_d_secure_status,
            'gateway_reference'     => $this->gateway_reference,
            'failure_reason'        => $this->failure_reason,
            'created_at'            => $this->created_at?->timestamp,
            'canceled_at'           => $this->canceled_at?->timestamp,
        ];
    }
}
