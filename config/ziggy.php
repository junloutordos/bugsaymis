<?php

// Ziggy route groups. `guest` is the only route map embedded in the HTML of
// unauthenticated responses (see resources/views/app.blade.php) — it covers
// the pages and device/kiosk flows that are reachable without a user session.
// Signed-in users get the full map. Add a pattern here when a new public page
// calls route() with a name that is not already covered.
return [
    'groups' => [
        'guest' => [
            'login', 'password.*', 'verification.*', 'logout', 'auth.google*',
            'sanctum.csrf-cookie', 'health',
            'developer', 'public.card', 'privacy.public', 'account-deletion.public',
            'atlasgo.download', 'dyna.*',
            'gad-data', 'enrollment-application.*', 'recruitment.public.*',
            'csm.survey.*', 'request-center.public.*', 'request-center.display*', 'request-center.line.*', 'ams.activities.evaluate.*', 'ams.certificates.verify',
            'quiz.join*', 'quiz.lookup-pin', 'quiz.play*', 'quiz.players.join', 'quiz.questions.*image', 'quiz.cover',
            'student-portal.*', 'student-attendance.kiosk*', 'student-attendance.scan', 'student-attendance.self-scan',
            'student-attendance.link.*', 'student-attendance.student.photo', 'student-attendance.employee.photo',
            'student-attendance.directory.*',
            'clinic.kiosk*', 'guidance.kiosk*', 'kiosk.gantimpala.*',
            'library.kiosk*', 'library.collections.kiosk*',
            'coa.verify*', 'document.verify*', 'employee.verify', 'verify.pdf-check',
            'hr.document-requests.verify', 'issuances.verify*', 'itjr.verify',
            'it-job-requests.dc.*', 'it-job-requests.ocd.*',
        ],
    ],
];
