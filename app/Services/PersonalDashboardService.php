<?php

namespace App\Services;

use App\Models\AMS\Activity;
use App\Models\AMS\ActivityParticipant;
use App\Models\AMS\ActivityEvaluation;
use App\Models\ComputerLabBooking;
use App\Models\DocumentRouting;
use App\Models\FacilityRequest;
use App\Models\HR\LeaveApplication;
use App\Models\Issuance;
use App\Models\ITJobRequest;
use App\Models\OedIssuance;
use App\Models\SchoolCalendarEvent;
use App\Models\ServiceRequest;
use App\Models\TravelRequest;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Models\WorkRequest;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PersonalDashboardService
{
    public function __construct(
        private readonly PersonNameFormatter $names,
        private readonly \App\Services\Calendar\PersonalCalendarService $personalCalendar,
    ) {}

    public function payload(User $user): array
    {
        $approvalTabs = $this->rescue('approval inbox', fn () => (new ApprovalInboxService($user))->getPendingItems(), []);
        $documents = $this->documentsForAction($user);
        $acknowledgments = $this->acknowledgments($user);
        $activityEvaluations = $this->activityEvaluations($user);
        $requests = $this->myRequests($user);
        $notifications = $this->notifications($user);
        [$calendarStart, $calendarEnd] = $this->defaultCalendarRange();
        $calendarEvents = $this->calendarEvents($user, $calendarStart, $calendarEnd);

        $approvalCount = collect($approvalTabs)->sum('count');
        $documentActionCount = count($documents);
        $acknowledgmentCount = count($acknowledgments);
        $activityEvaluationCount = count($activityEvaluations);
        $needsActionCount = $approvalCount + $documentActionCount + $acknowledgmentCount + $activityEvaluationCount;
        $overdueCount = collect($documents)->where('is_overdue', true)->count();

        return [
            'profile' => $this->profile($user),
            'summary' => [
                'needs_action' => $needsActionCount,
                'approval_items' => $approvalCount,
                'documents_due' => $documentActionCount,
                'overdue_documents' => $overdueCount,
                'unread_notifications' => (int) $user->unreadNotifications()->count(),
                'active_requests' => count($requests),
                'upcoming_events' => collect($calendarEvents)
                    ->filter(fn ($event) => ! $event['muted'] && Carbon::parse($event['start'])->gte(now()->startOfDay()))
                    ->count(),
            ],
            'approvalTabs' => $approvalTabs,
            'documentsForAction' => $documents,
            'acknowledgments' => $acknowledgments,
            'activityEvaluations' => $activityEvaluations,
            'myRequests' => $requests,
            'notifications' => $notifications,
            'calendarEvents' => $calendarEvents,
            'calendarRange' => ['start' => $calendarStart->toDateString(), 'end' => $calendarEnd->toDateString()],
            'quickLinks' => $this->rescue('quick links', fn () => $this->quickLinks($user, $approvalCount), []),
            'announcements' => $this->rescue('announcements', fn () => $this->announcements($user), []),
            'canOnlinePunch' => $user->hasPermission('hr.online-punch.record'),
        ];
    }

    /** Latest published announcements addressed to this user. */
    private function announcements(User $user): array
    {
        return \App\Models\Administration\Announcement::visibleTo($user)
            ->orderByDesc('published_at')
            ->limit(5)
            ->get(['id', 'title', 'poster_path', 'published_at'])
            ->map(fn ($a) => [
                'id' => $a->id,
                'title' => $a->title,
                'has_poster' => (bool) $a->poster_path,
                'published_at' => $a->published_at?->toIso8601String(),
                'is_read' => $a->isAcknowledgedBy($user),
            ])
            ->all();
    }

    private function profile(User $user): array
    {
        $divisionName = null;
        if ($user->division_id) {
            $divisionName = DB::table('divisions')
                ->selectRaw("COALESCE(NULLIF(TRIM(acronym), ''), division_name) as display_name")
                ->where('id', $user->division_id)
                ->value('display_name');
        }

        $officeName = null;
        if ($user->office_id) {
            $officeName = DB::table('offices')->where('id', $user->office_id)->value('name');
        }

        return [
            'name' => $user->name,
            'nickname' => $user->nickname,
            'first_name' => $this->names->givenName($user),
            'position' => $user->position,
            'division' => $divisionName,
            'office' => $officeName,
            'roles' => $user->roles()->pluck('name')->values()->all(),
        ];
    }

    private function documentsForAction(User $user): array
    {
        return $this->rescue('dashboard documents', function () use ($user) {
            return DocumentRouting::with('document:id,tracking_no,subject,urgency,deadline_at,overall_status')
                ->where('receiver_id', $user->id)
                ->whereIn('status', ['Pending', 'Received'])
                ->latest('due_at')
                ->limit(8)
                ->get()
                ->map(fn (DocumentRouting $routing) => [
                    'id' => $routing->id,
                    'document_id' => $routing->document_id,
                    'title' => $routing->document?->subject ?? 'Untitled document',
                    'reference' => $routing->document?->tracking_no ?? "#{$routing->document_id}",
                    'status' => $routing->status,
                    'due_at' => $routing->due_at?->toIso8601String(),
                    'is_overdue' => $routing->is_overdue,
                    'urgency' => $routing->document?->urgency,
                    'url' => route('document-tracking.show', $routing->document_id),
                ])
                ->values()
                ->all();
        }, []);
    }

    private function acknowledgments(User $user): array
    {
        return array_merge(
            $this->issuanceAcknowledgments($user),
            $this->knowledgeAcknowledgments($user)
        );
    }

    private function issuanceAcknowledgments(User $user): array
    {
        return $this->rescue('dashboard issuance acknowledgments', function () use ($user) {
            return Issuance::query()
                ->select('issuances.id', 'issuances.type', 'issuances.control_number', 'issuances.title', 'issuances.released_at')
                ->join('issuance_recipients', 'issuance_recipients.issuance_id', '=', 'issuances.id')
                ->where('issuance_recipients.user_id', $user->id)
                ->whereNull('issuance_recipients.acknowledged_at')
                ->where('issuances.status', 'released')
                ->latest('issuances.released_at')
                ->limit(6)
                ->get()
                ->map(fn (Issuance $issuance) => [
                    'id' => 'issuance-'.$issuance->id,
                    'title' => $issuance->title,
                    'reference' => $issuance->control_number ?? strtoupper((string) $issuance->type),
                    'kind' => 'Official Issuance',
                    'date' => $issuance->released_at?->toIso8601String(),
                    'url' => route('issuances.show', $issuance->id),
                ])
                ->values()
                ->all();
        }, []);
    }

    private function knowledgeAcknowledgments(User $user): array
    {
        return $this->rescue('dashboard knowledge acknowledgments', function () use ($user) {
            return OedIssuance::query()
                ->select('oed_issuances.id', 'oed_issuances.reference_no', 'oed_issuances.title', 'oed_issuances.issued_date')
                ->where('oed_issuances.status', 'active')
                ->where(function ($query) use ($user) {
                    $query->where('oed_issuances.recipient_type', 'all')
                        ->orWhereExists(function ($sub) use ($user) {
                            $sub->selectRaw('1')
                                ->from('oed_issuance_recipients')
                                ->whereColumn('oed_issuance_recipients.oed_issuance_id', 'oed_issuances.id')
                                ->where('oed_issuance_recipients.user_id', $user->id);
                        });
                })
                ->whereNotExists(function ($sub) use ($user) {
                    $sub->selectRaw('1')
                        ->from('oed_issuance_acknowledgments')
                        ->whereColumn('oed_issuance_acknowledgments.oed_issuance_id', 'oed_issuances.id')
                        ->where('oed_issuance_acknowledgments.user_id', $user->id);
                })
                ->latest('oed_issuances.issued_date')
                ->limit(6)
                ->get()
                ->map(fn (OedIssuance $issuance) => [
                    'id' => 'km-'.$issuance->id,
                    'title' => $issuance->title,
                    'reference' => $issuance->reference_no ?? "#{$issuance->id}",
                    'kind' => 'Knowledge Management',
                    'date' => $issuance->issued_date?->toIso8601String(),
                    'url' => route('km.show', $issuance->id),
                ])
                ->values()
                ->all();
        }, []);
    }

    private function activityEvaluations(User $user): array
    {
        return $this->rescue('dashboard activity evaluations', function () use ($user) {
            $evaluatedIds = ActivityEvaluation::where('participant_type', 'employee')
                ->where('participant_id', $user->id)
                ->pluck('activity_id')
                ->all();

            return ActivityParticipant::with('activity:id,title,start_date,end_date,venue')
                ->where('participant_id', $user->id)
                ->where('participant_type', 'employee')
                ->where('attended', 'yes')
                ->whereNotIn('activity_id', $evaluatedIds)
                ->latest()
                ->limit(6)
                ->get()
                ->filter(fn (ActivityParticipant $participant) => $participant->activity !== null)
                ->map(function (ActivityParticipant $participant) use ($user) {
                    $activity = $participant->activity;
                    $hash = md5($user->id.'-'.$activity->id);

                    return [
                        'id' => $participant->id,
                        'title' => $activity->title,
                        'reference' => 'Activity evaluation',
                        'date' => $activity->end_date?->toIso8601String() ?? $activity->start_date?->toIso8601String(),
                        'url' => route('ams.activities.evaluate.show', [$activity->id, $hash]),
                    ];
                })
                ->values()
                ->all();
        }, []);
    }

    private function myRequests(User $user): array
    {
        $requests = collect();

        $this->append($requests, $this->itRequests($user));
        $this->append($requests, $this->vehicleRequests($user));
        $this->append($requests, $this->facilityRequests($user));
        $this->append($requests, $this->serviceRequests($user));
        $this->append($requests, $this->workRequests($user));
        $this->append($requests, $this->leaveRequests($user));
        $this->append($requests, $this->travelRequests($user));

        return $requests
            ->sortByDesc('sort_at')
            ->take(12)
            ->map(fn ($item) => collect($item)->except('sort_at')->all())
            ->values()
            ->all();
    }

    private function itRequests(User $user): array
    {
        return $this->rescue('dashboard IT requests', fn () => ITJobRequest::where('user_id', $user->id)
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn (ITJobRequest $request) => $this->requestRow(
                'IT Job Request',
                $request->title ?? $request->category ?? 'IT request',
                $request->itjr_no ?? "#{$request->id}",
                $request->status,
                $request->updated_at,
                route('jobrequests.index')
            ))
            ->all(), []);
    }

    private function vehicleRequests(User $user): array
    {
        return $this->rescue('dashboard vehicle requests', fn () => VehicleRequest::where('requestor_id', $user->id)
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn (VehicleRequest $request) => $this->requestRow(
                'Vehicle Request',
                $request->destination ?? $request->purpose ?? 'Vehicle request',
                "#{$request->id}",
                $request->status,
                $request->updated_at,
                route('vehicle-requests.index')
            ))
            ->all(), []);
    }

    private function facilityRequests(User $user): array
    {
        return $this->rescue('dashboard facility requests', fn () => FacilityRequest::where('requestor_id', $user->id)
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn (FacilityRequest $request) => $this->requestRow(
                'Facility Request',
                $request->activity ?? $request->purpose ?? 'Facility request',
                $request->reference_no ?? "#{$request->id}",
                $request->status,
                $request->updated_at,
                route('facility-requests.index')
            ))
            ->all(), []);
    }

    private function serviceRequests(User $user): array
    {
        return $this->rescue('dashboard service requests', fn () => ServiceRequest::where('requestor_id', $user->id)
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn (ServiceRequest $request) => $this->requestRow(
                'Service Request',
                $request->service_type ?? 'Service request',
                "#{$request->id}",
                $request->status,
                $request->updated_at,
                route('service-requests.index')
            ))
            ->all(), []);
    }

    private function workRequests(User $user): array
    {
        return $this->rescue('dashboard work requests', fn () => WorkRequest::where('requester_id', $user->id)
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn (WorkRequest $request) => $this->requestRow(
                'Work Request',
                $request->issue ?? $request->category ?? 'Work request',
                "#{$request->id}",
                $request->status,
                $request->updated_at,
                route('work-requests.index')
            ))
            ->all(), []);
    }

    private function leaveRequests(User $user): array
    {
        return $this->rescue('dashboard leave requests', fn () => LeaveApplication::with('leaveType:id,name')
            ->where('user_id', $user->id)
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn (LeaveApplication $request) => $this->requestRow(
                'Leave Application',
                $request->leaveType?->name ?? 'Leave application',
                $request->control_no ?? "#{$request->id}",
                $request->status,
                $request->updated_at,
                route('hr.leave.show', $request->id)
            ))
            ->all(), []);
    }

    private function travelRequests(User $user): array
    {
        return $this->rescue('dashboard travel requests', fn () => TravelRequest::where(function ($query) use ($user) {
                $query->where('traveler_id', $user->id)->orWhere('created_by', $user->id);
            })
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn (TravelRequest $request) => $this->requestRow(
                'Travel Request',
                $request->destination ?? $request->purpose ?? 'Travel request',
                $request->control_no ?? "#{$request->id}",
                $request->statusLabel(),
                $request->updated_at,
                route('travel.show', $request->id)
            ))
            ->all(), []);
    }

    private function requestRow(string $module, string $title, string $reference, ?string $status, ?Carbon $updatedAt, string $url): array
    {
        return [
            'module' => $module,
            'title' => $title,
            'reference' => $reference,
            'status' => $status ?? 'Pending',
            'updated_at' => $updatedAt?->toIso8601String(),
            'sort_at' => $updatedAt?->timestamp ?? 0,
            'url' => $url,
        ];
    }

    private function notifications(User $user): array
    {
        return $user->notifications()
            ->latest()
            ->limit(8)
            ->get()
            ->map(fn ($notification) => [
                'id' => $notification->id,
                'request_type' => $notification->data['request_type'] ?? 'Notification',
                'reference_no' => $notification->data['reference_no'] ?? '',
                'status' => $notification->data['status'] ?? '',
                'remarks' => $notification->data['remarks'] ?? null,
                'url' => $notification->data['url'] ?? '#',
                'read_at' => $notification->read_at?->toIso8601String(),
                'created_at' => $notification->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * Default window for the initial page load: from a week before the current
     * month starts (so the whole visible month grid is covered) to ~75 days out.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function defaultCalendarRange(): array
    {
        return [
            now()->startOfMonth()->subWeek()->startOfDay(),
            now()->addDays(75)->endOfDay(),
        ];
    }

    /**
     * Personal calendar events overlapping [$start, $end]. Cancelled/declined
     * items are included but flagged `muted` so the UI can grey them out.
     */
    public function calendarEvents(User $user, ?Carbon $start = null, ?Carbon $end = null): array
    {
        [$defaultStart, $defaultEnd] = $this->defaultCalendarRange();
        $start = ($start ?? $defaultStart)->copy()->startOfDay();
        $end = ($end ?? $defaultEnd)->copy()->endOfDay();

        $sources = [
            'leave' => fn () => $this->leaveEvents($user, $start, $end),
            'travel' => fn () => $this->travelEvents($user, $start, $end),
            'activity' => fn () => $this->activityEvents($user, $start, $end),
            'facility' => fn () => $this->facilityEvents($user, $start, $end),
            'vehicle' => fn () => $this->vehicleEvents($user, $start, $end),
            'service' => fn () => $this->serviceEvents($user, $start, $end),
            'document due' => fn () => $this->documentDueEvents($user, $start, $end),
            'IT job request' => fn () => $this->itJobRequestEvents($user, $start, $end),
            'school calendar' => fn () => $this->schoolCalendarEvents($start, $end),
            'computer lab' => fn () => $this->computerLabEvents($user, $start, $end),
            'my calendar' => fn () => $this->personalCalendar->inRange($user, $start, $end)
                ->map(fn ($e) => $this->personalCalendar->serialize($e))
                ->all(),
        ];

        $events = collect();
        foreach ($sources as $label => $source) {
            try {
                $this->append($events, $source());
            } catch (\Throwable $e) {
                // One broken source must not blank the whole calendar, but it must be loud.
                logger()->error("Personal dashboard calendar source [{$label}] failed", [
                    'user_id' => $user->id,
                    'range' => [$start->toDateString(), $end->toDateString()],
                    'exception' => $e,
                ]);
            }
        }

        return $events->sortBy('start')->values()->all();
    }

    private function leaveEvents(User $user, Carbon $start, Carbon $end): array
    {
        return LeaveApplication::with('leaveType:id,name')
            ->where('user_id', $user->id)
            ->whereDate('date_to', '>=', $start->toDateString())
            ->whereDate('date_from', '<=', $end->toDateString())
            ->get()
            ->flatMap(function (LeaveApplication $leave) {
                $muted = in_array($leave->status, ['rejected', 'cancelled'], true);

                return collect($this->leaveRuns($leave->leaveDates()))
                    ->map(fn (array $run, int $i) => $this->event(
                        'leave-'.$leave->id.($i ? '-'.$i : ''),
                        $leave->leaveType?->name ?? 'Leave',
                        $run[0],
                        Carbon::parse($run[1])->addDay(),
                        'leave',
                        route('hr.leave.show', $leave->id),
                        $muted ? ucfirst($leave->status) : null
                    ));
            })
            ->all();
    }

    /**
     * Collapse sorted leave dates into [first, last] runs so a non-contiguous
     * filing isn't drawn as one bar across the gap. Weekend-only gaps don't
     * break a run.
     *
     * @param  string[]  $dates
     * @return array<int, array{0: string, 1: string}>
     */
    private function leaveRuns(array $dates): array
    {
        $runs = [];
        foreach ($dates as $date) {
            $last = $runs ? end($runs)[1] : null;
            $bridged = $last !== null;
            if ($bridged) {
                for ($d = Carbon::parse($last)->addDay(); $d->toDateString() < $date; $d->addDay()) {
                    if (! $d->isWeekend()) {
                        $bridged = false;
                        break;
                    }
                }
            }
            if ($bridged) {
                $runs[array_key_last($runs)][1] = $date;
            } else {
                $runs[] = [$date, $date];
            }
        }

        return $runs;
    }

    /**
     * Collapse sorted dates into runs of strictly consecutive days.
     *
     * @param  string[]  $dates
     * @return array<int, array{0: string, 1: string}>
     */
    private function consecutiveRuns(array $dates): array
    {
        $runs = [];
        foreach ($dates as $date) {
            $last = $runs ? end($runs)[1] : null;
            if ($last !== null && Carbon::parse($last)->addDay()->toDateString() === $date) {
                $runs[array_key_last($runs)][1] = $date;
            } else {
                $runs[] = [$date, $date];
            }
        }

        return $runs;
    }

    private function travelEvents(User $user, Carbon $start, Carbon $end): array
    {
        return TravelRequest::where(function ($query) use ($user) {
                $query->where('traveler_id', $user->id)->orWhere('created_by', $user->id);
            })
            ->whereDate('end_date', '>=', $start->toDateString())
            ->whereDate('start_date', '<=', $end->toDateString())
            ->get()
            ->map(fn (TravelRequest $travel) => $this->event(
                'travel-'.$travel->id,
                $travel->destination ?? 'Official travel',
                $travel->start_date,
                $travel->end_date?->copy()->addDay(),
                'travel',
                route('travel.show', $travel->id),
                in_array($travel->status, ['cancelled', 'returned', 'rejected'], true) ? ucfirst($travel->status) : null
            ))
            ->all();
    }

    /** Activities the user created, co-proponents, or attends as an employee participant. */
    private function activityEvents(User $user, Carbon $start, Carbon $end): array
    {
        $activities = Activity::query()
            ->whereNotNull('start_date')
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereRaw('COALESCE(end_date, start_date) >= ?', [$start->toDateString()])
            ->where(function ($query) use ($user) {
                $query->where('user_id', $user->id)
                    ->orWhereHas('coProponents', fn ($q) => $q->where('employee_id', $user->id))
                    ->orWhereHas('participants', fn ($q) => $q
                        ->where('participant_type', 'employee')
                        ->where('participant_id', $user->id));
            })
            ->get(['id', 'user_id', 'title', 'start_date', 'end_date', 'status']);

        $attending = ActivityParticipant::where('participant_type', 'employee')
            ->where('participant_id', $user->id)
            ->whereIn('activity_id', $activities->pluck('id'))
            ->pluck('activity_id')
            ->flip();
        $canManage = $user->hasAnyPermission(['activities.manage', 'activities.view_all', 'activities.monitor', 'activities.evaluation_committee']);

        return $activities
            ->map(fn (Activity $activity) => $this->event(
                'activity-'.$activity->id,
                $activity->title,
                $activity->start_date,
                $activity->end_date?->copy()->addDay(),
                'activity',
                $attending->has($activity->id)
                    ? route('ams.my-activities.show', $activity->id)
                    : ($canManage ? route('ams.activities.show', $activity->id) : null),
                $activity->status === Activity::STATUS_CANCELLED ? 'Cancelled' : null
            ))
            ->all();
    }

    private function facilityEvents(User $user, Carbon $start, Carbon $end): array
    {
        return FacilityRequest::where('requestor_id', $user->id)
            ->whereDate('date_start', '<=', $end->toDateString())
            ->whereRaw('COALESCE(date_end, date_start) >= ?', [$start->toDateString()])
            ->get()
            ->map(fn (FacilityRequest $request) => $this->event(
                'facility-'.$request->id,
                $request->activity ?? 'Facility request',
                $request->date_start,
                Carbon::parse($request->date_end ?? $request->date_start)->addDay(),
                'facility',
                route('facility-requests.index'),
                $this->closedLabel($request->status, $request->declined_at, $request->cancelled_at)
            ))
            ->all();
    }

    private function vehicleEvents(User $user, Carbon $start, Carbon $end): array
    {
        $from = $start->toDateString();
        $to = $end->toDateString();

        return VehicleRequest::where('requestor_id', $user->id)
            ->where(function ($query) use ($from, $to) {
                $query->whereBetween('date_needed', [$from, $to])
                    ->orWhere(fn ($multi) => $multi->whereNotNull('date_needed_multiple')
                        ->whereDate('date_needed', '<=', $to));
            })
            ->get()
            ->flatMap(function (VehicleRequest $request) use ($from, $to) {
                $dates = collect((array) ($request->date_needed_multiple ?: []))
                    ->push($request->date_needed)
                    ->filter()
                    ->map(fn ($d) => Carbon::parse($d)->toDateString())
                    ->unique()->sort()->values()
                    ->filter(fn (string $d) => $d >= $from && $d <= $to)
                    ->all();
                $muted = $this->closedLabel($request->status, $request->declined_at, $request->cancelled_at);

                return collect($this->consecutiveRuns($dates))
                    ->map(fn (array $run, int $i) => $this->event(
                        'vehicle-'.$request->id.($i ? '-'.$i : ''),
                        $request->destination ?? 'Vehicle request',
                        $run[0],
                        $run[1] !== $run[0] ? Carbon::parse($run[1])->addDay() : null,
                        'vehicle',
                        route('vehicle-requests.index'),
                        $muted
                    ));
            })
            ->all();
    }

    private function serviceEvents(User $user, Carbon $start, Carbon $end): array
    {
        return ServiceRequest::where('requestor_id', $user->id)
            ->whereDate('date_needed', '>=', $start->toDateString())
            ->whereDate('date_needed', '<=', $end->toDateString())
            ->get()
            ->map(fn (ServiceRequest $request) => $this->event(
                'service-'.$request->id,
                $request->service_type ?? 'Service request',
                $request->date_needed,
                null,
                'service',
                route('service-requests.index'),
                $this->closedLabel($request->status, $request->declined_at, null)
            ))
            ->all();
    }

    private function documentDueEvents(User $user, Carbon $start, Carbon $end): array
    {
        return DocumentRouting::with('document:id,tracking_no,subject')
            ->where('receiver_id', $user->id)
            ->whereIn('status', ['Pending', 'Received'])
            ->whereBetween('due_at', [$start, $end])
            ->get()
            ->map(fn (DocumentRouting $routing) => $this->event(
                'document-'.$routing->id,
                'Due: '.($routing->document?->subject ?? $routing->document?->tracking_no ?? 'Document'),
                $routing->due_at,
                null,
                $routing->is_overdue ? 'overdue' : 'document',
                route('document-tracking.show', $routing->document_id)
            ))
            ->all();
    }

    /** IT job requests tied to an event date (e.g. Technical Assistance on Events). */
    private function itJobRequestEvents(User $user, Carbon $start, Carbon $end): array
    {
        return ITJobRequest::where('user_id', $user->id)
            ->whereNotNull('event_date')
            ->whereBetween('event_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->map(function (ITJobRequest $request) {
                $closed = str_starts_with((string) $request->status, 'Rejected') || $request->status === 'Cancelled';

                return $this->event(
                    'itjr-'.$request->id,
                    'IT: '.($request->title ?: $request->category ?: 'Job request'),
                    $request->event_date,
                    null,
                    'itjr',
                    route('jobrequests.index'),
                    $closed ? (str_starts_with($request->status, 'Rejected') ? 'Rejected' : 'Cancelled') : null
                );
            })
            ->all();
    }

    /** Campus-wide holidays / class suspensions. */
    private function schoolCalendarEvents(Carbon $start, Carbon $end): array
    {
        return SchoolCalendarEvent::whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->map(fn (SchoolCalendarEvent $event) => $this->event(
                'school-'.$event->id,
                ($event->grade_level ? "Grade {$event->grade_level}: " : '').$event->title,
                $event->date,
                null,
                'holiday',
                null
            ))
            ->all();
    }

    private function computerLabEvents(User $user, Carbon $start, Carbon $end): array
    {
        return ComputerLabBooking::where('requested_by', $user->id)
            ->where('booking_type', 'other')
            ->whereBetween('booking_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->map(fn (ComputerLabBooking $booking) => $this->event(
                'lab-'.$booking->id,
                'Lab: '.($booking->title ?: $booking->purpose ?: 'Computer laboratory'),
                $booking->booking_date,
                null,
                'lab',
                route('computer-labs.index'),
                in_array($booking->status, ['rejected', 'cancelled'], true) ? ucfirst($booking->status) : null
            ))
            ->all();
    }

    /** Label for a declined/cancelled request, or null if it is still live. */
    private function closedLabel(?string $status, mixed $declinedAt, mixed $cancelledAt): ?string
    {
        if ($cancelledAt || strcasecmp((string) $status, 'Cancelled') === 0) {
            return 'Cancelled';
        }
        if ($declinedAt || strcasecmp((string) $status, 'Declined') === 0) {
            return 'Declined';
        }

        return null;
    }

    private function event(string $id, string $title, mixed $start, mixed $end, string $type, ?string $url, ?string $mutedLabel = null): array
    {
        $muted = $mutedLabel !== null;

        return [
            'id' => $id,
            'title' => $muted ? "{$title} ({$mutedLabel})" : $title,
            'start' => $start instanceof Carbon ? $start->toDateString() : Carbon::parse($start)->toDateString(),
            'end' => $end ? ($end instanceof Carbon ? $end->toDateString() : Carbon::parse($end)->toDateString()) : null,
            'type' => $type,
            'url' => $url,
            'muted' => $muted,
            'className' => $muted ? ['dash-calendar-'.$type, 'dash-calendar-muted'] : ['dash-calendar-'.$type],
        ];
    }

    private function quickLinks(User $user, int $approvalCount): array
    {
        $links = [
            ['label' => 'My Leave', 'description' => 'Leave applications and credits', 'url' => route('hr.leave.index'), 'tone' => 'indigo'],
            ['label' => 'My Requests', 'description' => 'IT and service request status', 'url' => route('jobrequests.index'), 'tone' => 'indigo'],
            ['label' => 'Document Tracking', 'description' => 'Routed documents and files', 'url' => route('document-tracking.index'), 'tone' => 'indigo'],
            ['label' => 'My Activities', 'description' => 'Activities, evaluations, certificates', 'url' => route('ams.my-activities.index'), 'tone' => 'indigo'],
        ];

        if ($approvalCount > 0 || $this->isApprover($user)) {
            array_unshift($links, [
                'label' => 'Approval Inbox',
                'description' => $approvalCount > 0 ? "{$approvalCount} item(s) need action" : 'Review routed approvals',
                'url' => route('approvals.inbox'),
                'tone' => 'indigo',
            ]);
        }

        if ($user->hasPermission('ipcr.v2.view')) {
            $links[] = ['label' => 'IPCR / PMS', 'description' => 'Performance targets and ratings', 'url' => route('employee-ipcr-v2.index'), 'tone' => 'indigo'];
        }

        return $links;
    }

    private function isApprover(User $user): bool
    {
        return $user->hasAnyRole(['Administrator', 'DivisionChief', 'GSU Head', 'OCD', 'FAD Chief'])
            || str_contains($user->position ?? '', 'FAD')
            || $user->hasPermission('hr.leave.approve');
    }

    private function append(Collection $target, array $items): void
    {
        foreach ($items as $item) {
            $target->push($item);
        }
    }

    private function rescue(string $label, callable $callback, mixed $fallback): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            logger()->warning("Personal dashboard {$label} error: ".$e->getMessage());
            return $fallback;
        }
    }
}
