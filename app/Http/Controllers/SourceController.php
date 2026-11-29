<?php

namespace App\Http\Controllers;

use App\Models\LeadSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SourceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = LeadSource::with([
            'facebookPage:id,name,page_id',
            'googleAdsAccount:id,name,ads_customer_id',
        ])
            ->where('customer_id', $request->user()->customer_id)
            ->latest('id');

        if ($sourceType = trim((string) $request->query('source_type', ''))) {
            $query->where('source_type', $sourceType);
        }

        if ($mode = trim((string) $request->query('integration_mode', ''))) {
            $query->where('integration_mode', $mode);
        }

        return response()->json($query->get());
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_type' => ['required', 'in:webform,indiamart,interakt,google_ads'],
            'name' => ['required', 'string', 'max:255'],
            'field_mapping' => ['nullable', 'array'],
            'config' => ['nullable', 'array'],
            'is_active' => ['nullable', 'boolean'],
            'inbound_secret' => ['nullable', 'string', 'max:255'],
        ]);

        $secret = isset($validated['inbound_secret']) && trim((string) $validated['inbound_secret']) !== ''
            ? trim((string) $validated['inbound_secret'])
            : Str::random(32);

        $source = LeadSource::create([
            'customer_id' => $request->user()->customer_id,
            'source_type' => $validated['source_type'],
            'integration_mode' => 'webhook',
            'name' => trim($validated['name']),
            'inbound_token' => Str::random(40),
            'inbound_secret' => $secret,
            'field_mapping' => $validated['field_mapping'] ?? null,
            'config' => $validated['config'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return response()->json($source, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $source = LeadSource::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'field_mapping' => ['sometimes', 'nullable', 'array'],
            'config' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'inbound_secret' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $source->update($validated);

        return response()->json($source->fresh());
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $source = LeadSource::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        $source->delete();

        return response()->json(['message' => 'Source deleted.']);
    }
}
