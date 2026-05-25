<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WebhookEndpoint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class WebhookEndpointController extends Controller
{
    public function index(): JsonResponse
    {
        $endpoints = WebhookEndpoint::paginate(20);

        return response()->json([
            'object'      => 'list',
            'data'        => $endpoints->items(),
            'total_count' => $endpoints->total(),
            'has_more'    => $endpoints->hasMorePages(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'url'         => ['required', 'url', 'max:2048'],
            'events'      => ['required', 'array', 'min:1'],
            'events.*'    => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $secret = 'whsec_' . Str::random(32);

        $endpoint = WebhookEndpoint::create([
            'url'         => $data['url'],
            'secret'      => $secret,
            'events'      => $data['events'],
            'description' => $data['description'] ?? null,
            'is_active'   => true,
        ]);

        return response()->json([
            'id'          => $endpoint->id,
            'object'      => 'webhook_endpoint',
            'url'         => $endpoint->url,
            'events'      => $endpoint->events,
            'description' => $endpoint->description,
            'is_active'   => $endpoint->is_active,
            'secret'      => $secret, // Only shown once
            'created_at'  => $endpoint->created_at?->timestamp,
        ], 201);
    }

    public function destroy(WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $webhookEndpoint->update(['is_active' => false]);

        return response()->json([
            'id'      => $webhookEndpoint->id,
            'object'  => 'webhook_endpoint',
            'deleted' => true,
        ]);
    }

    public function deliveries(WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $deliveries = $webhookEndpoint->deliveries()
            ->orderByDesc('created_at')
            ->paginate(20);

        return response()->json([
            'object'      => 'list',
            'data'        => $deliveries->items(),
            'total_count' => $deliveries->total(),
            'has_more'    => $deliveries->hasMorePages(),
        ]);
    }
}
