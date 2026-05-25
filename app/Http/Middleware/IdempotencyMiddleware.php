<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class IdempotencyMiddleware
{
    /**
     * Intercepts POST/PUT/PATCH requests that include an Idempotency-Key header.
     *
     * Algorithm:
     *  1. If no header → pass through (idempotency is optional)
     *  2. Build fingerprint = sha256(METHOD|PATH|body)
     *  3. Found + completed + same fingerprint → replay cached response
     *  4. Found + completed + different fingerprint → 422 (key reuse with different request)
     *  5. Found + locked → 409 (request in progress)
     *  6. Found + expired → delete and treat as new
     *  7. New → INSERT (unique constraint prevents races), lock, execute, cache, complete
     *  8. Exception during execution → unlock (allow retry), re-throw
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!in_array($request->method(), ['POST', 'PUT', 'PATCH'], true)) {
            return $next($request);
        }

        $key = $request->header('Idempotency-Key');

        if (empty($key)) {
            return $next($request);
        }

        $fingerprint = hash('sha256', $request->method() . '|' . $request->path() . '|' . $request->getContent());

        $record = IdempotencyKey::where('key', $key)->first();

        if ($record !== null) {
            // Prune expired records transparently
            if ($record->isExpired()) {
                $record->forceDelete();
                $record = null;
            } elseif ($record->isCompleted()) {
                if ($record->request_fingerprint !== $fingerprint) {
                    return response()->json([
                        'error' => [
                            'type'    => 'invalid_request_error',
                            'code'    => 'idempotency_key_reuse',
                            'message' => 'This idempotency key was used with a different request body or endpoint.',
                            'param'   => null,
                        ],
                    ], 422);
                }

                // Replay the cached response
                return response()
                    ->json($record->response_body, $record->response_status)
                    ->withHeaders($record->response_headers ?? []);
            } elseif ($record->isLocked()) {
                return response()->json([
                    'error' => [
                        'type'    => 'invalid_request_error',
                        'code'    => 'idempotency_key_in_progress',
                        'message' => 'A request with this idempotency key is currently being processed. Retry after a moment.',
                        'param'   => null,
                    ],
                ], 409);
            }
        }

        // Atomically claim the key via INSERT; unique constraint handles concurrent races
        try {
            $record = IdempotencyKey::create([
                'key'                 => $key,
                'request_fingerprint' => $fingerprint,
                'locked_at'           => now(),
                'expires_at'          => now()->addHours(24),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Race condition: another request just inserted this key
            // Re-enter the middleware to read the newly created record
            return $this->handle($request, $next);
        }

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            // Unlock so the client can retry
            $record->update(['locked_at' => null]);
            throw $e;
        }

        // Cache the response and mark completed
        $record->update([
            'response_status'  => $response->getStatusCode(),
            'response_headers' => collect($response->headers->all())
                ->map(fn ($values) => $values[0] ?? null)
                ->except(['date', 'x-ratelimit-limit', 'x-ratelimit-remaining'])
                ->toArray(),
            'response_body'    => json_decode($response->getContent(), true),
            'completed_at'     => now(),
        ]);

        return $response;
    }
}
