<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AuthEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\AuthenticationLogRequest;
use App\Http\Resources\AuthenticationLogResource;
use App\Models\AuthenticationLog;
use App\Support\CsvExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The authentication log: sign-ins, wrong passwords, lockouts, refused accounts, sign-outs
 * and API tokens, with IP address and browser. Read-only. Filters: AuthenticationLogRequest.
 */
class AuthenticationLogController extends Controller
{
    /**
     * @response 200 scenario="Filtered page" {"data": [{"id": 41, "event": "login_failed", "event_label": "Wrong password", "is_warning": true, "channel": "session", "email": "juan@example.com", "user": {"id": 12, "name": "Juan Dela Cruz", "role_label": "Customer"}, "ip_address": "203.0.113.7", "user_agent": "Mozilla/5.0", "created_at": "2026-11-22T08:00:00+00:00"}], "meta": {"current_page": 1, "last_page": 1, "per_page": 20, "total": 1}, "summary": {"today": {"login_succeeded": 4, "login_failed": 1, "locked_out": 0, "login_refused": 0}}, "events": [{"value": "login_succeeded", "label": "Signed in"}]}
     */
    public function index(AuthenticationLogRequest $request): AnonymousResourceCollection
    {
        $logs = $request->filter(AuthenticationLog::query()->with('user'))
            ->paginate($request->perPage())
            ->withQueryString();

        return AuthenticationLogResource::collection($logs)->additional([
            'summary' => ['today' => $this->todaysCounts()],
            'events' => array_map(fn (AuthEvent $event) => ['value' => $event->value, 'label' => $event->label()], AuthEvent::cases()),
        ]);
    }

    /**
     * The same filters as the list, as a CSV download (newest first unless `direction=asc`).
     */
    public function export(AuthenticationLogRequest $request): StreamedResponse
    {
        $query = $request->filter(AuthenticationLog::query()->with('user:id,name,role'));

        return CsvExport::download(
            CsvExport::filename('authentication-logs'),
            ['Date and time (PHT)', 'Event', 'Channel', 'Email', 'Account', 'Role', 'IP address', 'Browser'],
            function (callable $write) use ($query): void {
                foreach ($query->lazy(500)->take(AuthenticationLogRequest::MAX_EXPORT_ROWS) as $log) {
                    $write([
                        $log->created_at?->timezone(AuthenticationLogRequest::TIMEZONE)->format('Y-m-d H:i:s'),
                        $log->event->label(),
                        $log->channel,
                        $log->email,
                        $log->user?->name,
                        $log->user?->role->label(),
                        $log->ip_address,
                        $log->user_agent,
                    ]);
                }
            },
        );
    }

    /**
     * Today's (Philippine time) sign-in outcomes, one grouped query.
     *
     * @return array<string, int>
     */
    private function todaysCounts(): array
    {
        $since = CarbonImmutable::now(AuthenticationLogRequest::TIMEZONE)->startOfDay()->utc();
        $tracked = [AuthEvent::LoginSucceeded, AuthEvent::LoginFailed, AuthEvent::LockedOut, AuthEvent::LoginRefused];

        /** @var Collection<string, int> $counts */
        $counts = AuthenticationLog::query()
            ->where('created_at', '>=', $since)
            ->whereIn('event', array_map(fn (AuthEvent $event) => $event->value, $tracked))
            ->selectRaw('event, COUNT(*) as total')
            ->groupBy('event')
            ->pluck('total', 'event');

        return collect($tracked)->mapWithKeys(fn (AuthEvent $event) => [$event->value => (int) ($counts[$event->value] ?? 0)])->all();
    }
}
