<?php

namespace App\Console\Commands;

use App\Domain\Ledger\Services\LedgerService;
use Illuminate\Console\Command;

class SeedLedgerAccounts extends Command
{
    protected $signature   = 'vaultledger:seed-accounts';
    protected $description = 'Seed the system ledger accounts (idempotent)';

    public function handle(LedgerService $ledger): int
    {
        $ledger->ensureSystemAccounts();
        $this->info('System ledger accounts seeded successfully.');
        return self::SUCCESS;
    }
}
