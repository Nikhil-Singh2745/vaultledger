<?php

namespace Tests\Feature\Api\V1;

use App\Domain\Ledger\Services\LedgerService;
use App\Domain\Payment\Enums\PaymentState;
use App\Models\Payment;
use App\Services\EventProjector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PaymentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(LedgerService::class)->ensureSystemAccounts();
    }

    #[Test]
    public function it_creates_a_payment(): void
    {
        $response = $this->postJson('/api/v1/payments', [
            'amount'         => 5000,
            'currency'       => 'usd',
            'payment_method' => 'card',
            'description'    => 'Test payment',
        ]);

        $response->assertStatus(201)
            ->assertJsonFragment(['object' => 'payment', 'status' => 'created'])
            ->assertJsonPath('amount', 5000)
            ->assertJsonPath('currency', 'usd');

        $this->assertStringStartsWith('pay_', $response->json('id'));
    }

    #[Test]
    public function it_validates_required_fields(): void
    {
        $this->postJson('/api/v1/payments', [])
            ->assertStatus(422);

        $this->postJson('/api/v1/payments', ['amount' => -100, 'currency' => 'usd'])
            ->assertStatus(422);
    }

    #[Test]
    public function full_lifecycle_create_authorize_capture_refund(): void
    {
        // Create
        $paymentId = $this->postJson('/api/v1/payments', [
            'amount'   => 5000,
            'currency' => 'usd',
        ])->assertStatus(201)->json('id');

        // Authorize
        $response = $this->postJson("/api/v1/payments/{$paymentId}/authorize");
        $response->assertOk()->assertJsonPath('status', 'authorized');
        $this->assertSame(5000, $response->json('authorized_amount'));

        // Capture
        $response = $this->postJson("/api/v1/payments/{$paymentId}/capture", ['amount' => 4000]);
        $response->assertOk()->assertJsonPath('status', 'captured');
        $this->assertSame(4000, $response->json('captured_amount'));

        // Partial refund
        $response = $this->postJson("/api/v1/payments/{$paymentId}/refund", ['amount' => 1000]);
        $response->assertOk()->assertJsonPath('status', 'partially_refunded');
        $this->assertSame(1000, $response->json('refunded_amount'));

        // Full refund
        $response = $this->postJson("/api/v1/payments/{$paymentId}/refund", ['amount' => 3000]);
        $response->assertOk()->assertJsonPath('status', 'refunded');
    }

    #[Test]
    public function it_records_events_at_each_lifecycle_step(): void
    {
        $paymentId = $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ])->json('id');

        $this->postJson("/api/v1/payments/{$paymentId}/authorize");
        $this->postJson("/api/v1/payments/{$paymentId}/capture");

        $events = $this->getJson("/api/v1/payments/{$paymentId}/events");
        $events->assertOk();

        $types = collect($events->json('data'))->pluck('type')->all();
        $this->assertContains('payment.created', $types);
        $this->assertContains('payment.processing', $types);
        $this->assertContains('payment.authorized', $types);
        $this->assertContains('payment.captured', $types);
    }

    #[Test]
    public function gateway_declines_amount_ending_in_66(): void
    {
        $paymentId = $this->postJson('/api/v1/payments', [
            'amount'   => 566,
            'currency' => 'usd',
        ])->json('id');

        $response = $this->postJson("/api/v1/payments/{$paymentId}/authorize");
        $response->assertOk()->assertJsonPath('status', 'failed');
    }

    #[Test]
    public function gateway_requires_3ds_for_amount_ending_in_99(): void
    {
        $paymentId = $this->postJson('/api/v1/payments', [
            'amount'   => 1099,
            'currency' => 'usd',
        ])->json('id');

        // After authorize, 3DS is pending (stays in processing)
        $response = $this->postJson("/api/v1/payments/{$paymentId}/authorize");
        $response->assertOk()->assertJsonPath('three_d_secure_status', 'pending');
    }

    #[Test]
    public function it_cannot_capture_more_than_authorized(): void
    {
        $paymentId = $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ])->json('id');

        $this->postJson("/api/v1/payments/{$paymentId}/authorize");

        $response = $this->postJson("/api/v1/payments/{$paymentId}/capture", ['amount' => 9999]);
        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'capture_amount_exceeds_authorization');
    }

    #[Test]
    public function it_cannot_refund_more_than_captured(): void
    {
        $paymentId = $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ])->json('id');

        $this->postJson("/api/v1/payments/{$paymentId}/authorize");
        $this->postJson("/api/v1/payments/{$paymentId}/capture");

        $response = $this->postJson("/api/v1/payments/{$paymentId}/refund", ['amount' => 9999]);
        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'refund_amount_exceeds_captured');
    }

    #[Test]
    public function it_can_cancel_an_authorized_payment(): void
    {
        $paymentId = $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ])->json('id');

        $this->postJson("/api/v1/payments/{$paymentId}/authorize");

        $response = $this->postJson("/api/v1/payments/{$paymentId}/cancel");
        $response->assertOk()->assertJsonPath('status', 'canceled');
    }

    #[Test]
    public function it_cannot_cancel_a_captured_payment(): void
    {
        $paymentId = $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ])->json('id');

        $this->postJson("/api/v1/payments/{$paymentId}/authorize");
        $this->postJson("/api/v1/payments/{$paymentId}/capture");

        $response = $this->postJson("/api/v1/payments/{$paymentId}/cancel");
        $response->assertStatus(422);
    }

    #[Test]
    public function ledger_is_balanced_after_full_lifecycle(): void
    {
        $paymentId = $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ])->json('id');

        $this->postJson("/api/v1/payments/{$paymentId}/authorize");
        $this->postJson("/api/v1/payments/{$paymentId}/capture");

        $balances = $this->getJson('/api/v1/ledger/balances')->json('accounts');
        $balanceMap = collect($balances)->keyBy('account');

        // After capture: gateway_clearing should be 0 (hold released)
        $this->assertSame(0, $balanceMap['gateway_clearing']['balance']['amount']);

        // operating_cash should equal capture amount
        $this->assertSame(5000, $balanceMap['operating_cash']['balance']['amount']);

        // merchant_payable + platform_revenue should sum to operating_cash
        $merchantPayable = $balanceMap['merchant_payable']['balance']['amount'];
        $platformRevenue = $balanceMap['platform_revenue']['balance']['amount'];
        $this->assertSame(5000, $merchantPayable + $platformRevenue);
    }

    #[Test]
    public function event_sourcing_projection_stays_consistent(): void
    {
        $paymentId = $this->postJson('/api/v1/payments', [
            'amount' => 5000, 'currency' => 'usd',
        ])->json('id');

        $this->postJson("/api/v1/payments/{$paymentId}/authorize");
        $this->postJson("/api/v1/payments/{$paymentId}/capture");

        $payment   = Payment::where('external_id', $paymentId)->firstOrFail();
        $projector = app(EventProjector::class);

        $this->assertTrue($projector->verifyProjection($payment));
    }

    #[Test]
    public function returns_404_for_unknown_payment(): void
    {
        $this->getJson('/api/v1/payments/pay_doesnotexist')->assertStatus(404);
    }
}
