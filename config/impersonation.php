<?php

return [
    // Hard cap on one "view as" session.
    'max_minutes' => (int) env('IMPERSONATION_MAX_MINUTES', 60),

    // Routes (by name) that must never run while viewing as another user.
    'blocked_routes' => [
        'password.update',
        'profile.update',
        'profile.signature.pin',
        'profile.signature.save',
        'student-portal.link.submit',
        'users.store',
        'users.update',
        'users.destroy',
        'users.upload_signature',
        'roles.store',
        'roles.update',
        'roles.destroy',
        'admin.rbac.users.roles.sync',
        'admin.rbac.roles.permissions.sync',
        'impersonate.start',
        'impersonate.student.start',
    ],

    // S3 prefix that Rehearsal writes go to instead of the real keys.
    'sandbox_prefix' => 'impersonation-sandbox/',

    // Dev only: lets the admin commit signatures for real / reset the target's PIN.
    'allow_real_commit' => (bool) env('IMPERSONATION_ALLOW_REAL_COMMIT', false),
];
