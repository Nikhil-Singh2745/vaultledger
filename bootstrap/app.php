<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(append: [
            \App\Http\Middleware\IdempotencyMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (\App\Exceptions\InvalidTransitionException $e, Request $request) {
            return response()->json([
                'error' => [
                    'type' => 'invalid_request_error',
                    'code' => 'invalid_state_transition',
                    'message' => $e->getMessage(),
                    'param' => null,
                ],
            ], 422);
        });

        $exceptions->render(function (\App\Exceptions\TransitionGuardException $e, Request $request) {
            return response()->json([
                'error' => [
                    'type' => 'invalid_request_error',
                    'code' => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                    'param' => null,
                ],
            ], 422);
        });

        $exceptions->render(function (\App\Exceptions\CurrencyMismatchException $e, Request $request) {
            return response()->json([
                'error' => [
                    'type' => 'invalid_request_error',
                    'code' => 'currency_mismatch',
                    'message' => $e->getMessage(),
                    'param' => 'currency',
                ],
            ], 422);
        });

        $exceptions->render(function (\App\Exceptions\UnbalancedTransactionException $e, Request $request) {
            return response()->json([
                'error' => [
                    'type' => 'api_error',
                    'code' => 'unbalanced_transaction',
                    'message' => 'An internal accounting error occurred.',
                    'param' => null,
                ],
            ], 500);
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            return response()->json([
                'error' => [
                    'type' => 'invalid_request_error',
                    'code' => 'resource_not_found',
                    'message' => 'The requested resource does not exist.',
                    'param' => null,
                ],
            ], 404);
        });
    })->create();
