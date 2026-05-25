<?php

namespace App\Console\Commands;

use App\Domain\Ledger\Services\LedgerService;
use App\Services\PaymentOrchestrator;
use Illuminate\Console\Command;

class SimulatePayment extends Command
{
    protected $signature   = 'vaultledger:simulate-payment {--amount=5000 : Amount in cents} {--currency=USD}';
    protected $description = 'Simulate a full payment lifecycle: create → authorize → capture → partial refund';

    public function handle(PaymentOrchestrator $orchestrator, LedgerService $ledger): int
    {
        $amount   = (int) $this->option('amount');
        $currency = strtoupper($this->option('currency'));

        $ledger->ensureSystemAccounts();

        $this->newLine();
        $this->info('=== VaultLedger Payment Simulation ===');
        $this->newLine();

        // ── Step 1: Create
        $this->line('<fg=cyan>[1] Creating payment...</>');
        $payment = $orchestrator->createPayment([
            'amount'         => $amount,
            'currency'       => $currency,
            'payment_method' => 'card',
            'description'    => 'Demo purchase via simulate command',
        ]);
        $this->printPayment($payment->toArray());

        // ── Step 2: Authorize
        $this->newLine();
        $this->line('<fg=cyan>[2] Authorizing payment...</>');
        $payment = $orchestrator->authorizePayment($payment->fresh());
        $this->printPayment($payment->toArray());

        if ($payment->status->value === 'failed') {
            $this->warn('Payment was declined by the simulated gateway. Try a different amount.');
            return self::FAILURE;
        }

        if ($payment->three_d_secure_status === 'pending') {
            $this->warn('3D Secure required. Simulating successful authentication...');
            $payment = $orchestrator->confirm3DSecure($payment->fresh(), true);
            $this->printPayment($payment->toArray());
        }

        // ── Step 3: Capture (partial — 80% of authorized amount)
        $captureAmount = (int) ($payment->authorized_amount * 0.8);
        $this->newLine();
        $this->line("<fg=cyan>[3] Capturing {$captureAmount} cents ({$currency})...</>");
        $payment = $orchestrator->capturePayment($payment->fresh(), $captureAmount);
        $this->printPayment($payment->toArray());

        // ── Step 4: Partial refund (50% of captured)
        $refundAmount = (int) ($captureAmount * 0.5);
        $this->newLine();
        $this->line("<fg=cyan>[4] Partially refunding {$refundAmount} cents...</>");
        $payment = $orchestrator->refundPayment($payment->fresh(), $refundAmount);
        $this->printPayment($payment->toArray());

        // ── Show event history
        $this->newLine();
        $this->info('=== Event History ===');
        $events = $payment->events()->get();
        foreach ($events as $event) {
            $ts = $event->created_at->format('H:i:s');
            $this->line("  [{$ts}] <fg=yellow>{$event->type}</>");
        }

        // ── Show ledger balances
        $this->newLine();
        $this->info('=== Ledger Balances (USD) ===');
        $balances = $ledger->getAllBalances($currency);
        $rows = array_map(fn ($b) => [
            $b['account'],
            $b['name'],
            $b['type'],
            $b['balance']['currency'] . ' ' . number_format($b['balance']['amount'] / 100, 2),
        ], $balances);
        $this->table(['Code', 'Name', 'Type', 'Balance'], $rows);

        $this->newLine();
        $this->info('Projection consistency: ' . ($this->verifyProjection($payment->fresh()) ? '✓ OK' : '✗ MISMATCH'));
        $this->newLine();

        return self::SUCCESS;
    }

    private function printPayment(array $data): void
    {
        $fields = [
            'id', 'status', 'amount', 'currency',
            'authorized_amount', 'captured_amount', 'refunded_amount',
        ];

        foreach ($fields as $field) {
            if (isset($data[$field])) {
                $this->line("    <fg=gray>{$field}:</> {$data[$field]}");
            }
        }
    }

    private function verifyProjection(\App\Models\Payment $payment): bool
    {
        return app(\App\Services\EventProjector::class)->verifyProjection($payment);
    }
}
