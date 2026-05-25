<?php

namespace Tests\Unit\Domain\Ledger;

use App\Domain\Ledger\Enums\EntryType;
use App\Domain\Ledger\Services\LedgerService;
use App\Domain\Payment\ValueObjects\Money;
use App\Exceptions\UnbalancedTransactionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LedgerServiceTest extends TestCase
{
    use RefreshDatabase;

    private LedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ledger = new LedgerService();
        $this->ledger->ensureSystemAccounts();
    }

    #[Test]
    public function it_records_a_balanced_transaction(): void
    {
        $amount = Money::of(5000, 'USD');

        $txId = $this->ledger->record(
            [
                ['account_code' => 'gateway_clearing', 'type' => EntryType::Debit,  'amount' => $amount],
                ['account_code' => 'customer_funds',   'type' => EntryType::Credit, 'amount' => $amount],
            ],
            'Test authorization'
        );

        $this->assertNotEmpty($txId);

        // Both entries should share the transaction_id
        $entries = \App\Models\LedgerEntry::where('transaction_id', $txId)->get();
        $this->assertCount(2, $entries);
    }

    #[Test]
    public function it_throws_on_unbalanced_transaction(): void
    {
        $this->expectException(UnbalancedTransactionException::class);

        $this->ledger->record(
            [
                ['account_code' => 'gateway_clearing', 'type' => EntryType::Debit,  'amount' => Money::of(5000, 'USD')],
                ['account_code' => 'customer_funds',   'type' => EntryType::Credit, 'amount' => Money::of(4000, 'USD')],
            ],
            'Unbalanced transaction'
        );
    }

    #[Test]
    public function gateway_clearing_balance_increases_on_authorization(): void
    {
        $amount = Money::of(5000, 'USD');

        $this->ledger->record(
            [
                ['account_code' => 'gateway_clearing', 'type' => EntryType::Debit,  'amount' => $amount],
                ['account_code' => 'customer_funds',   'type' => EntryType::Credit, 'amount' => $amount],
            ],
            'Auth hold'
        );

        $balance = $this->ledger->getBalance('gateway_clearing', 'USD');
        $this->assertSame(5000, $balance->amount); // ASSET debit increases balance
    }

    #[Test]
    public function customer_funds_balance_increases_on_authorization(): void
    {
        $amount = Money::of(5000, 'USD');

        $this->ledger->record(
            [
                ['account_code' => 'gateway_clearing', 'type' => EntryType::Debit,  'amount' => $amount],
                ['account_code' => 'customer_funds',   'type' => EntryType::Credit, 'amount' => $amount],
            ],
            'Auth hold'
        );

        $balance = $this->ledger->getBalance('customer_funds', 'USD');
        $this->assertSame(5000, $balance->amount); // LIABILITY credit increases balance
    }

    #[Test]
    public function fee_calculation_applies_percentage_plus_fixed(): void
    {
        $fee = $this->ledger->calculateFee(Money::of(5000, 'USD'));

        // 2.9% of 5000 = 145, plus 30 fixed = 175
        $this->assertSame(175, $fee->amount);
    }

    #[Test]
    public function fee_calculation_for_small_amount(): void
    {
        $fee = $this->ledger->calculateFee(Money::of(100, 'USD'));

        // 2.9% of 100 = 3, plus 30 fixed = 33
        $this->assertSame(33, $fee->amount);
    }

    #[Test]
    public function ledger_entries_are_immutable(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/immutable/');

        $amount = Money::of(100, 'USD');
        $this->ledger->record(
            [
                ['account_code' => 'gateway_clearing', 'type' => EntryType::Debit,  'amount' => $amount],
                ['account_code' => 'customer_funds',   'type' => EntryType::Credit, 'amount' => $amount],
            ],
            'Test'
        );

        $entry = \App\Models\LedgerEntry::first();
        $entry->amount = 9999;
        $entry->save();
    }

    #[Test]
    public function get_all_balances_returns_all_accounts(): void
    {
        $balances = $this->ledger->getAllBalances('USD');

        $this->assertArrayHasKey('gateway_clearing', $balances);
        $this->assertArrayHasKey('customer_funds', $balances);
        $this->assertArrayHasKey('merchant_payable', $balances);
        $this->assertArrayHasKey('platform_revenue', $balances);
    }
}
