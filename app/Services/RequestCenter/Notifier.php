<?php

namespace App\Services\RequestCenter;

use App\Mail\RequestCenter\LinksMail;
use App\Mail\RequestCenter\StatusMail;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Setting;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Mail;

/** Tells requesters (email) and staff (in-app) about changes. A mail fault never undoes a change. */
class Notifier
{
    public function requester(RecordRequest $request, string $event): void
    {
        if (blank($request->email)) {
            return;
        }
        [$link, $survey] = $this->addresses($request);
        $survey = in_array($event, ['released', 'survey'], true) && ! app(SurveyRecorder::class)->answered($request) ? $survey : null;

        rescue(fn () => Mail::to($request->email)->send(
            new StatusMail($request->loadMissing('items'), $event, $link, (string) Setting::get('claim_location'), $survey)
        ));
    }

    /** @return array{0:string,1:string} where this requester follows the request, and rates it */
    private function addresses(RecordRequest $request): array
    {
        if ($request->series === 'I') {
            return [route('request-center.my.index'), route('request-center.my.survey', $request)];
        }
        if ($request->series === 'S' && $request->pisaysystem_id !== null) {
            return [route('student-portal.requests.index'), route('student-portal.requests.survey', $request)];
        }
        $token = app(RequestService::class)->trackingToken($request);

        return [route('request-center.public.track', $token), route('request-center.public.survey', $token)];
    }

    /** Notifies whoever holds a step that has just become theirs, once per step. */
    public function staff(RecordRequest $request): void
    {
        foreach ($request->items()->with('steps')->whereNull('disapproved_at')->get() as $item) {
            $step = $item->currentStep() ?? ($request->status === 'submitted' ? $item->steps->firstWhere('status', 'pending') : null);
            if (! $step || $step->notified_at) {
                continue;
            }
            $step->update(['notified_at' => now()]);

            $users = $step->user_id
                ? User::whereKey($step->user_id)->get()
                : User::whereHas('roles', fn ($q) => $q->where('name', $step->role_name))->where('status', '<>', 'inactive')->get();
            foreach ($users as $user) {
                rescue(fn () => NotificationService::notifyUser($user, 'Record Request', $request->number, $step->name, route('request-center.queue.show', $request->id)));
            }
        }
    }

    public function links(string $email, array $links): void
    {
        rescue(fn () => Mail::to($email)->send(new LinksMail($links)));
    }
}
