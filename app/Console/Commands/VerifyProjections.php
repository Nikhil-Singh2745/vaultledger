<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\EventProjector;
use Illuminate\Console\Command;

class VerifyProjections extends Command
{
    protected $signature   = 'vaultledger:verify-projections';
    protected $description = 'Verify event-sourcing projections are consistent with stored state';

    public function handle(EventProjector $projector): int
    {
        $payments    = Payment::all();
        $inconsistent = 0;

        foreach ($payments as $payment) {
            if (!$projector->verifyProjection($payment)) {
                $this->error("Projection mismatch: {$payment->external_id}");
                $inconsistent++;
            }
        }

        if ($inconsistent === 0) {
            $this->info("All {$payments->count()} payment projection(s) are consistent.");
        } else {
            $this->warn("{$inconsistent} payment(s) have inconsistent projections.");
        }

        return $inconsistent === 0 ? self::SUCCESS : self::FAILURE;
    }
}
