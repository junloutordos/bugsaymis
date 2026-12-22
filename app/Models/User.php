<?php

namespace App\Models;

use App\Models\FacultyLoading\SstPosition;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use App\Models\Permission;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Relations\HasOne;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, HasApiTokens;

    protected $fillable = [
        'name',
        'nickname',
        'prenominal_title',
        'postnominal_title',
        'sex',
        'badge_id',
        'biometric_id',
        'status',
        'account_type',
        'email',
        'password',
        'role_id',
        'position',
        'specialization',
        'sst_position_id',
        'division_id',
        'office_id',
        'profile_picture',
        'electronic_signature',
        'signature_pin',
        'emp_category',
        'employee_no',
        'employee_idno_new',
        'hired_year',
        'hired_month',
        'on_study_leave',
        'salary_grade',
        'salary_step',
        'rh_hall',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        // User records are sent to the browser; a 6-digit PIN hash can be cracked offline.
        'signature_pin',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'signature_pin'     => 'hashed',
            'signature_locked_at' => 'datetime',
            'signature_passkey_enabled' => 'boolean',
            'signature_credentials_changed_at' => 'datetime',
            'on_study_leave'    => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'mfa_exempt_until'  => 'date',
            'mfa_last_reminded_at' => 'datetime',
            'suspended_at'      => 'datetime',
            'suspended_until'   => 'datetime',
        ];
    }

    /** Suspended and not yet past the (optional) end of the suspension. */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null
            && ($this->suspended_until === null || $this->suspended_until->isFuture());
    }

    /** The sentence shown when a suspended account is turned away at sign-in or token issuance. */
    public function suspensionMessage(): string
    {
        $message = $this->suspended_until
            ? 'Your account is suspended until '.$this->suspended_until->copy()->timezone(config('app.timezone'))->format('F j, Y').'.'
            : 'Your account is suspended.';

        $reason = rtrim(trim((string) $this->suspension_reason), '.');
        if ($reason !== '') {
            $message .= ' Reason: '.$reason.'.';
        }

        return $message.' Contact the MIS office.';
    }

    public function suspendedBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(self::class, 'suspended_by');
    }

    /** True once the user has confirmed a first TOTP code (MFA is live for them). */
    public function hasMfaEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null;
    }

    /** Passkeys (WebAuthn credentials) registered as a second factor. */
    public function passkeys(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(MfaPasskey::class);
    }

    /** True when this person signs with a passkey tap instead of the PIN (opt-in, needs the passkeys flag and a registered passkey). */
    public function usesSigningPasskey(): bool
    {
        return (bool) $this->signature_passkey_enabled
            && ! empty($this->signature_pin)        // the PIN is the fallback and the root secret: no PIN, no passkey signing
            && $this->hasMfaEnabled()               // a passkey only verifies for someone with two-step sign-in on
            && (bool) config('mfa.passkeys.enabled')
            && $this->passkeys()->exists();
    }

    // ─── Relationships ────────────────────────────────────────────────────────

    /** Legacy single-role relationship via role_id FK. */
    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * New pivot-based many-to-many roles relationship.
     */
    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    public function attendanceKioskCredential(): HasOne
    {
        return $this->hasOne(\App\Models\StudentAttendance\StudentAttendanceKioskOperator::class);
    }

    public function pds()
    {
        return $this->hasOne(\App\Models\Pds::class);
    }

    public function division()
    {
        return $this->belongsTo(Division::class);
    }

    public function office()
    {
        return $this->belongsTo(\App\Models\Office::class);
    }

    /**
     * The Office row, read from the relation. `users` still has an old text column called `office`, and Eloquent
     * returns a column before a relation of the same name, so `$user->office` can be that text. Use this
     * (or officeName()) wherever a User is loaded with all of its columns.
     */
    public function officeModel(): ?\App\Models\Office
    {
        if (! $this->relationLoaded('office')) {
            $this->load('office');
        }

        return $this->getRelation('office');
    }

    public function officeName(): ?string
    {
        return $this->officeModel()?->name;
    }

    public function pmsPerformed()
    {
        return $this->hasMany(PMS::class, 'performed_by');
    }

    public function workDistributionPlans()
    {
        return $this->belongsToMany(WorkDistributionPlan::class, 'work_distribution_plan_user')
            ->withPivot('role_in_plan')
            ->withTimestamps();
    }

    public function digitalSignatures()
    {
        return $this->hasMany(DigitalSignature::class, 'signer_id');
    }

    // ─── Organizational Unit relationships ────────────────────────────────────

    /** All unit assignments (including historical). */
    public function unitAssignments()
    {
        return $this->hasMany(\App\Models\HR\EmployeeUnitAssignment::class);
    }

    /** Currently active primary unit assignment. */
    public function primaryUnitAssignment()
    {
        return $this->hasOne(\App\Models\HR\EmployeeUnitAssignment::class)
            ->where('is_primary', true)
            ->whereNull('end_date')
            ->whereNull('deleted_at')
            ->latest('effective_date');
    }

    /** The primary organizational unit this employee belongs to. */
    public function primaryUnit()
    {
        return $this->hasOneThrough(
            \App\Models\OrganizationalUnit::class,
            \App\Models\HR\EmployeeUnitAssignment::class,
            'user_id',
            'id',
            'id',
            'organizational_unit_id'
        )->where('employee_unit_assignments.is_primary', true)
         ->whereNull('employee_unit_assignments.end_date')
         ->whereNull('employee_unit_assignments.deleted_at');
    }

    /** SST position level (for Faculty Loading overload pay). */
    public function sstPosition()
    {
        return $this->belongsTo(SstPosition::class, 'sst_position_id');
    }

    /** Faculty Loading academic unit this user belongs to. */
    public function academicUnit(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\FacultyLoading\AcademicUnit::class, 'academic_unit_id');
    }

    public function loadAssignments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\FacultyLoading\LoadAssignment::class, 'user_id');
    }

    public function employeeFunctions()
    {
        return $this->hasMany(\App\Models\EmployeeFunction::class);
    }

    /** Full DOST hazard-risk-level certification history (append-only audit trail). */
    public function hazardRiskLevels()
    {
        return $this->hasMany(\App\Models\HR\UserHazardRiskLevel::class)->orderByDesc('effective_date');
    }

    /** The risk level that was in effect on a given date — never "current". */
    public function hazardRiskLevelAsOf(string $date): ?\App\Models\HR\UserHazardRiskLevel
    {
        return $this->hazardRiskLevels()->effectiveOn($date)->first();
    }

    // ─── Permission cache (per-request, cleared on role change) ──────────────

    /** @var array<string,bool>|null */
    private ?array $permissionCache = null;

    /**
     * Eagerly load all permission names for this user into an in-memory cache.
     * Called automatically on first permission check; also callable explicitly
     * after assigning/revoking roles so the cache stays fresh.
     */
    public function loadPermissions(): static
    {
        $this->permissionCache = Permission::query()
            ->join('permission_role', 'permissions.id', '=', 'permission_role.permission_id')
            ->join('role_user', 'permission_role.role_id', '=', 'role_user.role_id')
            ->where('role_user.user_id', $this->id)
            ->pluck('permissions.name')
            ->flip()           // name => index, so isset() is O(1)
            ->all();

        // Self-service baseline: every active employee can file/view their own
        // requests regardless of which roles they hold (see config/rbac.php).
        if ($this->isSelfServiceEligible()) {
            foreach ((array) config('rbac.self_service', []) as $name) {
                $this->permissionCache[$name] ??= count($this->permissionCache);
            }
        }

        return $this;
    }

    /**
     * Active employee accounts get the self-service permission baseline.
     * Parent/Student (mobile-app) accounts and inactive users do not.
     */
    public function isSelfServiceEligible(): bool
    {
        if ($this->status === 'inactive') {
            return false;
        }

        if ($this->account_type === 'employee') {
            return true;
        }

        if ($this->account_type !== null) {
            return false;
        }

        return ! $this->roles->contains(fn ($r) => in_array($r->name, ['Student', 'Parent'], true));
    }

    // ─── Delegations (Access Control → Delegations) ──────────────────────────

    /**
     * Ids of the users whose work this user currently covers in $module
     * (see AccessDelegation::MODULES). Empty for nearly everyone.
     *
     * @return array<int,int>
     */
    public function coveredUserIds(string $module): array
    {
        return app(\App\Services\Rbac\DelegationService::class)->coveredUserIds($this, $module);
    }

    /** True when this user currently covers $ownerId's work in $module. */
    public function covers(?int $ownerId, string $module): bool
    {
        return $ownerId !== null
            && app(\App\Services\Rbac\DelegationService::class)->covers($this, (int) $ownerId, $module);
    }

    /** Own id plus everyone covered in $module — "whose records may this user work on". */
    public function actingIds(string $module): array
    {
        return app(\App\Services\Rbac\DelegationService::class)->actingIds($this, $module);
    }

    /**
     * Discard the cached permission set (call after syncing roles/permissions).
     */
    public function clearPermissionCache(): static
    {
        $this->permissionCache = null;
        return $this;
    }

    // ─── Role helpers (new pivot-based) ──────────────────────────────────────

    /**
     * Check if the user is a SuperAdmin (bypasses all permission checks).
     */
    public function isSuperAdmin(): bool
    {
        return $this->roles->contains('name', 'Administrator');
    }

    public function hasRole(string $roleName): bool
    {
        return $this->roles->contains('name', $roleName);
    }

    public function hasAnyRole(array $roleNames): bool
    {
        return $this->roles->contains(fn($r) => in_array($r->name, $roleNames));
    }

    /**
     * Check if the user has a specific permission (via any assigned role).
     * SuperAdmins bypass this check. Results are cached for the request lifetime.
     */
    public function hasPermission(string $permission): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if ($this->permissionCache === null) {
            $this->loadPermissions();
        }

        return isset($this->permissionCache[$permission]);
    }

    /**
     * Check if the user has any of the given permissions.
     */
    public function hasAnyPermission(array $permissions): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if ($this->permissionCache === null) {
            $this->loadPermissions();
        }

        foreach ($permissions as $p) {
            if (isset($this->permissionCache[$p])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the user has ALL of the given permissions.
     */
    public function hasAllPermissions(array $permissions): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if ($this->permissionCache === null) {
            $this->loadPermissions();
        }

        foreach ($permissions as $p) {
            if (! isset($this->permissionCache[$p])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Return all cached permission names as a flat array.
     * Useful for passing to the frontend (Inertia shared data).
     */
    public function getPermissions(): array
    {
        if ($this->isSuperAdmin()) {
            return Permission::pluck('name')->all();
        }

        if ($this->permissionCache === null) {
            $this->loadPermissions();
        }

        return array_keys($this->permissionCache);
    }

    /**
     * Deterministic "headline" role: the highest-priority role per
     * config('rbac.role_priority'), then alphabetical. Never rely on the
     * arbitrary order the pivot returns roles in.
     */
    public function primaryRole(): ?Role
    {
        $priority = array_flip((array) config('rbac.role_priority', []));

        return $this->roles
            ->sortBy(fn ($r) => sprintf('%05d|%s', $priority[$r->name] ?? 9999, mb_strtolower($r->name)))
            ->first();
    }

    public function getRoleName(): string
    {
        return $this->primaryRole()?->name ?? '';
    }

    /**
     * Plantilla staff who are paid through the Payroll Workbench. A role/office account flagged
     * payroll_excluded (the same person is paid through their personal account) is never included.
     */
    public function scopeOnPayroll($query)
    {
        return $query->whereIn('emp_category', ['Plantilla Teaching', 'Plantilla Non-Teaching'])
            ->where('payroll_excluded', false);
    }

    public function scopeHavingRole($query, string $roleName)
    {
        return $query->whereHas('roles', fn($q) => $q->where('name', $roleName));
    }

    /** Same as havingRole() but by role id — replaces FIND_IN_SET(role_id) on the legacy CSV column. */
    public function scopeHavingRoleId($query, int|string $roleId)
    {
        return $query->whereHas('roles', fn ($q) => $q->where('roles.id', $roleId));
    }

    public function scopeHavingPermission($query, string $permission)
    {
        return $query->where(function ($q) use ($permission) {
            $q->whereHas('roles', fn ($r) => $r->where('name', 'Administrator'))
              ->orWhereHas('roles.permissions', fn ($p) => $p->where('name', $permission));
        });
    }

    /**
     * Exclude mobile-app-only accounts (Parent/Student) — for staff/employee
     * dropdowns, issuance recipients, and any other employee-facing list.
     *
     * Prefers the explicit account_type column (set at creation time, so it
     * can't be knocked out by a later role change — e.g. a staff member who
     * is also tagged Parent because their own child is enrolled). Falls back
     * to the role-based check for rows backfill hasn't reached yet, so this
     * stays correct immediately after the account_type column ships, with no
     * dependency on backfill ordering.
     */
    public function scopeEmployees($query)
    {
        return $query->where(function ($q) {
            $q->where('account_type', 'employee')
                ->orWhere(function ($q2) {
                    $q2->whereNull('account_type')
                        ->whereDoesntHave('roles', fn ($r) => $r->whereIn('name', ['Student', 'Parent']));
                });
        });
    }

    /** Instance form of scopeEmployees(): true for staff/faculty accounts, false for students and parents. */
    public function isEmployeeAccount(): bool
    {
        if ($this->account_type !== null) {
            return $this->account_type === 'employee';
        }

        return ! $this->hasAnyRole(['Student', 'Parent']);
    }

    // ─── HR / Payroll Relationships ────────────────────────────────────────────

    public function calendarConnection()
    {
        return $this->hasOne(\App\Models\Calendar\GoogleCalendarConnection::class);
    }

    public function studyLeavePeriods()
    {
        return $this->hasMany(\App\Models\HR\StudyLeavePeriod::class)->orderByDesc('date_from');
    }

    public function employeeProfile()
    {
        return $this->hasOne(\App\Models\HR\EmployeeProfile::class);
    }

    public function employeeSchedules()
    {
        return $this->hasMany(\App\Models\HR\EmployeeSchedule::class);
    }

    public function serviceRecordEntries()
    {
        return $this->hasMany(\App\Models\HR\ServiceRecordEntry::class)
            ->orderBy('service_from');
    }

    public function praiseCommitteeMemberships()
    {
        return $this->hasMany(\App\Models\PraiseCommitteeMember::class);
    }

    public function isPraiseCommitteeMember(string $level = 'campus'): bool
    {
        return \App\Models\PraiseCommitteeMember::activeAt($level)
            ->where('user_id', $this->id)
            ->exists();
    }

    public function isPraiseCommitteeChair(string $level = 'campus'): bool
    {
        return \App\Models\PraiseCommitteeMember::activeAt($level)
            ->where('user_id', $this->id)
            ->where('is_chairperson', true)
            ->exists();
    }

    public function isPraiseCommitteeSecretariat(string $level = 'campus'): bool
    {
        return \App\Models\PraiseCommitteeMember::activeAt($level)
            ->where('user_id', $this->id)
            ->where('is_secretariat', true)
            ->exists();
    }

    public function isPraiseSpecialistFor(int $awardTypeId, ?string $specialistRole = null): bool
    {
        return \App\Models\PraiseCommitteeMember::activeSpecialistsFor($awardTypeId, $specialistRole)
            ->where('user_id', $this->id)
            ->exists();
    }

    public function serviceRecordActions()
    {
        return $this->hasMany(\App\Models\HR\ServiceRecordAction::class)
            ->orderBy('effective_from');
    }

    public function serviceRecordVersions()
    {
        return $this->hasMany(\App\Models\HR\ServiceRecordVersion::class)
            ->latest('version');
    }

    public function dtrRecords()
    {
        return $this->hasMany(\App\Models\HR\DtrRecord::class);
    }

    public function leaveCredits()
    {
        return $this->hasMany(\App\Models\HR\LeaveCredit::class);
    }

    public function leaveApplications()
    {
        return $this->hasMany(\App\Models\HR\LeaveApplication::class);
    }


    // ─── SALN Relationships ───────────────────────────────────────────────────

    public function salnRecords()
    {
        return $this->hasMany(\App\Models\SALN\SalnRecord::class);
    }

    // ─── Chat Relationships ───────────────────────────────────────────────────

    public function conversations()
    {
        return $this->belongsToMany(Conversation::class, 'conversation_user')
            ->withPivot(['last_read_at', 'left_at'])
            ->withTimestamps()
            ->whereNull('conversation_user.left_at')
            ->latest('conversations.updated_at');
    }

    public function sentMessages()
    {
        return $this->hasMany(Message::class, 'sender_id');
    }

    public function pushSubscriptions()
    {
        return $this->hasMany(\App\Models\PushSubscription::class);
    }
}
