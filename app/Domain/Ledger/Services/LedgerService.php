<?php

namespace App\Domain\Ledger\Services;

use App\Domain\Ledger\Enums\AccountType;
use App\Domain\Ledger\Enums\EntryType;
use App\Domain\Payment\ValueObjects\Money;
use App\Exceptions\UnbalancedTransactionException;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LedgerService
{
    private const PLATFORM_FEE_RATE  = 0.029; // 2.9%
    private const PLATFORM_FEE_FIXED = 30;    // $0.30 in cents

    /**
     * System accounts:
     *
     * gateway_clearing (ASSET):   Authorization holds at the gateway (pre-settlement)
     * operating_cash   (ASSET):   Settled cash in processor bank
     * customer_funds   (LIABILITY): Liability to customers while funds are held on auth
     * merchant_payable (LIABILITY): Amounts settled and owed to merchants (net of fee)
     * platform_revenue (REVENUE):  Platform fee income earned on captures
     * refund_payable   (LIABILITY): Refunds owed back to customers
     */
    private const SYSTEM_ACCOUNTS = [
        'gateway_clearing' => ['name' => 'Gateway Auth Clearing',    'type' => AccountType::Asset],
        'operating_cash'   => ['name' => 'Operating Cash',           'type' => AccountType::Asset],
        'customer_funds'   => ['name' => 'Customer Funds Held',      'type' => AccountType::Liability],
        'merchant_payable' => ['name' => 'Merchant Payable',         'type' => AccountType::Liability],
        'platform_revenue' => ['name' => 'Platform Fee Revenue',     'type' => AccountType::Revenue],
        'refund_payable'   => ['name' => 'Refund Payable',           'type' => AccountType::Liability],
    ];

    private array $accountCache = [];

    public function ensureSystemAccounts(): void
    {
        foreach (self::SYSTEM_ACCOUNTS as $code => $config) {
            LedgerAccount::firstOrCreate(
                ['code' => $code],
                [
                    'name'      => $config['name'],
                    'type'      => $config['type'],
                    'is_system' => true,
                ]
            );
        }
        $this->accountCache = [];
    }

    /**
     * Records a balanced set of ledger entries as an atomic DB transaction.
     *
     * Each entry: ['account_code' => string, 'type' => EntryType, 'amount' => Money, 'description' => ?string]
     *
     * The sum of all DEBIT amounts must equal the sum of all CREDIT amounts per currency.
     * Throws UnbalancedTransactionException otherwise.
     */
    public function record(
        array $entries,
        string $description,
        ?string $referenceType = null,
        ?string $referenceId = null,
    ): string {
        $this->assertBalanced($entries);

        $transactionId = Str::ulid()->toRfc4122();

        DB::transaction(function () use ($entries, $transactionId, $description, $referenceType, $referenceId): void {
            foreach ($entries as $entry) {
                $account = $this->resolveAccount($entry['account_code']);

                LedgerEntry::create([
                    'transaction_id' => $transactionId,
                    'account_id'     => $account->id,
                    'type'           => $entry['type'],
                    'amount'         => $entry['amount']->amount,
                    'currency'       => $entry['amount']->currency,
                    'description'    => $entry['description'] ?? $description,
                    'reference_type' => $referenceType,
                    'reference_id'   => $referenceId,
                ]);
            }
        });

        return $transactionId;
    }

    /**
     * Authorization hold.
     * Debit: gateway_clearing (ASSET increases — gateway holds $X for us)
     * Credit: customer_funds  (LIABILITY increases — we owe $X back if not captured)
     */
    public function recordAuthorization(Payment $payment): string
    {
        $amount = $payment->toMoney();

        return $this->record(
            [
                ['account_code' => 'gateway_clearing', 'type' => EntryType::Debit,  'amount' => $amount],
                ['account_code' => 'customer_funds',   'type' => EntryType::Credit, 'amount' => $amount],
            ],
            "Authorization hold — {$payment->external_id}",
            'payment', $payment->id,
        );
    }

    /**
     * Capture: two balanced transactions.
     *
     * T1 — Settlement (gateway releases funds to operating cash):
     *   Debit:  operating_cash   (ASSET increases — cash received)
     *   Credit: gateway_clearing (ASSET decreases — hold released)
     *
     * T2 — Distribute (allocate between merchant and platform):
     *   Debit:  customer_funds  (LIABILITY decreases — no longer owed back to customer)
     *   Credit: merchant_payable (LIABILITY increases — owed to merchant, net of fee)
     *   Credit: platform_revenue (REVENUE increases — platform fee earned)
     *
     * @return string[] [settlement_tx_id, distribution_tx_id]
     */
    public function recordCapture(Payment $payment, Money $captureAmount): array
    {
        $fee = $this->calculateFee($captureAmount);
        $net = $captureAmount->subtract($fee);

        $settlementTx = $this->record(
            [
                ['account_code' => 'operating_cash',   'type' => EntryType::Debit,  'amount' => $captureAmount],
                ['account_code' => 'gateway_clearing', 'type' => EntryType::Credit, 'amount' => $captureAmount],
            ],
            "Gateway settlement — {$payment->external_id}",
            'payment', $payment->id,
        );

        $distributionTx = $this->record(
            [
                ['account_code' => 'customer_funds',   'type' => EntryType::Debit,  'amount' => $captureAmount],
                ['account_code' => 'merchant_payable', 'type' => EntryType::Credit, 'amount' => $net],
                ['account_code' => 'platform_revenue', 'type' => EntryType::Credit, 'amount' => $fee],
            ],
            "Distribute capture: net={$net}, fee={$fee} — {$payment->external_id}",
            'payment', $payment->id,
        );

        return [$settlementTx, $distributionTx];
    }

    /**
     * Refund: move from merchant_payable to refund_payable.
     * Debit:  merchant_payable (LIABILITY decreases — merchant gives back)
     * Credit: refund_payable   (LIABILITY increases — owed to customer as refund)
     */
    public function recordRefund(Payment $payment, Money $refundAmount): string
    {
        return $this->record(
            [
                ['account_code' => 'merchant_payable', 'type' => EntryType::Debit,  'amount' => $refundAmount],
                ['account_code' => 'refund_payable',   'type' => EntryType::Credit, 'amount' => $refundAmount],
            ],
            "Refund — {$payment->external_id}",
            'payment', $payment->id,
        );
    }

    /**
     * Cancelation reverses the authorization hold.
     * Debit:  customer_funds   (LIABILITY decreases — no longer holding for customer)
     * Credit: gateway_clearing (ASSET decreases — auth void, gateway releases hold)
     */
    public function recordCancelation(Payment $payment): string
    {
        $amount = Money::of($payment->authorized_amount, $payment->currency);

        if ($amount->isZero()) {
            return '';
        }

        return $this->record(
            [
                ['account_code' => 'customer_funds',   'type' => EntryType::Debit,  'amount' => $amount],
                ['account_code' => 'gateway_clearing', 'type' => EntryType::Credit, 'amount' => $amount],
            ],
            "Void authorization — {$payment->external_id}",
            'payment', $payment->id,
        );
    }

    public function getBalance(string $accountCode, string $currency = 'USD'): Money
    {
        return $this->resolveAccount($accountCode)->balance($currency);
    }

    public function getAllBalances(string $currency = 'USD'): array
    {
        $balances = [];

        foreach (LedgerAccount::all() as $account) {
            $balances[$account->code] = [
                'account' => $account->code,
                'name'    => $account->name,
                'type'    => $account->type->value,
                'balance' => $account->balance($currency)->toArray(),
            ];
        }

        return $balances;
    }

    public function calculateFee(Money $amount): Money
    {
        $pct   = (int) round($amount->amount * self::PLATFORM_FEE_RATE);
        $fixed = self::PLATFORM_FEE_FIXED;
        return Money::of($pct + $fixed, $amount->currency);
    }

    private function resolveAccount(string $code): LedgerAccount
    {
        if (!isset($this->accountCache[$code])) {
            $this->accountCache[$code] = LedgerAccount::where('code', $code)->firstOrFail();
        }

        return $this->accountCache[$code];
    }

    private function assertBalanced(array $entries): void
    {
        $totals = [];

        foreach ($entries as $entry) {
            $cur = $entry['amount']->currency;
            $totals[$cur] ??= ['debit' => 0, 'credit' => 0];

            if ($entry['type'] === EntryType::Debit) {
                $totals[$cur]['debit'] += $entry['amount']->amount;
            } else {
                $totals[$cur]['credit'] += $entry['amount']->amount;
            }
        }

        foreach ($totals as $currency => $sides) {
            if ($sides['debit'] !== $sides['credit']) {
                throw new UnbalancedTransactionException($sides['debit'], $sides['credit'], $currency);
            }
        }
    }
}
