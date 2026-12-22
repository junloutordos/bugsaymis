<?php

/*
 * Web routes, one file per area. They are loaded in this order, and order matters:
 * the first matching route wins, so keep fixed paths above wildcard ones.
 */

require __DIR__.'/web/public.php';
require __DIR__.'/web/session-tools.php';

Route::middleware(['auth', 'pshs.email'])->group(function () {
    require __DIR__.'/web/general.php';
    require __DIR__.'/web/delegation-and-inbox.php';
    require __DIR__.'/web/students.php';
    require __DIR__.'/web/documents-and-requests.php';
    require __DIR__.'/web/administration.php';
    require __DIR__.'/web/attendance-capture.php';
    require __DIR__.'/web/performance-and-recruitment.php';
});

require __DIR__.'/web/learning-and-rewards.php';
require __DIR__.'/web/hr.php';
require __DIR__.'/web/payroll-org-attendance.php';
require __DIR__.'/web/sis-and-api.php';
require __DIR__.'/web/student-portal.php';

require __DIR__.'/chat.php';
require __DIR__.'/saln.php';
require __DIR__.'/faculty-loading.php';
require __DIR__.'/ipcr-v2.php';
require __DIR__.'/submission-rating.php';
require __DIR__.'/ams.php';
require __DIR__.'/planning.php';
require __DIR__.'/quiz.php';
require __DIR__.'/ppmp.php';
require __DIR__.'/procurement.php';
require __DIR__.'/supply.php';
require __DIR__.'/property.php';
require __DIR__.'/registrar.php';
require __DIR__.'/homeroom-attendance.php';
require __DIR__.'/scm.php';
require __DIR__.'/cid.php';
require __DIR__.'/administration.php';
require __DIR__.'/policies.php';
require __DIR__.'/science-lab.php';
require __DIR__.'/meetings.php';
require __DIR__.'/discipline.php';
require __DIR__.'/residence-hall.php';
require __DIR__.'/alp.php';
require __DIR__.'/software-requests.php';
require __DIR__.'/request-center.php';

require __DIR__.'/web/monitoring.php';

require __DIR__.'/auth.php';
