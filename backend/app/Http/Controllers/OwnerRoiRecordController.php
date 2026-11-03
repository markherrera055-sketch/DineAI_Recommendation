<?php

namespace App\Http\Controllers;

use App\Http\Requests\RoiRecordRequest;
use App\Http\Resources\RoiRecordResource;
use App\Models\ActivityLog;
use App\Models\RoiRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * ROI records of the signed-in owner's restaurant. RoiRecordPolicy blocks records of other restaurants.
 */
class OwnerRoiRecordController extends Controller
{
    /**
     * Records newest period first, with totals across every record.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $restaurant = $request->user()->restaurant;

        abort_if($restaurant === null, Response::HTTP_CONFLICT, 'Please save your restaurant profile first.');

        $records = $restaurant->roiRecords()->orderByDesc('period_start')->orderByDesc('id')->get();
        $cost = round((float) $records->sum('campaign_cost'), 2);
        $benefit = round((float) $records->sum('attributed_benefit'), 2);

        return RoiRecordResource::collection($records)->additional([
            'summary' => [
                'records_count' => $records->count(),
                'total_campaign_cost' => $cost,
                'total_attributed_benefit' => $benefit,
                'net_benefit' => round($benefit - $cost, 2),
                'roi_percentage' => $cost > 0 ? round(($benefit - $cost) / $cost * 100, 2) : null,
            ],
            'formula' => 'ROI = (Attributed benefit − campaign cost) ÷ campaign cost × 100',
        ]);
    }

    public function store(RoiRecordRequest $request): JsonResponse
    {
        $user = $request->user();
        $restaurant = $user->restaurant;

        abort_if($restaurant === null, Response::HTTP_CONFLICT, 'Please save your restaurant profile before adding ROI records.');

        $record = $restaurant->roiRecords()->create($request->validated());

        ActivityLog::record($user, 'roi_record.created', "{$user->name} added the ROI record “{$record->title}” for {$restaurant->name}.", $restaurant);

        return (new RoiRecordResource($record))
            ->additional(['message' => 'The ROI record has been saved.'])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(RoiRecordRequest $request, RoiRecord $roiRecord): RoiRecordResource
    {
        Gate::authorize('manage', $roiRecord);

        $roiRecord->update($request->validated());

        return (new RoiRecordResource($roiRecord))->additional(['message' => 'The ROI record has been updated.']);
    }

    public function destroy(Request $request, RoiRecord $roiRecord): JsonResponse
    {
        Gate::authorize('manage', $roiRecord);

        $roiRecord->delete();

        $user = $request->user();
        ActivityLog::record($user, 'roi_record.deleted', "{$user->name} removed the ROI record “{$roiRecord->title}”.", $roiRecord->restaurant);

        return response()->json(['message' => 'The ROI record has been removed.']);
    }
}
