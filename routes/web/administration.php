<?php

use App\Http\Controllers\UserController;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// ─── RBAC Admin Pages (Inertia) ───────────────────────────────────────────────
Route::middleware(['auth', 'permission:roles.assign'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        // Access Control hub — replaces the separate Roles / Assign Roles / User Roles screens.
        Route::get('/access', [\App\Http\Controllers\Admin\AccessControlController::class, 'index'])->name('access');
        Route::redirect('/roles',        '/admin/access?tab=roles')->name('roles');
        Route::redirect('/assign-roles', '/admin/access?tab=users')->name('assign-roles');
        // Permission catalog (define/rename permission strings) stays a standalone developer-facing screen.
        Route::get('/permissions', fn () => Inertia::render('Admin/Roles/Permissions'))->name('permissions');
    });
// ─────────────────────────────────────────────────────────────────────────────

// ─── RBAC Admin API ───────────────────────────────────────────────────────────
Route::middleware(['auth', 'permission:roles.assign'])
    ->prefix('admin/rbac')
    ->name('admin.rbac.')
    ->group(function () {
        // Roles
        Route::get('/roles',                                   [\App\Http\Controllers\Admin\RoleController::class, 'index'])->name('roles.index');
        Route::post('/roles',                                  [\App\Http\Controllers\Admin\RoleController::class, 'store'])->middleware('mfa.fresh')->name('roles.store');
        Route::get('/roles/{role}',                            [\App\Http\Controllers\Admin\RoleController::class, 'show'])->name('roles.show');
        Route::put('/roles/{role}',                            [\App\Http\Controllers\Admin\RoleController::class, 'update'])->middleware('mfa.fresh')->name('roles.update');
        Route::delete('/roles/{role}',                         [\App\Http\Controllers\Admin\RoleController::class, 'destroy'])->middleware('mfa.fresh')->name('roles.destroy');
        Route::put('/roles/{role}/permissions',                [\App\Http\Controllers\Admin\RoleController::class, 'syncPermissions'])->middleware('mfa.fresh')->name('roles.permissions.sync');
        Route::get('/permissions-all',                         [\App\Http\Controllers\Admin\RoleController::class, 'allPermissions'])->name('permissions.all');

        // Permissions
        Route::get('/permissions',                             [\App\Http\Controllers\Admin\PermissionController::class, 'index'])->name('permissions.index');
        Route::post('/permissions',                            [\App\Http\Controllers\Admin\PermissionController::class, 'store'])->middleware('mfa.fresh')->name('permissions.store');
        Route::put('/permissions/{permission}',                [\App\Http\Controllers\Admin\PermissionController::class, 'update'])->middleware('mfa.fresh')->name('permissions.update');
        Route::delete('/permissions/{permission}',             [\App\Http\Controllers\Admin\PermissionController::class, 'destroy'])->middleware('mfa.fresh')->name('permissions.destroy');

        // User → Role assignment
        Route::get('/users',                                   [\App\Http\Controllers\Admin\UserRoleController::class, 'index'])->name('users.index');
        Route::get('/users/{user}',                            [\App\Http\Controllers\Admin\UserRoleController::class, 'show'])->name('users.show');
        Route::put('/users/{user}/roles',                      [\App\Http\Controllers\Admin\UserRoleController::class, 'sync'])->middleware('mfa.fresh')->name('users.roles.sync');
        Route::get('/roles-list',                              [\App\Http\Controllers\Admin\UserRoleController::class, 'rolesList'])->name('roles.list');
        // Access Control hub data
        Route::get('/matrix',                                  [\App\Http\Controllers\Admin\AccessControlController::class, 'matrix'])->name('matrix');
        Route::put('/matrix',                                  [\App\Http\Controllers\Admin\AccessControlController::class, 'saveMatrix'])->middleware('mfa.fresh')->name('matrix.save');
        Route::post('/simulate',                               [\App\Http\Controllers\Admin\AccessControlController::class, 'simulate'])->name('simulate');
        Route::get('/audit',                                   [\App\Http\Controllers\Admin\AccessControlController::class, 'audit'])->name('audit');
        // Delegations ("Delegate D covers Delegator T's work") — create/end are Administrator-only (checked in the controller).
        Route::get('/delegations',                             [\App\Http\Controllers\Admin\DelegationController::class, 'index'])->name('delegations.index');
        Route::post('/delegations',                            [\App\Http\Controllers\Admin\DelegationController::class, 'store'])->middleware('mfa.fresh')->name('delegations.store');
        Route::post('/delegations/{delegation}/end',           [\App\Http\Controllers\Admin\DelegationController::class, 'end'])->middleware('mfa.fresh')->name('delegations.end');
        Route::post('/roles-preview',                          [\App\Http\Controllers\Admin\UserRoleController::class, 'preview'])->name('roles.preview');
    });

// ─── User suspension (Administrator only) ─────────────────────────────────────
Route::middleware(['auth', 'role:Administrator'])
    ->prefix('admin/users')
    ->name('admin.users.')
    ->group(function () {
        Route::post('/{user}/suspend',   [\App\Http\Controllers\Admin\UserSuspensionController::class, 'suspend'])->middleware('mfa.fresh')->name('suspend');
        Route::post('/{user}/unsuspend', [\App\Http\Controllers\Admin\UserSuspensionController::class, 'unsuspend'])->middleware('mfa.fresh')->name('unsuspend');
    });
// ─────────────────────────────────────────────────────────────────────────────

// ─── System settings (Administrator only; paths are exempt from the maintenance gate) ───
Route::middleware(['auth', 'role:Administrator'])
    ->prefix('admin/settings')
    ->name('admin.settings')
    ->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\SystemSettingsController::class, 'index']);
        Route::put('/{group}', [\App\Http\Controllers\Admin\SystemSettingsController::class, 'update'])->middleware('mfa.fresh')->name('.update');
    });
// ─────────────────────────────────────────────────────────────────────────────

// HR Employees page
Route::middleware(['auth','permission:hr.employees.manage'])->get('/hr/employees', [UserController::class, 'employeesIndex'])->name('hr.employees.index');
Route::middleware(['auth','permission:hr.employees.manage'])->post('/hr/employees', [UserController::class, 'employeesStore'])->middleware('mfa.fresh:role_ids')->name('hr.employees.store');
Route::middleware(['auth','permission:hr.employees.manage'])->put('/hr/employees/{id}', [UserController::class, 'employeesUpdate'])->name('hr.employees.update');
Route::middleware(['auth','permission:hr.employees.manage'])->patch('/hr/employees/{user}/salary-grade', [UserController::class, 'assignSalaryGrade'])->name('hr.employees.salary-grade');
Route::middleware(['auth','permission:hr.employees.manage'])->get('/hr/employees/{user}/id-card', [UserController::class, 'idCard'])->name('hr.employees.id-card');
// Study leave tagging (Full-time / Partial) — drives DTR plotting; see StudyLeaveService
Route::middleware(['auth','permission:hr.employees.manage'])->prefix('hr')->name('hr.employees.study-leave.')->group(function () {
    Route::get('/employees/{user}/study-leave/applications', [\App\Http\Controllers\HR\StudyLeaveController::class, 'applications'])->name('applications');
    Route::post('/employees/{user}/study-leave',             [\App\Http\Controllers\HR\StudyLeaveController::class, 'store'])->name('store');
    Route::put('/study-leave/{period}',                      [\App\Http\Controllers\HR\StudyLeaveController::class, 'update'])->name('update');
    Route::delete('/study-leave/{period}',                   [\App\Http\Controllers\HR\StudyLeaveController::class, 'destroy'])->name('destroy');
    Route::get('/study-leave/{period}/document',             [\App\Http\Controllers\HR\StudyLeaveController::class, 'document'])->name('document');
});

    // Human Resource attendance viewer (scoped for Staff/Faculty)
    Route::middleware('auth')->get('/human-resource/attendance', [\App\Http\Controllers\HumanResource\AttendanceController::class, 'index'])->name('hr.attendance.index');
