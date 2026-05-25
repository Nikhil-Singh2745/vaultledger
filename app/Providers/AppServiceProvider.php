<?php

namespace App\Providers;

use App\Domain\Ledger\Services\LedgerService;
use App\Domain\Payment\StateMachine\PaymentStateMachine;
use App\Domain\Webhook\Services\CircuitBreaker;
use App\Domain\Webhook\Services\WebhookDeliveryService;
use App\Services\EventProjector;
use App\Services\PaymentOrchestrator;
use App\Services\SimulatedGateway;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LedgerService::class);
        $this->app->singleton(EventProjector::class);
        $this->app->singleton(SimulatedGateway::class);
        $this->app->singleton(CircuitBreaker::class);
        $this->app->singleton(WebhookDeliveryService::class);
        $this->app->singleton(PaymentStateMachine::class);
        $this->app->singleton(PaymentOrchestrator::class);
    }

    public function boot(): void
    {
        //
    }
}
