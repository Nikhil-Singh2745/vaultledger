<?php

namespace App\Jobs;

use App\Domain\Webhook\Enums\DeliveryStatus;
use App\Domain\Webhook\Services\CircuitBreaker;
use App\Domain\Webhook\Services\WebhookDeliveryService;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DeliverWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1; // Retry scheduling is handled by the service
    public int $timeout = 30;

    public function __construct(
        public WebhookEndpoint $endpoint,
        public string $eventType,
        public array $payload,
        public ?string $deliveryId = null,
    ) {
        $this->onQueue('webhooks');
    }

    public function handle(WebhookDeliveryService $service, CircuitBreaker $breaker): void
    {
        // Check circuit before even creating the delivery record
        if (!$breaker->canAttempt($this->endpoint)) {
            $this->createOrGetDelivery()->update([
                'status'           => DeliveryStatus::DeadLetter,
                'dead_lettered_at' => now(),
                'last_error'       => 'Circuit breaker is OPEN — skipping delivery.',
            ]);
            return;
        }

        $delivery = $this->createOrGetDelivery();

        $delivery = $service->attempt($delivery);

        // If failed but not yet dead-lettered, schedule next retry
        if ($delivery->status === DeliveryStatus::Failed && $delivery->next_retry_at !== null) {
            static::dispatch(
                $this->endpoint,
                $this->eventType,
                $this->payload,
                $delivery->id,
            )->delay($delivery->next_retry_at);
        }
    }

    private function createOrGetDelivery(): WebhookDelivery
    {
        if ($this->deliveryId !== null) {
            return WebhookDelivery::findOrFail($this->deliveryId);
        }

        return WebhookDelivery::create([
            'endpoint_id' => $this->endpoint->id,
            'event_type'  => $this->eventType,
            'payload'     => $this->payload,
            'status'      => DeliveryStatus::Pending,
            'max_attempts' => 5,
        ]);
    }
}
