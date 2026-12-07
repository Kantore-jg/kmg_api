<?php

namespace App\Http\Controllers\API\V1;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\MarketActivityResource;
use App\Services\MarketActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class MarketActivityController extends Controller
{
    public function __construct(private MarketActivityService $activityService) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'market_id' => ['nullable', 'integer', 'exists:markets,id'],
            'category' => ['nullable', 'in:payments,assignments'],
            'event_type' => ['nullable', 'in:rent.submitted,rent.approved,rent.rejected,place.assigned,place.mutated,place.unassigned,place.maintenance'],
        ]);
        $filters['from'] = Carbon::createFromFormat('Y-m-d', $filters['from'], 'Africa/Bujumbura')
            ->startOfDay()->utc()->toDateTimeString();
        $filters['to'] = Carbon::createFromFormat('Y-m-d', $filters['to'], 'Africa/Bujumbura')
            ->endOfDay()->utc()->toDateTimeString();

        $activities = $this->activityService->list(
            $filters,
            $request->user(),
            min((int) $request->get('per_page', 100), 200),
        );

        return ApiResponse::success(MarketActivityResource::collection($activities));
    }
}
