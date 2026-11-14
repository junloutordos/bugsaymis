<?php

namespace App\Http\Controllers\Calendar;

use App\Http\Controllers\Controller;
use App\Http\Requests\Calendar\CalendarEventRequest;
use App\Jobs\Calendar\SyncGoogleCalendarJob;
use App\Models\Calendar\CalendarEvent;
use App\Services\Calendar\CalendarFeedService;
use App\Services\Calendar\PersonalCalendarService;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

class CalendarEventController extends Controller
{
    public function __construct(
        private PersonalCalendarService $calendar,
        private ImpersonationService $impersonation,
    ) {}

    public function page(Request $request): Response
    {
        $connection = $request->user()->calendarConnection;
        $enabled = (bool) config('services.google_calendar.enabled');

        if ($enabled && $connection?->isConnected() && ! $this->impersonation->isActive($request)) {
            // last_opened_at drives the scheduled sync; write it at most hourly, not on every page view.
            if (! $connection->last_opened_at || $connection->last_opened_at->lt(now()->subHour())) {
                $connection->forceFill(['last_opened_at' => now()])->save();
            }
            if (! $connection->last_synced_at || $connection->last_synced_at->lt(now()->subMinutes(2))) {
                SyncGoogleCalendarJob::dispatch($connection->user_id);
            }
        }

        return Inertia::render('Calendar/Index', [
            'googleEnabled' => $enabled,
            'googleStatus' => ! $enabled ? 'unavailable' : ($connection?->status ?? 'not_connected'),
            'googleLastSyncedAt' => $connection?->last_synced_at?->toIso8601String(),
            'readOnly' => $this->impersonation->isActive($request),
        ]);
    }

    public function index(Request $request, CalendarFeedService $feed): JsonResponse
    {
        $data = $request->validate([
            'start' => ['required', 'date'],
            'end' => ['required', 'date', 'after:start'],
        ]);

        $start = Carbon::parse($data['start'])->startOfDay();
        // Cap the range so a crafted request can't scan everything (same cap as the dashboard endpoint).
        $end = Carbon::parse($data['end'])->min($start->copy()->addDays(62))->endOfDay();

        return response()->json($feed->events($request->user(), $start, $end));
    }

    public function store(CalendarEventRequest $request): JsonResponse
    {
        $this->guardWrites($request);

        $event = $this->calendar->create($request->user(), $request->validated());

        return response()->json(['event' => $this->calendar->serialize($event)], 201);
    }

    public function update(CalendarEventRequest $request, int $event): JsonResponse
    {
        $this->guardWrites($request);

        $model = $this->owned($request, $event);
        abort_if($model->isRecurringInstance(), 403, 'Recurring Google events can only be edited in Google Calendar.');

        return response()->json(['event' => $this->calendar->serialize($this->calendar->update($model, $request->validated()))]);
    }

    public function destroy(Request $request, int $event): JsonResponse
    {
        $this->guardWrites($request);

        $model = $this->owned($request, $event);
        abort_if($model->isRecurringInstance(), 403, 'Recurring Google events can only be edited in Google Calendar.');

        $this->calendar->delete($model);

        return response()->json(null, 204);
    }

    private function owned(Request $request, int $id): CalendarEvent
    {
        return CalendarEvent::where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function guardWrites(Request $request): void
    {
        abort_if($this->impersonation->isActive($request), 403, 'Read-only while viewing as another user.');
    }
}
