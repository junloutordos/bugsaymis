<?php

namespace App\Http\Controllers\Calendar;

use App\Http\Controllers\Controller;
use App\Http\Requests\Calendar\CalendarEventRequest;
use App\Models\Calendar\CalendarEvent;
use App\Services\Calendar\PersonalCalendarService;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        return Inertia::render('Calendar/Index', [
            'googleEnabled' => $enabled,
            'googleStatus' => ! $enabled ? 'unavailable' : ($connection?->status ?? 'not_connected'),
            'googleLastSyncedAt' => $connection?->last_synced_at?->toIso8601String(),
            'readOnly' => $this->impersonation->isActive($request),
        ]);
    }

    public function store(CalendarEventRequest $request): JsonResponse
    {
        $this->guardWrites($request);

        $event = $this->calendar->create($request->user(), $request->validated());

        return response()->json(['event' => $event], 201);
    }

    public function update(CalendarEventRequest $request, int $event): JsonResponse
    {
        $this->guardWrites($request);

        $model = $this->owned($request, $event);

        return response()->json(['event' => $this->calendar->update($model, $request->validated())]);
    }

    public function destroy(Request $request, int $event): JsonResponse
    {
        $this->guardWrites($request);

        $this->calendar->delete($this->owned($request, $event));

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
