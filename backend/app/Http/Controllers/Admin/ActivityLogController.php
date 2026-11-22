<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ActivityLogRequest;
use App\Http\Resources\ActivityLogResource;
use App\Models\ActivityLog;
use App\Support\CsvExport;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The audit trail of administrative and account changes. Read-only.
 * Optional filters (ActivityLogRequest): search, category, from, to, direction, per_page.
 */
class ActivityLogController extends Controller
{
    public function index(ActivityLogRequest $request): AnonymousResourceCollection
    {
        $logs = $request->filter(ActivityLog::query()->with('actor'))
            ->paginate($request->perPage())
            ->withQueryString();

        return ActivityLogResource::collection($logs)->additional([
            'categories' => $this->categories(),
        ]);
    }

    /**
     * The same filters as the list, as a CSV download.
     */
    public function export(ActivityLogRequest $request): StreamedResponse
    {
        $query = $request->filter(ActivityLog::query()->with('actor:id,name,email,role'));

        return CsvExport::download(
            CsvExport::filename('activity-logs'),
            ['Date and time (PHT)', 'Action', 'Description', 'Performed by', 'Role', 'Reason'],
            function (callable $write) use ($query): void {
                foreach ($query->lazy(500)->take(ActivityLogRequest::MAX_EXPORT_ROWS) as $log) {
                    $write([
                        $log->created_at?->timezone(ActivityLogRequest::TIMEZONE)->format('Y-m-d H:i:s'),
                        $log->action,
                        $log->description,
                        $log->actor?->name ?? 'System',
                        $log->actor?->role->label(),
                        $log->properties['reason'] ?? null,
                    ]);
                }
            },
        );
    }

    /**
     * The action categories present in the log, for the filter menu.
     *
     * @return list<array{value: string, label: string}>
     */
    private function categories(): array
    {
        return ActivityLog::query()->distinct()->pluck('action')
            ->map(fn (string $action) => Str::before($action, '.'))
            ->unique()
            ->sort()
            ->values()
            ->map(fn (string $category) => ['value' => $category, 'label' => Str::of($category)->replace('_', ' ')->title()->toString()])
            ->all();
    }
}
