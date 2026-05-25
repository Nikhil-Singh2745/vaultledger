<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Webhook\Enums\DeliveryStatus;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WebhookEndpointTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_registers_a_webhook_endpoint(): void
    {
        $response = $this->postJson('/api/v1/webhook-endpoints', [
            'url'         => 'https://example.com/webhook',
            'events'      => ['payment.*'],
            'description' => 'Test endpoint',
        ]);

        $response->assertStatus(201)
            ->assertJsonFragment(['object' => 'webhook_endpoint'])
            ->assertJsonPath('url', 'https://example.com/webhook');

        // Secret is only shown on creation
        $this->assertStringStartsWith('whsec_', $response->json('secret'));
    }

    #[Test]
    public function it_validates_url_format(): void
    {
        $this->postJson('/api/v1/webhook-endpoints', [
            'url'    => 'not-a-url',
            'events' => ['payment.*'],
        ])->assertStatus(422);
    }

    #[Test]
    public function it_lists_endpoints(): void
    {
        WebhookEndpoint::create(['url' => 'https://a.com/wh', 'secret' => 'sec1', 'events' => ['payment.*']]);
        WebhookEndpoint::create(['url' => 'https://b.com/wh', 'secret' => 'sec2', 'events' => ['payment.captured']]);

        $this->getJson('/api/v1/webhook-endpoints')
            ->assertOk()
            ->assertJsonPath('total_count', 2);
    }

    #[Test]
    public function it_deactivates_endpoint_on_delete(): void
    {
        $endpoint = WebhookEndpoint::create([
            'url'    => 'https://example.com/wh',
            'secret' => 'secret',
            'events' => ['payment.*'],
        ]);

        $this->deleteJson("/api/v1/webhook-endpoints/{$endpoint->id}")
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $endpoint->refresh();
        $this->assertFalse($endpoint->is_active);
    }

    #[Test]
    public function it_lists_delivery_log_for_endpoint(): void
    {
        $endpoint = WebhookEndpoint::create([
            'url'    => 'https://example.com/wh',
            'secret' => 'secret',
            'events' => ['payment.*'],
        ]);

        WebhookDelivery::create([
            'endpoint_id' => $endpoint->id,
            'event_type'  => 'payment.captured',
            'payload'     => ['id' => 'pay_abc', 'status' => 'captured'],
            'status'      => DeliveryStatus::Delivered,
        ]);

        $this->getJson("/api/v1/webhook-endpoints/{$endpoint->id}/deliveries")
            ->assertOk()
            ->assertJsonPath('total_count', 1);
    }

    #[Test]
    public function wildcard_subscription_matches_specific_events(): void
    {
        $endpoint = WebhookEndpoint::create([
            'url'    => 'https://example.com/wh',
            'secret' => 'secret',
            'events' => ['payment.*'],
        ]);

        $this->assertTrue($endpoint->subscribesTo('payment.created'));
        $this->assertTrue($endpoint->subscribesTo('payment.captured'));
        $this->assertTrue($endpoint->subscribesTo('payment.refunded'));
        $this->assertFalse($endpoint->subscribesTo('customer.created'));
    }

    #[Test]
    public function specific_event_subscription_doesnt_match_wildcard(): void
    {
        $endpoint = WebhookEndpoint::create([
            'url'    => 'https://example.com/wh',
            'secret' => 'secret',
            'events' => ['payment.captured'],
        ]);

        $this->assertTrue($endpoint->subscribesTo('payment.captured'));
        $this->assertFalse($endpoint->subscribesTo('payment.created'));
        $this->assertFalse($endpoint->subscribesTo('payment.refunded'));
    }
}
