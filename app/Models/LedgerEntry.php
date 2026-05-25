<?php

namespace App\Models;

use App\Domain\Ledger\Enums\EntryType;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use RuntimeException;

class LedgerEntry extends Model
{
    use HasUlids;

    const UPDATED_AT = null;

    protected $fillable = [
        'transaction_id',
        'account_id',
        'type',
        'amount',
        'currency',
        'description',
        'reference_type',
        'reference_id',
    ];

    protected $casts = [
        'type'   => EntryType::class,
        'amount' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new RuntimeException("Ledger entries are immutable and cannot be updated.");
        });

        static::deleting(function (): void {
            throw new RuntimeException("Ledger entries are immutable and cannot be deleted.");
        });
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo('reference', 'reference_type', 'reference_id');
    }
}
