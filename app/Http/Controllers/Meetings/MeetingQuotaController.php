<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingSetting;
use App\Services\Meetings\MeetingQuotaService;
use Illuminate\Http\Request;

class MeetingQuotaController extends Controller
{
    public function show(Request $request, MeetingQuotaService $quota)
    {
        $user = $request->user();

        return response()->json([
            'can_record' => $user->can('record', Meeting::class),
            'allowed_minutes' => $quota->allowedMinutes($user),
            'remaining' => $quota->remaining($user),
            'idle_minutes' => MeetingSetting::current()->idle_minutes,
            'idle_grace_minutes' => config('meetings.idle_grace_minutes'),
        ]);
    }
}
