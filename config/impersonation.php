<?php

return [
    // Hard cap on one "view as" session.
    'max_minutes' => (int) env('IMPERSONATION_MAX_MINUTES', 60),

    // Routes (by name) that must never run while viewing as another user.
    'blocked_routes' => [
        'signature.activity.lock', // locking someone's signing is theirs to do
        'password.update',
        'profile.update',
        'profile.appearance.update',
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
        // An admin viewing as someone must not be able to change that person's second factor.
        'mfa.setup.begin',
        'mfa.setup.confirm',
        'mfa.recovery.regenerate',
        'mfa.devices.destroy',
        'mfa.devices.revoke-all',
        'mfa.passkeys.options',
        'mfa.passkeys.store',
        'mfa.passkeys.update',
        'mfa.passkeys.destroy',
        'impersonate.student.start',
        // An employee's attestation on their own hazard pay basis is theirs alone.
        'my-hazard.confirm',
        'my-hazard.concern',
        'my-hazard.reply',
        // A self-assessment is the employee's own statement.
        'iheat.my.start',
        'iheat.my.draft',
        'iheat.my.submit',
        'iheat.my.restart',
        'iheat.my.evidence.store',
        // A committee decision is the member's own.
        'iheat.review.begin',
        'iheat.review.adjust',
        'iheat.review.decide',
        'iheat.admin.cycles.store',
        'iheat.admin.cycles.close',
        'iheat.admin.rubric.update',
        // Irreversible or real-world actions a student's portal can trigger.
        'student-portal.sos.trigger',
        'student-portal.teacher-evaluations.accept',
        'student-portal.teacher-evaluations.draft',
        'student-portal.teacher-evaluations.submit',
        'student-portal.praise-surveys.submit',
        'student-portal.learn.quiz-attempts.start',
        'student-portal.learn.quiz-attempts.answer',
        'student-portal.learn.quiz-attempts.submit',
        'student-portal.learn.assignments.submit',
        'student-portal.rh-leave-passes.store',
        'student-portal.admission-slips.store',
        'student-portal.admission-slips.destroy',
        // Messages would reach real colleagues under the person's name.
        'chat.conversations.start',
        'chat.conversations.send',
        'chat.conversations.messages.delete',
        'chat.conversations.archive',
    ],

    // S3 prefix that Rehearsal writes go to instead of the real keys.
    'sandbox_prefix' => 'impersonation-sandbox/',

    // Dev only: lets the admin commit signatures for real / reset the target's PIN.
    'allow_real_commit' => (bool) env('IMPERSONATION_ALLOW_REAL_COMMIT', false),
];
