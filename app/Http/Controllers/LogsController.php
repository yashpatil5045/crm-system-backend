<?php

namespace App\Http\Controllers;

use App\Jobs\DeliverLeadJob;
use App\Models\Delivery;
use App\Models\InboundEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LogsController extends Controller
{
    public function events(Request $request): JsonResponse
    {
        $query = InboundEvent::with('leadSource:id,name,source_type')
            ->where('customer_id', $request->user()->customer_id);

        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('processing_status', $status);
        }

        if ($sourceType = trim((string) $request->query('source_type', ''))) {
            $query->where('source_type', $sourceType);
        }

        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        return response()->json(
            $query->latest('id')->paginate($perPage)
        );
    }

    public function deliveries(Request $request): JsonResponse
    {
        $query = Delivery::with([
            'lead:id,name,email,phone_e164,source_type',
            'destination:id,name,url',
        ])->where('customer_id', $request->user()->customer_id);

        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }

        if ($sourceType = trim((string) $request->query('source_type', ''))) {
            $query->whereHas('lead', fn ($q) => $q->where('source_type', $sourceType));
        }

        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        return response()->json(
            $query->latest('id')->paginate($perPage)
        );
    }

    public function retryDelivery(Request $request, int $id): JsonResponse
    {
        $delivery = Delivery::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        $delivery->update([
            'status' => 'pending',
            'error' => null,
        ]);

        DeliverLeadJob::dispatch($delivery->id);

        return response()->json([
            'message' => 'Delivery queued for retry.',
            'delivery' => $delivery->fresh([
                'lead:id,name,email,phone_e164,source_type',
                'destination:id,name,url',
            ]),
        ]);
    }

    public function replayEvent(Request $request, int $id): JsonResponse
    {
        $event = InboundEvent::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        if ($event->source_type === 'facebook') {
            FacebookController::processLeadgen($event->id);
        } else {
            WebhookController::process($event);
        }

        return response()->json([
            'message' => 'Event replayed.',
            'event' => $event->fresh('leadSource:id,name,source_type'),
        ]);
    }
}
