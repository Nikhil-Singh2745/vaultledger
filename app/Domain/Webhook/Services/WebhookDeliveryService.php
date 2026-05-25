<?php

namespace App\Domain\Webhook\Services;

use App\Domain\Webhook\Enums\DeliveryStatus;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebhookDeliveryService
{
    // Exponential backoff delays in seconds: 1min, 5min, 30min, 2hr, 8hr
    private const RETRY_DELAYS = [60, 300, 1800, 7200, 28800];

    public function __construct(
        private readonly CircuitBreaker $circuitBreaker,
    ) {}

    public function attempt(WebhookDelivery $delivery): WebhookDelivery
    {
        $endpoint = $delivery->endpoint;

        $delivery->increment('attempt_count');
        $delivery->refresh();

        $timestamp       = now()->timestamp;
        $body            = json_encode($delivery->payload, JSON_UNESCAPED_SLASHES);
        $signaturePayload = $timestamp . '.' . $body;
        $signature        = hash_hmac('sha256', $signaturePayload, $endpoint->secret);

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Content-Type'            => 'application/json',
                    'X-VaultLedger-Signature' => "t={$timestamp},v1={$signature}",
                    'User-Agent'              => 'VaultLedger-Webhooks/1.0',
                ])
                ->post($endpoint->url, $delivery->payload);

            if ($response->successful()) {
                $delivery->update([
                    'status'               => DeliveryStatus::Delivered,
                    'last_response_status' => $response->status(),
                    'last_response_body'   => substr($response->body(), 0, 2000),
                    'delivered_at'         => now(),
                    'next_retry_at'        => null,
                ]);

                $this->circuitBreaker->recordSuccess($endpoint);
            } else {
                $this->handleFailure($delivery, $response->status(), $response->body());
            }
        } catch (\Throwable $e) {
            Log::warning("Webhook delivery failed for {$endpoint->url}: {$e->getMessage()}");
            $this->handleFailure($delivery, null, $e->getMessage());
        }

        return $delivery->fresh();
    }

    private function handleFailure(WebhookDelivery $delivery, ?int $statusCode, string $error): void
    {
        $endpoint = $delivery->endpoint;
        $attempt  = $delivery->attempt_count;

        $this->circuitBreaker->recordFailure($endpoint);

        $updates = [
            'last_response_status' => $statusCode,
            'last_response_body'   => substr($error, 0, 2000),
            'last_error'           => substr($error, 0, 2000),
        ];

        if ($attempt >= $delivery->max_attempts || !$this->circuitBreaker->canAttempt($endpoint)) {
            $updates['status']            = DeliveryStatus::DeadLetter;
            $updates['dead_lettered_at']  = now();
        } else {
            $updates['status']         = DeliveryStatus::Failed;
            $updates['next_retry_at']  = now()->addSeconds($this->retryDelay($attempt));
        }

        $delivery->update($updates);
    }

    public function retryDelay(int $attempt): int
    {
        $base   = self::RETRY_DELAYS[min($attempt - 1, count(self::RETRY_DELAYS) - 1)];
        $jitter = random_int(0, (int) ($base * 0.1));

        return $base + $jitter;
    }
}
