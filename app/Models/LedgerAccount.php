<?php

namespace App\Models;

use App\Domain\Ledger\Enums\AccountType;
use App\Domain\Ledger\Enums\EntryType;
use App\Domain\Payment\ValueObjects\Money;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

class LedgerAccount extends Model
{
    use HasUlids;

    protected $fillable = [
        'code',
        'name',
        'type',
        'description',
        'is_system',
    ];

    protected $casts = [
        'type'      => AccountType::class,
        'is_system' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::deleting(function (LedgerAccount $account): void {
            if ($account->is_system) {
                throw new RuntimeException("System ledger accounts cannot be deleted.");
            }
        });
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'account_id');
    }

    public function balance(string $currency = 'USD'): Money
    {
        $currency = strtoupper($currency);

        $totals = $this->entries()
            ->where('currency', $currency)
            ->selectRaw("
                SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END) as total_debits,
                SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) as total_credits
            ")
            ->first();

        $debits  = (int) ($totals?->total_debits ?? 0);
        $credits = (int) ($totals?->total_credits ?? 0);

        // Debit-normal accounts (Asset, Expense): balance = debits - credits
        // Credit-normal accounts (Liability, Revenue): balance = credits - debits
        $amount = $this->type->isDebitNormal()
            ? $debits - $credits
            : $credits - $debits;

        return Money::of($amount, $currency);
    }
}
