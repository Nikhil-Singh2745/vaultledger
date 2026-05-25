<?php

namespace App\Console\Commands;

use App\Domain\Webhook\Enums\DeliveryStatus;
use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use Illuminate\Console\Command;

class RetryDeadLetters extends Command
{
    protected $signature   = 'vaultledger:retry-dead-letters {--endpoint= : ULID of a specific endpoint}';
    protected $description = 'Re-queue dead-lettered webhook deliveries for retry';

    public function handle(): int
    {
        $query = WebhookDelivery::where('status', DeliveryStatus::DeadLetter)
            ->with('endpoint');

        if ($endpointId = $this->option('endpoint')) {
            $query->where('endpoint_id', $endpointId);
        }

        $deliveries = $query->get();

        if ($deliveries->isEmpty()) {
            $this->info('No dead-lettered deliveries found.');
            return self::SUCCESS;
        }

        $count = 0;

        foreach ($deliveries as $delivery) {
            $delivery->update([
                'status'           => DeliveryStatus::Pending,
                'attempt_count'    => 0,
                'dead_lettered_at' => null,
                'next_retry_at'    => null,
                'last_error'       => null,
            ]);

            DeliverWebhookJob::dispatch(
                $delivery->endpoint,
                $delivery->event_type,
                $delivery->payload,
                $delivery->id,
            );

            $count++;
        }

        $this->info("Re-queued {$count} delivery(-ies) for retry.");
        return self::SUCCESS;
    }
}
