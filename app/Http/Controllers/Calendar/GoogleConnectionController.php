<?php

namespace App\Http\Controllers\Calendar;

use App\Http\Controllers\Controller;
use App\Jobs\Calendar\SyncGoogleCalendarJob;
use App\Services\Calendar\GoogleConnectionService;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GoogleConnectionController extends Controller
{
    public function __construct(
        private GoogleConnectionService $connections,
        private ImpersonationService $impersonation,
    ) {}

    public function connect(Request $request): RedirectResponse
    {
        $this->guard($request);

        return redirect()->away($this->connections->begin($request->user()));
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->guard($request);

        if ($request->filled('error') || ! $request->filled('code') || ! $request->filled('state')) {
            return $this->failed('Google connection unavailable — access was not granted.');
        }

        try {
            $this->connections->complete($request->user(), (string) $request->query('state'), (string) $request->query('code'));
        } catch (\DomainException $e) {
            return $this->failed($e->getMessage());
        } catch (\Throwable $e) {
            logger()->warning('Google calendar connect failed', ['user_id' => $request->user()->id, 'error' => $e->getMessage()]);

            return $this->failed('Google connection unavailable. Please try again later.');
        }

        return redirect()->route('calendar.index')->with('success', 'Google Calendar connected.');
    }

    public function disconnect(Request $request): JsonResponse
    {
        $this->guard($request);
        $this->connections->disconnect($request->user());

        return response()->json(['status' => 'disconnected']);
    }

    public function sync(Request $request): JsonResponse
    {
        $this->guard($request);
        SyncGoogleCalendarJob::dispatch($request->user()->id);

        return response()->json(['status' => 'queued'], 202);
    }

    private function failed(string $message): RedirectResponse
    {
        return redirect()->route('calendar.index')->with('error', $message);
    }

    private function guard(Request $request): void
    {
        abort_unless(config('services.google_calendar.enabled'), 404);
        abort_if($this->impersonation->isActive($request), 403, 'Not available while viewing as another user.');
    }
}
