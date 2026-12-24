<?php

namespace App\Http\Middleware;

use App\Models\AppVersion;
use App\Models\NoticeAcknowledgment;
use App\Models\Borrowing;
use App\Models\Committee;
use App\Models\Consultation;
use App\Models\DocumentRouting;
use App\Models\FacilityRequest;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\ITJobRequest;
use App\Models\MessengerialRequest;
use App\Models\ServiceRequest;
use App\Models\SpecialAssignment;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Models\WorkRequest;
use App\Services\ApprovalInboxService;
use App\Services\FacultyLoading\AdvisoryScheduleScopeService;
use App\Services\HR\ActingAsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    private function awaitingSecondFactor(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof \App\Models\User
            && $request->route()?->getName() === 'mfa.challenge'
            && ! $request->session()->has(\App\Http\Middleware\EnsureMfa::SESSION_VERIFIED)
            && app(\App\Services\Mfa\MfaPolicy::class)->mustChallenge($user);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    // app/Http/Middleware/HandleInertiaRequests.php
    public function share(Request $request): array
    {
        $shared = $this->sharedProps($request);

        // The policy screen is not the first real page: leave the one-shot setup prompts for the page after it.
        if ($request->routeIs('policies.review', 'student-portal.policies.review', 'holiday.show', 'student-portal.holiday.show')) {
            $shared = array_merge($shared, [
                'promptSignatureSetup' => false,
                'promptEmployeeIdSetup' => false,
                'promptEssentialInfoSetup' => false,
                'approvalReminder' => null,
            ]);
        }

        return $shared;
    }

    private function sharedProps(Request $request): array
    {
        // A Google-only session on the code prompt has not proven who it is yet: give that page the same
        // payload a signed-out visitor gets (no profile, roles, permissions, counts or signed S3 links), and
        // leave the one-shot "set up your signature / ID" flags in the session for the real first page.
        if ($this->awaitingSecondFactor($request)) {
            $guest = clone $request;
            $guest->setUserResolver(fn () => null);

            return array_merge($this->sharedProps($guest), [
                'promptSignatureSetup' => false,
                'promptEmployeeIdSetup' => false,
                'promptEssentialInfoSetup' => false,
                'approvalReminder' => null,
            ]);
        }

        $authUser = $request->user();
        if ($authUser) {
            $authUser->loadMissing(['roles', 'primaryUnitAssignment.unit:id,name,code,type']);
        }
        $userRoles = $authUser ? $authUser->roles : collect();

        return array_merge(parent::share($request), [
            // Lets the Administrator's top bar show the "View as" launcher (never while already viewing as someone).
            'canImpersonate' => fn () => (bool) $authUser?->hasPermission('impersonation.start')
                && ! app(\App\Services\Impersonation\ImpersonationService::class)->isActive($request),
            // Whether the Dyna assistant launcher shows for this account. The decision lives in DynaAccess.
            'dyna' => function () use ($authUser, $request) {
                $access = app(\App\Services\Atlas\Dyna\DynaAccess::class);

                if (! $authUser instanceof \App\Models\User || app(\App\Services\Impersonation\ImpersonationService::class)->isActive($request) || ! $access->allows($authUser)) {
                    return ['allowed' => false];
                }

                return [
                    'allowed' => true,
                    'voice_enabled' => $access->voiceEnabled($authUser),
                    'voice_id' => $access->voiceId($authUser),
                    'voices' => config('dyna.voices'),
                    'confirm_mode' => $access->confirmMode($authUser),
                    'streaming' => (bool) config('dyna.streaming'),
                    'suggested' => app(\App\Services\Atlas\Dyna\DynaSuggestions::class)->for($authUser),
                ];
            },
            // Night mode: the saved choice and where it may apply.
            'appearance' => fn () => \App\Support\Appearance::for($authUser, $request),
            // Rows per page the controller just used (null when the page isn't server-paginated)
            'perPage' => fn () => \App\Support\PerPage::last(),
            'auth' => [
                'user' => $authUser
                    ? [
                        'id' => $authUser->id,
                        'name' => $authUser->name,
                        'role' => $authUser->primaryRole(),                    // backward compat: deterministic primary role object
                        'roles' => $userRoles->values(),                       // all role objects [{id, name}]
                        'roleNames' => $userRoles->pluck('name')->toArray(),   // ['Staff', 'DivisionChief']
                        'isEmployee' => $authUser->isSelfServiceEligible(),
                        'position' => $authUser->position,
                        'email' => $authUser->email,
                        // expose numeric/string role ids for client-side checks (may be CSV)
                        'role_id' => $userRoles->pluck('id')->implode(','),
                        'sex' => $authUser->sex,
                        'student_list_sort' => $authUser->student_list_sort,
                        'profile_picture' => $authUser->profile_picture
                            ? $this->s3Url($authUser->profile_picture)
                            : null,
                        'electronic_signature' => $authUser->electronic_signature
                            ? $this->s3Url($authUser->electronic_signature)
                            : null,
                        'has_signature_pin' => ! empty($authUser->signature_pin),
                        'permissions' => $authUser->getPermissions(),
                        'primary_unit' => fn () => $authUser->primaryUnitAssignment?->unit
                            ? [
                                'id' => $authUser->primaryUnitAssignment->unit->id,
                                'name' => $authUser->primaryUnitAssignment->unit->name,
                                'code' => $authUser->primaryUnitAssignment->unit->code,
                                'type' => $authUser->primaryUnitAssignment->unit->type,
                            ]
                            : null,
                    ]
                    : null,
            ],
            'impersonating' => fn () => app(\App\Services\Impersonation\ImpersonationService::class)->summary($request),
            // Two-step sign-in status for the countdown banner. Null for students/parents and while viewing as someone else.
            'mfaStatus' => function () use ($authUser, $request) {
                if (! $authUser instanceof \App\Models\User || ! $authUser->isEmployeeAccount()
                    || app(\App\Services\Impersonation\ImpersonationService::class)->isActive($request)) {
                    return null;
                }
                $policy = app(\App\Services\Mfa\MfaPolicy::class);

                return [
                    'state' => $policy->state(),
                    'enforceAt' => $policy->enforceAt()?->toIso8601String(),
                    'daysLeft' => $policy->daysUntilEnforcement(),
                    'enrolled' => $authUser->hasMfaEnabled(),
                    'exempt' => $policy->isExempt($authUser),
                    // Can a passkey be offered in the step-up prompt? Only when the feature is on and they have one.
                    'passkey' => ($passkeys = app(\App\Services\Mfa\PasskeyService::class))->enabled() && $passkeys->has($authUser),
                ];
            },
            // Signing modal: signing is impossible without a PIN; the dialog offers setup instead.
            'hasSigningPin' => fn () => $authUser instanceof \App\Models\User && ! empty($authUser->signature_pin),
            // Signing modal: tap a passkey instead of typing the PIN (toggle on, passkeys feature on, a passkey registered).
            'signingPasskey' => fn () => $authUser instanceof \App\Models\User && $authUser->usesSigningPasskey(),
            // In-page "i" guide: which Help Center article explains this page (null = none).
            'help' => fn () => app(\App\Services\HelpCenterService::class)
                ->contextFor($request->route()?->getName(), $authUser),
            // Reminder bar for the people who can use Atlas during a holiday break; null for everyone else.
            'holidayBreak' => function () use ($authUser) {
                $break = app(\App\Services\HolidayBreak::class);

                return $authUser && $break->active() && $break->canSkip($authUser)
                    ? ['endsAt' => $break->endsAt()->toIso8601String(), 'settings' => $authUser->isSuperAdmin()]
                    : null;
            },
            // Site-wide announcement banner (System Settings > Announcement banner); null when empty or expired.
            // Shared for guests too, but only AdminLayout renders SystemBanner today; GuestLayout (login) does not,
            // so guests receive the prop without seeing it.
            // Which policy links the menus may offer: nothing until published.
            'policyLinks' => fn () => [
                'terms' => isset(app(\App\Services\Policy\PolicyService::class)->published()['terms_of_use']),
                'choices' => (bool) app(\App\Services\Policy\PolicyService::class)->published(),
            ],
            'systemBanner' => function () {
                $settings = app(\App\Services\SystemSettings::class);
                $text = trim((string) $settings->get('banner.text'));
                if ($text === '') {
                    return null;
                }
                $expires = $settings->get('banner.expires_at');
                try {
                    if ($expires && ! Carbon::parse($expires)->isFuture()) {
                        return null;
                    }
                } catch (\Throwable) {
                    // Unparseable expiry (hand-edited row): hide the banner rather than 500 every page.
                    return null;
                }

                return ['text' => $text, 'level' => $settings->get('banner.level') ?: 'info'];
            },
            'flash' => [
                'error' => fn () => $request->session()->get('error'),
                'success' => fn () => $request->session()->get('success'),
                'warning' => fn () => $request->session()->get('warning'),
                'error_payload' => fn () => $request->session()->get('error_payload'),
                'ticket_id' => fn () => $request->session()->get('ticket_id'),
            ],
            // One-shot flag set at login when the user has no digital signature
            // and/or signing PIN — pulled (consumed) on the first Inertia page
            // render so the setup prompt shows once per login.
            'promptSignatureSetup' => fn () => (bool) $request->session()->pull('prompt_signature_setup', false),
            // Mandatory hire year/month prompt (generates employee_idno_new).
            // Unlike the signature prompt, this is NOT dismissable: besides the
            // one-shot session flag (shown right after login), we also expose
            // an always-on flag so the modal is force-shown on every subsequent
            // navigation within the session until the employee answers it.
            'promptEmployeeIdSetup' => fn () => (bool) $request->session()->pull('prompt_employee_id_setup', false),
            'needsEmployeeIdSetup' => function () use ($request) {
                $user = $request->user();

                return $user ? empty($user->employee_idno_new) : false;
            },
            // Second mandatory prompt — date of birth, residential address,
            // emergency contact — fires only after the employee ID prompt is
            // resolved, and only asks for whichever fields are still missing
            // from PDS/EmployeeProfile.
            'promptEssentialInfoSetup' => fn () => (bool) $request->session()->pull('prompt_essential_info_setup', false),
            'missingEssentialInfoFields' => function () use ($request) {
                $user = $request->user();
                if (! $user) {
                    return [];
                }

                try {
                    return app(\App\Services\HR\EmployeeEssentialInfoService::class)->missingFields($user);
                } catch (\Throwable) {
                    return [];
                }
            },
            'needsEssentialInfoSetup' => function () use ($request) {
                $user = $request->user();
                if (! $user || empty($user->employee_idno_new)) {
                    // Never force this prompt before the employee-ID prompt
                    // has been resolved — the two must stay sequential.
                    return false;
                }

                try {
                    return ! empty(app(\App\Services\HR\EmployeeEssentialInfoService::class)->missingFields($user));
                } catch (\Throwable) {
                    return false;
                }
            },
            // ── Sidebar badge counts — cached 60s to reduce DB queries ────────
            'consultationsNotificationCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }
                    $cacheKey = 'badge.consultations.u'.$user->id;

                    return Cache::remember($cacheKey, 60, function () use ($user) {
                        // Clinic/Nurse/Admin see all pending consultations
                        if ($user->hasPermission('health.manage')) {
                            return Consultation::whereIn('status', ['Pending', 'Active'])->count();
                        }

                        // All other roles see only their own consultations
                        return Consultation::whereIn('status', ['Pending', 'Active'])
                            ->where('requestor_id', $user->id)->count();
                    });
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'itJobRequestsNotificationCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }
                    $cacheKey = 'badge.it_requests.u'.$user->id;

                    return Cache::remember($cacheKey, 60, function () use ($user) {
                        if ($user->hasPermission('it.requests.manage')) {
                            return ITJobRequest::whereIn('status', ['In Progress'])->count();
                        }

                        return ITJobRequest::whereIn('status', ['In Progress'])->where('user_id', $user->id)->count();
                    });
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'vehicleRequestsNotificationCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }
                    $cacheKey = 'badge.vehicles.u'.$user->id;

                    return Cache::remember($cacheKey, 60, function () use ($user) {
                        return VehicleRequest::where('status', 'Pending')->where('requestor_id', $user->id)->count();
                    });
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'messengerialRequestsNotificationCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }
                    $cacheKey = 'badge.messengerial.u'.$user->id;

                    return Cache::remember($cacheKey, 60, function () use ($user) {
                        if ($user->hasPermission('messengerial.manage')) {
                            return MessengerialRequest::whereNotIn('status', ['Completed', 'Declined'])->count();
                        }

                        return MessengerialRequest::where('email', $user->email)
                            ->whereNotIn('status', ['Completed', 'Declined'])->count();
                    });
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'facilityRequestsNotificationCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }
                    $cacheKey = 'badge.facility.u'.$user->id;

                    return Cache::remember($cacheKey, 60, function () use ($user) {
                        return FacilityRequest::where('status', 'Pending')->where('requestor_id', $user->id)->count();
                    });
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'serviceRequestsNotificationCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }
                    $cacheKey = 'badge.service.u'.$user->id;

                    return Cache::remember($cacheKey, 60, function () use ($user) {
                        return ServiceRequest::where('status', 'Pending')->where('requestor_id', $user->id)->count();
                    });
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'gatepassNotificationCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }
                    $cacheKey = 'badge.gatepass.u'.$user->id;

                    return Cache::remember($cacheKey, 60, function () use ($user) {
                        $badgeId = User::where('id', $user->id)->value('badge_id');
                        if (! $badgeId) {
                            return 0;
                        }

                        return DB::table('gatepass')
                            ->whereIn('status', ['Pending', 'Unit Head Pending'])
                            ->where('badgeNumber', $badgeId)
                            ->count();
                    });
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'workRequestsNotificationCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }
                    $cacheKey = 'badge.work.u'.$user->id;

                    return Cache::remember($cacheKey, 60, function () use ($user) {
                        return WorkRequest::where('status', 'Pending')->where('requester_id', $user->id)->count();
                    });
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'borrowingsOverdueCount' => function () use ($request) {
                if (! $request->user()) {
                    return 0;
                }
                try {
                    return Cache::remember('badge.borrowings_overdue', 300, fn () => Borrowing::whereNull('return_date')->whereNotNull('due_date')
                        ->whereDate('due_date', '<', Carbon::today())->count()
                    );
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'documentTrackingNotificationCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }

                    return Cache::remember('badge.documents.u'.$user->id, 60, fn () => DocumentRouting::where('receiver_id', $user->id)
                        ->whereIn('status', ['Pending', 'Received'])->count()
                    );
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'isAUH' => function () use ($request) {
                $user = $request->user();
                if (! $user) {
                    return false;
                }

                return Cache::remember('badge.auh.u'.$user->id, 300, fn () => AcademicUnit::where('head_user_id', $user->id)->where('is_active', true)->exists()
                );
            },
            'isScmTeacherSigner' => function () use ($request) {
                $user = $request->user();
                if (! $user) {
                    return false;
                }

                try {
                    return app(\App\Services\SCM\ScmSigningService::class)->isTeacherSigner($user);
                } catch (\Throwable) {
                    return false;
                }
            },
            'isLeapAdviser' => function () use ($request) {
                $user = $request->user();
                if (! $user) {
                    return false;
                }

                try {
                    return app(\App\Services\HomeroomAttendance\LeapAttendanceService::class)->isLeapAdviser($user);
                } catch (\Throwable) {
                    return false;
                }
            },
            'isAdmissionSlipSigner' => function () use ($request) {
                $user = $request->user();
                if (! $user) {
                    return false;
                }

                try {
                    return app(\App\Services\HomeroomAttendance\AdmissionSlipSigningService::class)->isSignerAnywhere($user->id);
                } catch (\Throwable) {
                    return false;
                }
            },
            'admissionSlipSignCount' => function () use ($request) {
                $user = $request->user();
                if (! $user) {
                    return 0;
                }

                try {
                    return app(\App\Services\HomeroomAttendance\AdmissionSlipSigningService::class)->pendingCount($user->id);
                } catch (\Throwable) {
                    return 0;
                }
            },
            'isClassRecordApprover' => function () use ($request) {
                $user = $request->user();
                if (! $user) {
                    return false;
                }

                return Cache::remember('badge.cr_approver.u'.$user->id, 60, fn () => $user->hasRole('CID Chief')
                    || $user->hasPermission('rh.housekeeping.review')   // SSD Chief (SWR-2026-0057)
                    || \App\Models\ClassRecord\ClassRecordQuarterApproval::open()
                        ->where(fn ($q) => $q->where('auh_user_id', $user->id)->orWhere('acidaa_user_id', $user->id))->exists()
                    // the Homeroom Coordinator / ACIDAA of an ILA Monitoring Report awaiting signature (SWR-2026-0073)
                    || \App\Models\ClassRecord\IlaMonitoringReport::awaitingApproval()
                        ->where(fn ($q) => $q->whereIn('coordinator_user_id', $user->actingIds('ila'))->orWhere('acidaa_user_id', $user->id))->exists()
                );
            },
            'hasAdvisoryScheduleScope' => function () use ($request) {
                $user = $request->user();
                if (! $user) {
                    return false;
                }

                try {
                    return app(AdvisoryScheduleScopeService::class)->hasCurrentScope($user);
                } catch (\Throwable) {
                    return false;
                }
            },
            // Division Chief / Unit Head / Academic Unit Head by data (not role) — shows the
            // Performance Mngmt > Employee Functions entry; EmployeeFunctionAccess gates the page.
            'isFunctionHead' => function () use ($request) {
                $user = $request->user();
                if (! $user) {
                    return false;
                }

                return Cache::remember('badge.fn_head.u'.$user->id, 300, fn () => app(\App\Services\EmployeeFunctionAccess::class)->isHead($user));
            },
            // Seat on the linked Hazard Allowance Committee — shows Hazard Pay in the sidebar.
            'isHazardMember' => function () use ($request) {
                $user = $request->user();
                if (! $user instanceof \App\Models\User) {
                    return false;
                }

                try {
                    return app(\App\Services\HR\HazardAccess::class)->sidebarFlag($user);
                } catch (\Throwable) {
                    return false;
                }
            },
            // Has at least one Hazard Pay statement — shows "My Hazard Pay" in the sidebar.
            'hasHazardStatement' => function () use ($request) {
                $user = $request->user();
                if (! $user instanceof \App\Models\User) {
                    return false;
                }

                return Cache::remember('badge.hazard_statement.u'.$user->id, 300, fn () => \App\Models\HR\HazardEmployeeStatement::where('user_id', $user->id)->exists());
            },
            'isPMRater' => function () use ($request) {
                $user = $request->user();
                if (! $user) {
                    return false;
                }

                return Cache::remember('badge.pm_rater.u'.$user->id, 300, fn () => Committee::where('head_id', $user->id)->exists()
                        || SpecialAssignment::where('coordinator_id', $user->id)->exists()
                );
            },
            'approvalInboxCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }
                    $cacheKey = 'badge.approvals_inbox.u'.$user->id;

                    return Cache::remember($cacheKey, 60, function () use ($user) {
                        return (new ApprovalInboxService($user))->totalPendingCount();
                    });
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            // Summary of pending approvals for the sign-in reminder modal while today's reminder is still unseen. Only
            // on a full GET render, never on partial reloads, the inbox itself or a "View as" session. Rendering does not
            // spend the day: the modal posts approvals.reminder.seen once it is on screen.
            'approvalReminder' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user || ! $request->isMethod('GET') || $request->header('X-Inertia-Partial-Data')
                        || $request->route()?->getName() === 'approvals.inbox'
                        || app(\App\Services\Impersonation\ImpersonationService::class)->isActive($request)) {
                        return null;
                    }

                    return app(\App\Services\ApprovalReminderService::class)->dueFor($user);
                } catch (\Throwable $e) {
                    return null;
                }
            },
            'softwareRequestQueueCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user || ! ($user->isSuperAdmin() || $user->hasPermission('software-requests.manage'))) {
                        return 0;
                    }

                    return Cache::remember('badge.swr_queue.u'.$user->id, 60, fn () => \App\Models\SoftwareRequest::whereIn('status', ['submitted', 'triaged', 'deferred'])->count());
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            // Sidebar badge on ALP > Adviser Evaluation: answers still owed while an evaluation is open. Coordinator-side viewers only.
            'alpSeaapPendingCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user || ! app(\App\Services\Seaap\SeaapAccess::class)->canViewAll($user)) {
                        return 0;
                    }

                    return Cache::remember('badge.alp_seaap_pending', 60, fn () => app(\App\Services\Seaap\ProgressService::class)->pendingCount());
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'errorReportQueueCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user || ! ($user->isSuperAdmin() || $user->hasPermission('error-reports.manage'))) {
                        return 0;
                    }

                    return Cache::remember('badge.err_queue.u'.$user->id, 60, fn () => \App\Models\ErrorReport::where('status', 'open')->whereNull('duplicate_of_id')->count());
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'softwareRequestMineCount' => function () use ($request) {
                try {
                    $user = $request->user();
                    if (! $user) {
                        return 0;
                    }

                    return Cache::remember('badge.swr_mine.u'.$user->id, 60, fn () => \App\Models\SoftwareRequest::where('user_id', $user->id)->where('status', 'needs_info')->count());
                } catch (\Throwable $e) {
                    return 0;
                }
            },
            'appVersion' => function () use ($request) {
                try {
                    $data = Cache::remember('app.version', 3600, function () {
                        $versions = AppVersion::where('is_visible', true)
                            ->orderBy('date', 'desc')->orderBy('id', 'desc')->get();
                        $current = $versions->firstWhere('is_current', true) ?? $versions->first();

                        return [
                            'current' => $current?->version ?? '1.0.0',
                            'currentId' => $current?->id,
                            'history' => $versions->map(fn ($v) => [
                                'id' => $v->id,
                                'version' => $v->version,
                                'date' => $v->date->format('Y-m-d'),
                                'remarks' => $v->remarks,
                                'changes' => $v->changes,
                            ])->values()->toArray(),
                            // Raw slides are cached unfiltered; they are filtered per user below, and only a
                            // SuperAdmin (who edits them in the version modal) ever receives them in `history`.
                            'highlightsById' => $versions->filter(fn ($v) => ! empty($v->highlights))
                                ->mapWithKeys(fn ($v) => [$v->id => $v->highlights])->all(),
                        ];
                    });

                    $user = $request->user();
                    $unseen = null;
                    if ($user && $data['currentId']) {
                        $seen = NoticeAcknowledgment::where('notice_type', AppVersion::class)
                            ->where('notice_id', $data['currentId'])
                            ->where('recipient_type', get_class($user))
                            ->where('recipient_id', $user->id)
                            ->exists();

                        if (! $seen) {
                            $unseen = collect($data['history'])->firstWhere('id', $data['currentId']);
                            if ($unseen) {
                                $unseen['highlights'] = \App\Services\AppVersionHighlights::forUser($data['highlightsById'][$data['currentId']] ?? [], $user);
                            }
                        }
                    }

                    // Guests only need the version number (login/developer footer);
                    // the changelog stays behind authentication.
                    return [
                        'current' => $data['current'],
                        'history' => $user
                            ? ($user->isSuperAdmin()
                                ? array_map(fn ($h) => $h + ['highlights' => $data['highlightsById'][$h['id']] ?? []], $data['history'])
                                : $data['history'])
                            : [],
                        'unseen' => $unseen,
                    ];
                } catch (\Throwable $e) {
                    return ['current' => '1.0.0', 'history' => [], 'unseen' => null];
                }
            },
            'atlasGoVersion' => config('atlasgo.mobile_version'),
            'canRecordMeetings' => fn () => $request->user()?->can('record', \App\Models\Meetings\Meeting::class) ?? false,
            'sosConfig' => ($request->user() || $request->session()->has('student_pisaysystemID')) ? [
                'holdConfirmSeconds' => config('sos.hold_confirm_seconds'),
                'countdownSeconds'   => config('sos.countdown_seconds'),
            ] : null,
            // Student Portal chrome (name + open teacher-evaluation badge); null for staff sessions.
            'studentPortal' => function () use ($request) {
                $pisaysId = $request->session()->get('student_pisaysystemID');
                if (! $pisaysId) {
                    return null;
                }

                $name = (string) $request->session()->get('student_name', '');
                $evaluation = null;
                try {
                    $studentId = \App\Models\Student::where('pisaysystemID', $pisaysId)->value('id');
                    $evaluation = $studentId
                        ? app(\App\Services\TeacherEvaluation\StudentEvaluationService::class)->dashboardCard((int) $studentId)
                        : null;
                } catch (\Throwable $e) {
                    $evaluation = null;
                }
                $alpEvaluation = null;
                try {
                    $alpEvaluation = ($studentId ?? null)
                        ? app(\App\Services\Seaap\StudentSeaapService::class)->card((int) $studentId)
                        : null;
                } catch (\Throwable $e) {
                    $alpEvaluation = null;
                }

                return [
                    'name' => $name,
                    'first_name' => trim(\Illuminate\Support\Str::afterLast($name, ',')),
                    'evaluation' => $evaluation,
                    'alpEvaluation' => $alpEvaluation,
                ];
            },
            'actingAs' => function () use ($request) {
                try {
                    $substitution = app(ActingAsService::class)->currentSubstitution($request);
                    if (! $substitution) {
                        return null;
                    }

                    return [
                        'substitution_id' => $substitution->id,
                        'original_user_name' => $substitution->originalUser->name,
                        'substitute_user_name' => $substitution->substitute->name,
                        'end_date' => $substitution->end_date->toDateString(),
                    ];
                } catch (\Throwable $e) {
                    return null;
                }
            },
        ]);
    }

    private function s3Url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        if (str_starts_with($path, 'http')) {
            return $path;
        }
        try {
            return Storage::disk('s3')->temporaryUrl($path, now()->addHour());
        } catch (\Throwable) {
            return route('storage.proxy', ['path' => $path]);
        }
    }
}
