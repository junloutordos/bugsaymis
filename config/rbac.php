<?php

/*
|--------------------------------------------------------------------------
| RBAC configuration
|--------------------------------------------------------------------------
|
| `self_service` — permissions every ACTIVE EMPLOYEE account holds implicitly,
| independent of the roles assigned. They cover filing / viewing one's OWN
| requests only; they never grant approver or manager capability. This is what
| keeps a user with e.g. "FAD Chief" (or any mix of approver roles) able to file
| their own requests without also needing the "Staff" role.
|
| `role_priority` — deterministic order used to pick a user's "primary" role
| (shown as the headline role / legacy `auth.user.role`). Roles not listed sort
| after the listed ones, alphabetically.
|
*/

return [
    'self_service' => [
        // Facility / Work / Service requests (GSU module)
        'facilities.view',
        'facilities.create',
        // Vehicle requests
        'vehicles.view',
        'vehicles.create',
        // Messengerial requests
        'messengerial.view',
        'messengerial.create',
        // IT job requests
        'it.requests.view',
        'it.requests.create',
        // Submission Rating Report: members log their own documents and see their own ratings.
        // Rating/signing is by identity (unit head / ACIDAA / CID Chief), never by this permission.
        'submission-rating.view',
        'submission-rating.submit',
        // Committees: every active employee can open My Committees (empty state when they hold no seat).
        'committees.my',
    ],

    'role_priority' => [
        'Administrator',
        'OCD',
        'DivisionChief',
        'CID Chief',
        'FAD Chief',
        'GSU Head',
        'HR',
        'MIS',
        'Registrar',
        'Faculty',
        'Staff',
    ],

    // Role that finally decides a stage when the natural approver is the
    // requester themselves (self-approval is always blocked).
    'escalation_role' => 'OCD',

    // The old "Act as <person>" identity swap (Substitutions page). OFF: covering for someone is now done
    // with Access Control → Delegations, where the covering person stays themselves (own audit trail, own
    // PIN and signature). Kept behind a switch only so the code and its history are not lost.
    'act_as_enabled' => (bool) env('RBAC_ACT_AS_ENABLED', false),
];
