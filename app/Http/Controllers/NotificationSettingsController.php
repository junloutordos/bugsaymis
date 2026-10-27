<?php

namespace App\Http\Controllers;

use App\Services\Notifications\NotificationPreferenceService as Prefs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NotificationSettingsController extends Controller
{
    public function show(Request $request): Response
    {
        abort_unless(Prefs::appliesTo($request->user()), 403);

        return Inertia::render('Profile/Notifications', Prefs::forUser($request->user()));
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(Prefs::appliesTo($user), 403);

        $data = $request->validate([
            'preferences'             => 'required|array',
            'preferences.*.category'  => 'required|string|max:40',
            'preferences.*.in_app'    => 'required|boolean',
            'preferences.*.email'     => 'required|boolean',
            'quiet_enabled'           => 'required|boolean',
            'quiet_start'             => 'required|date_format:H:i',
            'quiet_end'               => 'required|date_format:H:i',
            'quiet_days'              => 'nullable|array',
            'quiet_days.*'            => 'integer|between:0,6',
        ]);

        Prefs::savePreferences($user, $data['preferences']);
        Prefs::saveQuietHours($user, $data);

        return response()->json(Prefs::forUser($user));
    }

    public function pause(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(Prefs::appliesTo($user), 403);

        $data = $request->validate(['duration' => 'required|in:1h,4h,tomorrow,indefinite,off']);
        Prefs::pause($user, $data['duration']);

        return response()->json(Prefs::forUser($user)['dnd']);
    }
}
