<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Models\Lead;
use App\Models\LeadSource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StatsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $customerId = $request->user()->customer_id;
        $thirtyDaysAgo = now()->subDays(30);

        $totalLeads = Lead::where('customer_id', $customerId)->count();
        $todayLeads = Lead::where('customer_id', $customerId)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();
        $last30DaysLeads = Lead::where('customer_id', $customerId)
            ->where('created_at', '>=', $thirtyDaysAgo)
            ->count();
        $failedDeliveries = Delivery::where('customer_id', $customerId)
            ->whereIn('status', ['failed', 'dead'])
            ->count();
        $sourcesCount = LeadSource::where('customer_id', $customerId)->count();

        $bySource = Lead::where('customer_id', $customerId)
            ->where('created_at', '>=', $thirtyDaysAgo)
            ->select('source_type', DB::raw('COUNT(*) as count'))
            ->groupBy('source_type')
            ->orderByDesc('count')
            ->get()
            ->map(fn ($row) => [
                'source_type' => $row->source_type,
                'count' => (int) $row->count,
            ])
            ->values();

        $recentLeads = Lead::with('source:id,name,source_type,integration_mode')
            ->where('customer_id', $customerId)
            ->latest('id')
            ->limit(8)
            ->get();

        return response()->json([
            'total_leads' => $totalLeads,
            'today_leads' => $todayLeads,
            'last_30_days_leads' => $last30DaysLeads,
            'failed_deliveries' => $failedDeliveries,
            'sources_count' => $sourcesCount,
            'by_source' => $bySource,
            'recent_leads' => $recentLeads,
        ]);
    }
}
