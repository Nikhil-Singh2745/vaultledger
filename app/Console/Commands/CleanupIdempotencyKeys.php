<?php

namespace App\Console\Commands;

use App\Models\IdempotencyKey;
use Illuminate\Console\Command;

class CleanupIdempotencyKeys extends Command
{
    protected $signature   = 'vaultledger:cleanup-idempotency';
    protected $description = 'Delete expired idempotency keys';

    public function handle(): int
    {
        $deleted = IdempotencyKey::expired()->delete();
        $this->info("Deleted {$deleted} expired idempotency key(s).");
        return self::SUCCESS;
    }
}
