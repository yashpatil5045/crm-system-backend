<?php

namespace App\Http\Controllers;

use App\Models\Destination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DestinationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $destinations = Destination::where('customer_id', $request->user()->customer_id)
            ->latest('id')
            ->get();

        return response()->json($destinations);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'url' => ['required', 'url', 'max:1000'],
            'type' => ['nullable', 'in:webhook'],
            'auth' => ['nullable', 'array'],
            'filters' => ['nullable', 'array'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $destination = Destination::create([
            'customer_id' => $request->user()->customer_id,
            'type' => $validated['type'] ?? 'webhook',
            'name' => trim($validated['name']),
            'url' => trim($validated['url']),
            'auth' => $validated['auth'] ?? null,
            'signing_secret' => Str::random(40),
            'filters' => $validated['filters'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return response()->json($destination, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $destination = Destination::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'url' => ['sometimes', 'url', 'max:1000'],
            'auth' => ['sometimes', 'nullable', 'array'],
            'filters' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $destination->update($validated);

        return response()->json($destination->fresh());
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $destination = Destination::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        $destination->delete();

        return response()->json(['message' => 'Destination deleted.']);
    }

    public function test(Request $request, int $id): JsonResponse
    {
        $destination = Destination::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        $body = json_encode([
            'event' => 'lead.test',
            'lead' => [
                'id' => 0,
                'source_type' => 'webform',
                'source' => 'Lead Hub Test',
                'external_lead_id' => 'test-'.Str::random(8),
                'name' => 'Sample Lead',
                'email' => 'sample@example.com',
                'phone' => '+919876543210',
                'stage' => 'New',
                'data' => ['company' => 'Acme Corp'],
                'source_meta' => ['test' => true],
                'created_at' => now()->toIso8601String(),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $signature = 'sha256='.hash_hmac('sha256', (string) $body, (string) $destination->signing_secret);
        $headers = array_merge($destination->authHeaders(), [
            'Content-Type' => 'application/json',
            'X-LeadHub-Signature' => $signature,
        ]);

        try {
            $response = Http::timeout((int) config('leadhub.delivery.timeout_seconds', 15))
                ->withHeaders($headers)
                ->withBody((string) $body, 'application/json')
                ->post($destination->url);

            return response()->json([
                'ok' => $response->successful(),
                'http_status' => $response->status(),
                'response_body' => Str::limit($response->body(), 1000),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'http_status' => null,
                'error' => Str::limit($e->getMessage(), 500),
            ]);
        }
    }
}
