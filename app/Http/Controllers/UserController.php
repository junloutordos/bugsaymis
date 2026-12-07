<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Role;
use App\Models\Division;
use App\Models\Office;
use App\Models\FacultyLoading\SalarySchedule;
use App\Services\Atlas\WorkspaceProvisioningService;
use App\Services\DigitalSignatureService;
use App\Services\Rbac\RoleAssignmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class UserController extends Controller
{
    public function index()
    {
        // Exclude users explicitly marked as 'inactive'
        $users = User::with(['roles:id,name', 'division.divisionchief', 'office', 'employeeProfile'])
            ->select('id', 'name', 'prenominal_title', 'postnominal_title', 'sex', 'email', 'badge_id', 'employee_no', 'employee_idno_new', 'role_id', 'position', 'specialization', 'division_id', 'office_id', 'profile_picture', 'electronic_signature', 'status', 'emp_category', 'created_at')
            ->where('status', '<>', 'inactive')
            ->get();

        // For dropdowns
        $roles = Role::select('id', 'name', 'description')->orderBy('name')->get();
        $divisions = Division::where('status', 'active') // 👈 only active divisions
            ->select('id', 'division_name')
            ->get();

        // Offices for dependent dropdown
        $offices = Office::select('id', 'name', 'division_id')->get();

        return Inertia::render('Users/Index', [
            'users'     => $users,
            'roles'     => $roles,
            'canAssignRoles' => (bool) auth()->user()?->hasPermission('roles.assign'),
            'divisions' => $divisions,
            'offices'   => $offices,
        ]);
    }

    /**
     * Show the employees list page (same data as users.index but labelled for HR/Employees).
     * Accessible to administrators only.
     */
    public function employeesIndex()
    {
        // Exclude users explicitly marked as 'inactive' for the employees list as well
        $users = User::with(['roles:id,name', 'division.divisionchief', 'office', 'employeeProfile', 'studyLeavePeriods'])
            ->select('id', 'name', 'prenominal_title', 'postnominal_title', 'sex', 'email', 'badge_id', 'employee_no', 'employee_idno_new', 'role_id', 'position', 'specialization',
                     'division_id', 'office_id', 'profile_picture', 'electronic_signature',
                     'status', 'emp_category', 'salary_grade', 'salary_step', 'on_study_leave', 'created_at')
            ->where('status', '<>', 'inactive')
            ->get()
            ->each(function ($u) {
                $u->setAttribute('study_leave', $u->studyLeavePeriods->map->toTag()->values());
                $u->unsetRelation('studyLeavePeriods');
            });

        $roles = Role::select('id', 'name', 'description')->orderBy('name')->get();
        $divisions = Division::where('status', 'active')
            ->select('id', 'division_name')
            ->get();
        $offices = Office::select('id', 'name', 'division_id')->get();

        // Active salary schedule rows for the salary grade assignment modal
        $salaryGrades = SalarySchedule::where('is_current', true)
            ->orderBy('salary_grade')
            ->orderBy('step')
            ->get(['id', 'salary_grade', 'step', 'monthly_rate', 'schedule_name']);

        return Inertia::render('Users/Index', [
            'users'        => $users,
            'roles'        => $roles,
            'canAssignRoles' => (bool) auth()->user()?->hasPermission('roles.assign'),
            'divisions'    => $divisions,
            'offices'      => $offices,
            'salaryGrades' => $salaryGrades,
            'pageTitle'    => 'List of Employees',
            'headerTitle'  => 'List of Employees',
        ]);
    }

    /**
     * HR/Admin-facing CR-80 employee ID card preview/print page for any
     * employee (as opposed to profile.id-card, which is self-service).
     * Uses employee_idno_new — never employee_no (payroll's identifier).
     */
    public function idCard(User $user)
    {
        // Lazily issue the verification token on first render, same as the
        // self-service card — the QR must never encode employee_idno_new.
        if (empty($user->id_verification_token)) {
            $user->forceFill(['id_verification_token' => Str::random(48)])->save();
        }

        $verifyUrl = route('employee.verify', $user->id_verification_token);
        $qrSvg = (string) \SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')->size(240)->margin(0)->generate($verifyUrl);

        $division = $user->division_id ? Division::find($user->division_id) : null;
        $office   = $user->office_id ? Office::find($user->office_id) : null;

        $pdsInfo = null;
        $pdsId   = \App\Models\Pds::where('user_id', $user->id)->value('id');
        if ($pdsId) {
            $pdsInfo = \App\Models\PDSPersonalInfo::where('pds_id', $pdsId)
                ->first([
                    'date_of_birth',
                    'residential_house', 'residential_street', 'residential_subdivision',
                    'residential_barangay', 'residential_city', 'residential_province', 'residential_zip_code',
                ]);
        }

        $profile = $user->employeeProfile;

        $ocd = User::whereHas('roles', fn ($q) => $q->where('name', 'OCD'))->first();
        $signatures = app(DigitalSignatureService::class);

        return Inertia::render('Profile/IdCard', [
            'employee' => [
                'name'                 => mb_strtoupper($user->name),
                'position'             => $user->position,
                'employee_no'          => $user->employee_idno_new,
                'division'             => $division?->division_name,
                'office'               => $office?->name,
                'profile_picture'      => $user->profile_picture,
                'is_active'            => $user->status !== 'inactive',
                'date_of_birth'        => $pdsInfo?->date_of_birth ? \Carbon\Carbon::parse($pdsInfo->date_of_birth)->format('F j, Y') : null,
                'residential_address'  => EmployeeIdController::formatAddress($pdsInfo),
            ],
            'emergency' => [
                'contact_name'    => $profile?->emergency_contact_name,
                'contact_phone'   => $profile?->emergency_contact_phone,
                'contact_address' => $profile?->emergency_contact_address,
            ],
            'qr_svg'     => $qrSvg,
            'verify_url' => $verifyUrl,
            'back_route' => route('hr.employees.index'),
            'ocd'        => [
                'name'          => $ocd ? EmployeeIdController::formatDirectorName($ocd) : null,
                'position'      => $ocd?->position ?? 'Campus Director',
                'signature_uri' => $ocd ? $signatures->getSignatureDataUri($ocd) : null,
            ],
        ]);
    }

    public function assignSalaryGrade(Request $request, User $user)
    {
        $data = $request->validate([
            'salary_grade' => 'required|integer|min:1|max:33',
            'salary_step'  => 'required|integer|min:1|max:8',
        ]);

        $user->update($data);

        return back()->with('success', 'Salary grade updated successfully.');
    }

    /**
     * Show users marked as inactive (Administrator only).
     */
    public function inactiveIndex()
    {
        $users = User::with(['roles:id,name', 'division.divisionchief', 'office', 'employeeProfile'])
            ->select('id', 'name', 'prenominal_title', 'postnominal_title', 'sex', 'email', 'badge_id', 'employee_no', 'employee_idno_new', 'role_id', 'position', 'specialization', 'division_id', 'office_id', 'profile_picture', 'electronic_signature', 'created_at', 'status', 'emp_category')
            ->where('status', 'inactive')
            ->get();

        $roles = Role::select('id', 'name', 'description')->orderBy('name')->get();
        $divisions = Division::where('status', 'active')
            ->select('id', 'division_name')
            ->get();
        $offices = Office::select('id', 'name', 'division_id')->get();

        return Inertia::render('Users/Index', [
            'users'     => $users,
            'roles'     => $roles,
            'canAssignRoles' => (bool) auth()->user()?->hasPermission('roles.assign'),
            'divisions' => $divisions,
            'offices'   => $offices,
            'pageTitle' => 'Inactive Users',
            'headerTitle' => 'Inactive Users',
        ]);
    }

    /**
     * Store a new employee created by HR (minimal fields).
     * Allows HR to add employee records without assigning system credentials/roles.
     */
    public function employeesStore(Request $request, WorkspaceProvisioningService $provisioning)
    {
        $data = $request->validate([
            'name'           => 'required|string|max:255',
            'sex'            => 'nullable|in:Male,Female',
            'employee_no'    => ['nullable','string','max:50','unique:users,employee_no'],
            'position'       => 'nullable|string|max:255',
            'specialization' => 'nullable|string|max:150',
            'division_id'    => 'nullable|exists:divisions,id',
            'office_id'      => 'nullable|exists:offices,id',
            'emp_category'   => 'nullable|in:Plantilla Teaching,Plantilla Non-Teaching,COS Teaching,COS Non Teaching',
            'role_ids'       => 'nullable|array',
            'role_ids.*'     => 'integer|exists:roles,id',
        ]);

        $roleIds = $this->assignableRoleIds($request, $data);

        // Placeholder — overwritten below once the Workspace account is created.
        $data['email'] = 'pending-'.Str::uuid().'@crc.pshs.edu.ph';

        // Login is Google SSO only (see Auth\GoogleAuthController) — this
        // password is never used to sign in, same throwaway pattern as there.
        $data['password'] = Hash::make(Str::random(16));

        // Roles are only applied below when the actor holds roles.assign; otherwise the
        // account starts with none (every active employee still has self-service access).
        $data['role_id'] = null;
        $data['badge_id'] = null;
        $data['account_type'] = 'employee';

        $user = User::create($data);
        if (empty($user->employee_no)) {
            $user->update(['employee_no' => 'pshscrc13-00' . $user->id]);
        }

        if ($roleIds !== null) {
            app(RoleAssignmentService::class)->sync($user, $roleIds, $request->user(), 'employee-create');
        }

        $provisioned = $provisioning->provisionEmployee($user->id);

        $message = $provisioned
            ? "Employee created. Google account: {$provisioned['email']} — temporary password: {$provisioned['temp_password']} (shown once, share directly with the employee, not by email)."
            : 'Employee created, but the Google account could not be auto-created — set their email manually and try again from Workspace Sync.';

        return redirect()->route('hr.employees.index')->with('success', $message);
    }

    /**
     * Return a lightweight JSON list of users for select/dropdowns.
     * Accessible to authenticated users.
     */
    public function selectList(Request $request)
    {
        $query = User::query()->employees()->select('id', 'name', 'badge_id', 'office_id')
            ->with('office:id,name')
            ->where('status', '<>', 'inactive');

        // optional filter by emp_category or search
        if ($request->filled('emp_category')) {
            $query->where('emp_category', $request->input('emp_category'));
        }
        if ($request->filled('q')) {
            $q = $request->input('q');
            $query->where(function ($w) use ($q) {
                $w->where('name', 'like', "%{$q}%")->orWhere('badge_id', 'like', "%{$q}%");
            });
        }

        $users = $query->orderBy('name')->get()->map(function ($u) {
            return [
                'id' => $u->id,
                'name' => $u->name,
                'badge_id' => $u->badge_id,
                'office_id' => $u->office_id,
                'office' => $u->office?->name,
            ];
        });

        return response()->json($users);
    }

    public function store(Request $request, WorkspaceProvisioningService $provisioning)
    {
        // The Employees form omits this field entirely, which posts "" rather
        // than null — normalize so `nullable` actually takes effect below.
        if ($request->input('email') === '') {
            $request->merge(['email' => null]);
        }

        $data = $request->validate([
            'sex'                => 'nullable|in:Male,Female',
            'name'               => 'required|string|max:255',
            'prenominal_title'   => 'nullable|string|max:50',
            'postnominal_title'  => 'nullable|string|max:100',
            // Leave blank to auto-provision a real Google Workspace account instead.
            'email'              => 'nullable|email|unique:users,email',
            'emp_category'       => 'nullable|in:Plantilla Teaching,Plantilla Non-Teaching,COS Teaching,COS Non Teaching',
            'badge_id'           => ['nullable','string','max:64','regex:/^[A-Za-z0-9_\\-]+$/','unique:users,badge_id'],
            'employee_no'        => ['nullable','string','max:50','unique:users,employee_no'],
            'position'           => 'nullable|string|max:255',
            'specialization'     => 'nullable|string|max:150',
            'division_id'        => 'nullable|exists:divisions,id',
            'office_id'          => 'nullable|exists:offices,id',
            'role_ids'           => 'nullable|array',
            'role_ids.*'         => 'integer|exists:roles,id',
        ]);

        $roleIds = $this->assignableRoleIds($request, $data);

        $data['account_type'] = 'employee';
        $needsProvisioning = empty($data['email']);

        if ($needsProvisioning) {
            // Placeholder — unique() above already ran, so this is safe;
            // overwritten below once the Workspace account is created.
            $data['email'] = 'pending-'.Str::uuid().'@crc.pshs.edu.ph';
        }

        // Login is Google SSO only (see Auth\GoogleAuthController) — this
        // password is never used to sign in, same throwaway pattern as there.
        $data['password'] = Hash::make(Str::random(16));

        $user = User::create($data);
        if (empty($user->employee_no)) {
            $user->update(['employee_no' => 'pshscrc13-00' . $user->id]);
        }

        if ($roleIds !== null) {
            app(RoleAssignmentService::class)->sync($user, $roleIds, $request->user(), 'user-create');
        }

        $message = 'User created successfully';

        if ($needsProvisioning) {
            $provisioned = $provisioning->provisionEmployee($user->id);

            $message = $provisioned
                ? "User created. Google account: {$provisioned['email']} — temporary password: {$provisioned['temp_password']} (shown once, share directly with the employee, not by email)."
                : 'User created, but the Google account could not be auto-created — set their email manually and try again from Workspace Sync.';
        }

        return redirect()->route('users.index')->with('success', $message);
    }

    public function update(Request $request, $id, WorkspaceProvisioningService $provisioning)
    {
        $this->applyUserUpdate($request, $id, $provisioning);

        return redirect()->route('users.index')->with('success', 'User updated successfully');
    }

    /**
     * Same save as update(), but redirects back to the Employees module
     * instead of the Users module — used when the edit was made from
     * /hr/employees so the redirect doesn't drop the user into /users.
     */
    public function employeesUpdate(Request $request, $id, WorkspaceProvisioningService $provisioning)
    {
        $this->applyUserUpdate($request, $id, $provisioning);

        return redirect()->route('hr.employees.index')->with('success', 'User updated successfully');
    }

    private function applyUserUpdate(Request $request, $id, WorkspaceProvisioningService $provisioning): User
    {
        $user = User::findOrFail($id);

        $data = $request->validate([
            'sex'                => 'nullable|in:Male,Female',
            'name'               => 'required|string|max:255',
            'prenominal_title'   => 'nullable|string|max:50',
            'postnominal_title'  => 'nullable|string|max:100',
            'email'              => 'required|email|unique:users,email,' . $user->id,
            'emp_category'       => 'nullable|in:Plantilla Teaching,Plantilla Non-Teaching,COS Teaching,COS Non Teaching',
            'badge_id'           => ['nullable','string','max:64','regex:/^[A-Za-z0-9_\\-]+$/','unique:users,badge_id,' . $user->id],
            'employee_no'        => ['nullable','string','max:50','unique:users,employee_no,' . $user->id],
            'employee_idno_new'  => ['nullable','string','max:30','regex:/^E13-\d{4}-\d{2}-\d{3,}$/','unique:users,employee_idno_new,' . $user->id],
            'position'           => 'nullable|string|max:255',
            'specialization'     => 'nullable|string|max:150',
            'division_id'        => 'nullable|exists:divisions,id',
            'office_id'          => 'nullable|exists:offices,id',
            'status'             => 'nullable|in:active,inactive',
            'emergency_contact_name'    => 'nullable|string|max:150',
            'emergency_contact_phone'   => 'nullable|string|max:20',
            'emergency_contact_address' => 'nullable|string|max:255',
            'role_ids'                  => 'nullable|array',
            'role_ids.*'                => 'integer|exists:roles,id',
        ]);

        $roleIds = $this->assignableRoleIds($request, $data);

        $emergencyContact = array_filter([
            'emergency_contact_name'    => $data['emergency_contact_name'] ?? null,
            'emergency_contact_phone'   => $data['emergency_contact_phone'] ?? null,
            'emergency_contact_address' => $data['emergency_contact_address'] ?? null,
        ], fn ($v) => $v !== null);
        unset($data['emergency_contact_name'], $data['emergency_contact_phone'], $data['emergency_contact_address']);

        $previousStatus = $user->status;
        $user->update($data);

        if ($roleIds !== null) {
            app(RoleAssignmentService::class)->sync($user, $roleIds, $request->user(), 'user-edit');
        }

        if (! empty($emergencyContact)) {
            $user->employeeProfile()->updateOrCreate(['user_id' => $user->id], $emergencyContact);
        }

        // Keep the Workspace account's lifecycle in sync when status is
        // changed from this general edit form too, not just the dedicated
        // destroy()/activate() actions below.
        if (isset($data['status']) && $data['status'] !== $previousStatus) {
            if ($data['status'] === 'inactive') {
                $provisioning->suspendEmployee($user->id);
            } else {
                $provisioning->reactivateEmployee($user->id);
            }
        }

        return $user;
    }

    public function destroy($id, WorkspaceProvisioningService $provisioning)
    {
        $user = User::findOrFail($id);
        // soft-delete by setting status to inactive so record is preserved
        $user->status = 'inactive';
        $user->save();

        $provisioning->suspendEmployee($user->id);

        return back()->with('success', 'User marked as inactive.');
    }

    /**
     * Reactivate a user previously marked inactive.
     */
    public function activate($id, WorkspaceProvisioningService $provisioning)
    {
        $user = User::findOrFail($id);
        $user->status = 'active';
        $user->save();

        $provisioning->reactivateEmployee($user->id);

        return back()->with('success', 'User reactivated.');
    }

    public function uploadSignature(Request $request, User $user)
    {
        $request->validate([
            'signature_base64' => ['required', 'string', 'starts_with:data:image/png;base64,'],
        ]);

        app(DigitalSignatureService::class)->saveSignatureImage($user, $request->signature_base64);

        return redirect()->route('users.index')->with('success', 'Electronic signature uploaded.');
    }

    /**
     * HR/Admin-facing profile photo update for any user — mirrors
     * StudentController::updatePhoto (base64 JSON, never multipart/form-data,
     * since Cloudflare WAF blocks multipart uploads on this app).
     */
    public function updatePhoto(Request $request, User $user)
    {
        $request->validate(['photo_base64' => 'required|string']);

        $dataUri = $request->input('photo_base64');
        if (! preg_match('/^data:(image\/[\w+\-]+);base64,(.+)$/s', $dataUri, $m)) {
            return response()->json(['error' => 'Invalid image data'], 422);
        }

        $mime   = $m[1];
        $ext    = str_contains($mime, 'png') ? 'png' : (str_contains($mime, 'webp') ? 'webp' : 'jpg');
        $binary = base64_decode($m[2]);

        $existing = $user->profile_picture;
        if ($existing && Storage::disk('s3')->exists($existing)) {
            Storage::disk('s3')->delete($existing);
        }

        $s3Key = "profile_pictures/{$user->id}_" . time() . ".{$ext}";
        Storage::disk('s3')->put($s3Key, $binary, ['ContentType' => $mime]);

        $user->update(['profile_picture' => $s3Key]);

        return response()->json(['success' => true, 'profile_picture' => $s3Key]);
    }

    /**
     * Role ids from the Create/Edit form, or null when the actor may not assign
     * roles (or the form didn't include the roles step). `role_ids` is always
     * stripped from $data so it never reaches mass assignment.
     */
    private function assignableRoleIds(Request $request, array &$data): ?array
    {
        $submitted = $request->has('role_ids');
        unset($data['role_ids']);

        if (! $submitted || ! $request->user()?->hasPermission('roles.assign')) {
            return null;
        }

        return array_map('intval', (array) $request->input('role_ids', []));
    }
}
