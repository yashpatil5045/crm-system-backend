<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeadController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $customerId = $request->user()->customer_id;

        $query = Lead::with('source:id,name,source_type,integration_mode')
            ->where('customer_id', $customerId);

        if ($search = trim((string) $request->query('q', ''))) {
            $query->where(function ($q) use ($search) {
                $like = '%'.$search.'%';
                $q->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone_e164', 'like', $like)
                    ->orWhere('external_lead_id', 'like', $like);
            });
        }

        if ($sourceType = trim((string) $request->query('source_type', ''))) {
            $query->where('source_type', $sourceType);
        }

        if ($stage = trim((string) $request->query('stage', ''))) {
            $query->where('stage', $stage);
        }

        if ($from = trim((string) $request->query('from', ''))) {
            $query->where('created_at', '>=', Carbon::parse($from)->startOfDay());
        }

        if ($to = trim((string) $request->query('to', ''))) {
            $query->where('created_at', '<=', Carbon::parse($to)->endOfDay());
        }

        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        return response()->json(
            $query->latest('id')->paginate($perPage)
        );
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $lead = Lead::with(['source', 'deliveries.destination:id,name,url'])
            ->where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        return response()->json($lead);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $lead = Lead::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        $validated = $request->validate([
            'stage' => ['sometimes', 'string', 'max:32'],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'phone_e164' => ['sometimes', 'nullable', 'string', 'max:32'],
            'data' => ['sometimes', 'array'],
        ]);

        if (array_key_exists('phone', $validated) || array_key_exists('phone_e164', $validated)) {
            $rawPhone = $validated['phone_e164'] ?? $validated['phone'] ?? null;
            $validated['phone_e164'] = Lead::phone($rawPhone);
            unset($validated['phone']);
        }

        $lead->update($validated);

        return response()->json(
            $lead->fresh(['source', 'deliveries.destination:id,name,url'])
        );
    }
}
