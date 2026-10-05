<?php

/** Curriculum & instruction. */
return [
    [
        'slug'     => 'class-records',
        'title'    => 'Class records',
        'group'    => 'cid',
        'icon'     => 'ClipboardDocumentListIcon',
        'summary'  => 'Record assessments and grades by quarter, submit for checking, and print the class record.',
        'keywords' => ['class record', 'grades', 'assessment', 'quarter', 'grading option', 'compliance', 'ila', 'attendance', 'sign-off', 'submit for review', 'academic unit head', 'cid chief', 'lock quarter', 'final grades', 'co-teacher', 'print', 'school year', 'delete assessment'],
        'access'   => ['roles' => ['Faculty', 'CID Chief', 'OCD']],
        'route'    => 'class-records.page.index',
        'audience' => ['Faculty', 'Academic unit heads', 'CID Chief'],
        'overview' => [
            'A class record holds the quarterly assessments and grades for one subject and one section. Each record uses a grading option that defines the categories and weights. Numeric options turn scores into a grade equivalent. Compliance options record complied or not complied per item and turn it into a percentage and a pass or fail remark. Final grades are truncated to two decimal places, never rounded.',
            'When a school year is no longer current, its class records become read-only. Finish and submit grades before the year is closed.',
        ],
        'flow' => ['Teacher records and submits', 'Academic Unit Head checks', 'CID Chief marks as checked'],
        'tasks' => [
            [
                'id'    => 'create-class-record',
                'title' => 'Create a class record',
                'who'   => 'Faculty',
                'steps' => [
                    'Open My Class Records and choose New Class Record.',
                    'Pick the subject and section from your assignments.',
                    'Select the grading option for the record, then create it. Create the other sections the same way, or use Apply This Setup to Other Sections to copy the structure.',
                ],
                'tip' => 'If another record for the same subject already uses a category, Atlas tells you rather than duplicating it.',
            ],
            [
                'id'    => 'record-grades',
                'title' => 'Add assessments and enter scores',
                'who'   => 'Faculty',
                'steps' => [
                    'Open the record and pick the quarter. Add an assessment with its title, category and activity dates. Dates are limited to the days your class meets.',
                    'Set graded or non-graded, the maximum score, and whether it is a major assessment. For compliance items, mark each student complied, not complied or not applicable.',
                    'Enter each student’s score. The running grade updates as you type.',
                    'Record daily attendance and uniform remarks in the same quarter view.',
                    'Use Add Co-teacher to share the record. Use Copy structure from another section to reuse a setup.',
                ],
                'tip' => 'The Weekly Assessment Tracker limits how many graded and major assessments a section can have per day and per week, so plot your assessments there too.',
            ],
            [
                'id'    => 'submit-signoff',
                'title' => 'Submit, check and sign off',
                'who'   => 'Faculty, Academic unit heads, CID Chief',
                'steps' => [
                    'The teacher chooses Submit for Review and confirms with a PIN. The record shows Awaiting Academic Unit Head.',
                    'The Academic Unit Head chooses Check as Academic Unit Head and confirms with a PIN. The record then shows Awaiting CID Chief.',
                    'The CID Chief chooses Mark as Checked and confirms with a PIN. The record is now Checked.',
                ],
                'tip' => 'An Academic Unit Head can only check records of teachers in their own unit. The same person cannot sign as both Academic Unit Head and CID Chief.',
            ],
            [
                'id'    => 'print-class-record',
                'title' => 'Print a class record',
                'steps' => [
                    'Choose Print on the record’s quarter. The printout uses the campus letterhead, a title with the subject, section, school year and quarter, the grade table, the signatories with their dates, certifications and the legend.',
                    'Export All downloads every quarter. The digital signatures show with a QR code so the printout can be verified.',
                ],
            ],
            [
                'id'    => 'lock-quarter',
                'title' => 'Lock a quarter and delete assessments',
                'steps' => [
                    'Choose Lock Quarter once a quarter’s grades are final. Unlock is available to those allowed to reopen it.',
                    'Deleting an assessment that already has scores needs a reason and approval. The assessment shows Deletion Requested until it is decided.',
                ],
            ],
            [
                'id'    => 'grading-options',
                'title' => 'Manage grading options',
                'who'   => 'CID Chief, Administrators',
                'steps' => [
                    'On Class Records choose Grading Options, then Add New Grading Option.',
                    'Name it and choose which quarters it applies to, the grading mode (Numeric, or Compliance with a pass threshold), the school-year rule (every quarter must pass, or average of all four quarters), and the pass and fail labels.',
                    'Add the categories and sub-categories with their weights.',
                ],
            ],
            [
                'id'    => 'monitor-class-records',
                'title' => 'Monitor class record coverage',
                'who'   => 'CID Chief, Administrators',
                'steps' => [
                    'Open Class Record Monitoring to see, per teaching assignment, whether a class record exists and its status: Not Created, Draft, Submitted or Checked.',
                    'Use the filters and search to find teachers who need follow-up.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'I can’t change a score.', 'a' => 'The quarter may be locked, the record may be submitted, or the school year may be past. The page says which one at the top.'],
            ['q' => 'The Check button is missing.', 'a' => 'Only the Academic Unit Head of a unit covering that teacher sees the first check, and only the CID Chief sees the final one, after the first check.'],
        ],
        'related' => ['weekly-assessment-tracker', 'scm-documents', 'faculty-loading'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'weekly-assessment-tracker',
        'title'    => 'Weekly assessment tracker (WAT)',
        'group'    => 'cid',
        'icon'     => 'CalendarDaysIcon',
        'summary'  => 'Plot assessments by week, stay within the daily and weekly limits, and review each section’s load.',
        'keywords' => ['wat', 'weekly assessment tracker', 'assessment load', 'daily limit', 'weekly limit', 'major', 'review', 'exam window', 'quarter dates', 'print wat'],
        'access'   => ['roles' => ['Faculty', 'CID Chief', 'OCD']],
        'route'    => 'class-records.wat.index',
        'audience' => ['Faculty', 'CID Chief', 'Assistant CID chief for academic affairs'],
        'overview' => [
            'The Weekly Assessment Tracker shows each section’s assessments by week so teachers and CID can keep assessment load fair across subjects. Each section has a limit on graded and major assessments per day and per week, and the tracker shows how many slots are left. Activities plotted in your class records appear here automatically.',
        ],
        'tasks' => [
            [
                'id'    => 'plot-assessments',
                'title' => 'Plot and check a week',
                'who'   => 'Faculty',
                'steps' => [
                    'Open Weekly Assessment Tracker, select a section and use Previous week and Next week.',
                    'Check the graded and major slots left before the section reaches its cap.',
                    'Open My WAT Tracker to see only your own plotted items across your sections, and the room left per section, which is shared with co-teachers.',
                ],
            ],
            [
                'id'    => 'review-wat',
                'title' => 'Review and print',
                'who'   => 'CID Chief, Assistant CID chief for academic affairs',
                'steps' => [
                    'Choose Review All Sections to see every section’s week with its limit flags (Daily limit exceeded, Weekly limit exceeded, Within limits) and review status.',
                    'Open a section, add remarks, and choose Save review to mark it Reviewed.',
                    'Use Print WAT Form for the printable form, which carries the campus letterhead and the signatories.',
                    'Quarter Dates & Exam Windows sets the dates the tracker uses.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'I can’t add an assessment on a date.', 'a' => 'Either the date is not one of the days your class meets, or the section has already reached its daily or weekly limit. Pick another date.'],
        ],
        'related' => ['class-records'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'faculty-loading',
        'title'    => 'Faculty loading and schedules',
        'group'    => 'cid',
        'icon'     => 'UserGroupIcon',
        'summary'  => 'Assign teaching load for a school year, build and approve class schedules, and compute overload pay.',
        'keywords' => ['faculty loading', 'load', 'schedule', 'assignment', 'section', 'subject', 'school year', 'academic unit', 'designation', 'ai generate', 'auto-schedule', 'conforme', 'swap', 'overload', 'phtr', 'load balance', 'bell schedule', 'adjusted day', 'research advisory'],
        'access'   => ['permissions' => ['faculty_loading.view_own', 'faculty_loading.view', 'faculty_loading.manage', 'faculty_loading.approve', 'faculty_loading.setup'], 'roles' => ['CID Chief', 'OCD']],
        'route'    => 'faculty-loading.my-load',
        'audience' => ['Faculty', 'Academic unit heads', 'CID Chief', 'Campus Director'],
        'overview' => [
            'Faculty loading is scoped to a school year. Setup comes first: school years, academic units, designations, subjects, classrooms, sections and the bell schedule. Then loads are assigned, class schedules are built, and the schedule goes through approval. Faculty see their own load and schedule. Overload pay is computed for faculty above full load.',
        ],
        'tasks' => [
            [
                'id'    => 'my-load',
                'title' => 'See your load and schedule',
                'who'   => 'Faculty',
                'steps' => [
                    'Open My Load Assignments to see your assignments, type and units for the term, and whether you have reached full load.',
                    'If you have overload, the page shows the computed pay and whether the Campus Director has approved it.',
                    'Open My Faculty Schedule for your timetable. Choose Sign Conforme on the schedule to sign that you agree with it, and Print to print.',
                ],
            ],
            [
                'id'    => 'assign-load',
                'title' => 'Assign load',
                'who'   => 'CID Chief, Academic unit heads',
                'steps' => [
                    'Open Load Assignments and assign subjects and sections to faculty. Other load, such as research advisories, committee work and designations, is counted in the same total.',
                    'Open Faculty Loads to see each faculty member’s teaching, research, administrative, co-curricular and committee load, with status Full Load, Underload or Overload. Lock and Unlock control edits to a term’s load.',
                ],
            ],
            [
                'id'    => 'build-schedule',
                'title' => 'Build the schedule',
                'who'   => 'CID Chief, Academic unit heads',
                'steps' => [
                    'Open Schedules to place classes by section, faculty, year level or subject, with live conflict checking. Use Assign Schedule for manual placement and Auto-Place Remaining to fill the rest.',
                    'For a first draft, use AI Generate or open AI Schedule Generator. Choose the school year and term, run it, review hard conflicts, unplaced items and section coverage, then save. Saved results are added as tentative schedules and replace existing tentative ones for that term.',
                    'Use Add Non-teaching for non-teaching time, Section Locks to protect finished sections, and Versions to restore an earlier version. Adjusted Day Schedules covers days with a changed schedule.',
                    'Choose Submit to OCD to send the schedule for approval.',
                ],
                'tip' => 'Check the load before generating a schedule. The generator places what the load assignments say; it does not change who teaches what.',
            ],
            [
                'id'    => 'swap-schedule',
                'title' => 'Request a schedule swap',
                'who'   => 'Faculty',
                'steps' => [
                    'On Schedules choose Request Swap, pick the class and the swap partner among valid slots, and submit.',
                    'Swap Requests lists open requests. An approved swap updates both people’s schedules together.',
                ],
            ],
            [
                'id'    => 'overload-pay',
                'title' => 'Compute overload pay',
                'who'   => 'CID Chief, Campus Director',
                'steps' => [
                    'Open Overload Pay and choose New Computation, or Bulk Compute to generate for all overloaded faculty.',
                    'Select the faculty load, the salary grade and step, then Auto-fill Rate. Pay is the hourly rate (annual rate divided by 1,600, times 1.25) times overload hours per week times weeks.',
                    'Submit for approval. The Campus Director approves or rejects, and the computation is then marked as paid.',
                ],
            ],
            [
                'id'    => 'other-pages',
                'title' => 'Other faculty loading pages',
                'who'   => 'CID Chief, Academic unit heads',
                'steps' => [
                    'School Years, Academic Units, Designations, Subjects, Classrooms, Supervisory and Sections hold the setup that load and schedules depend on.',
                    'Faculty List shows faculty and their loads. Research Advisories and Research Requirements track advisory load and the requirements faculty submit; faculty submit theirs under My Research Submissions.',
                    'Faculty Vacancies, Training Records and Salary Schedules keep vacancies, faculty training and the salary schedules that overload pay uses.',
                ],
            ],
            [
                'id'    => 'analytics',
                'title' => 'Use the analytics tools',
                'who'   => 'CID Chief, Academic unit heads',
                'steps' => [
                    'Load Balancing and AI Dashboard show where load is uneven. Schedule Analytics shows load-balance analytics for approval decisions.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'The generator left classes unplaced.', 'a' => 'Open the unplaced list; it names the faculty and subject. Usually a room, a bell period or a faculty availability limit blocks it. Fix that and run again, or place those classes by hand.'],
        ],
        'related' => ['class-records', 'teacher-attendance', 'computer-labs'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'homeroom-advisory',
        'title'    => 'Homeroom advisory attendance',
        'group'    => 'cid',
        'icon'     => 'UsersIcon',
        'summary'  => 'Take daily advisory attendance, run the monthly record on attendance and punctuality, and issue class admission slips.',
        'keywords' => ['homeroom', 'advisory', 'attendance', 'adviser', 'tardy', 'uniform', 'cutting', 'flag ceremony', 'retreat', 'record on attendance and punctuality', 'coordinator', 'admission slip', 'academic calendar', 'excused'],
        'access'   => ['permissions' => ['homeroom-attendance.log', 'homeroom-attendance.coordinator-review', 'homeroom-attendance.admission-slip.issue', 'homeroom-attendance.settings.manage', 'academic-calendar.manage']],
        'route'    => 'homeroom-attendance.my-advisory',
        'audience' => ['Advisers', 'Homeroom coordinators', 'Registrar'],
        'overview' => [
            'Advisers record whole-day attendance for their advisory section. The month’s records roll up into the Record on Attendance and Punctuality, which the Homeroom Unit Coordinator reviews. Subject teachers can mark a student as having cut class, and that shows in the adviser’s daily page. Dates in the academic calendar, such as holidays and suspensions, are respected.',
        ],
        'tasks' => [
            [
                'id'    => 'daily-attendance',
                'title' => 'Take daily attendance',
                'who'   => 'Advisers',
                'steps' => [
                    'Open Daily Attendance, pick your section and the date.',
                    'Use Mark All Present, then change the students who were absent or tardy. Tick Inc. Uniform where it applies and add remarks.',
                    'A badge marks a student a subject teacher recorded as cutting class today.',
                    'Save Attendance. My Advisory is a read-only list of your students.',
                ],
            ],
            [
                'id'    => 'activity-attendance',
                'title' => 'Record activity and ceremony attendance',
                'who'   => 'Advisers',
                'steps' => ['Use Activity Attendance for school activities and Flag Ceremony / Retreat for those events.'],
            ],
            [
                'id'    => 'monthly-report',
                'title' => 'Prepare the monthly report',
                'who'   => 'Advisers',
                'steps' => [
                    'Open Record on Attendance & Punctuality and pick the section and month.',
                    'Choose Generate from Logged Attendance. It lists each student’s days present, excused and unexcused absences, cutting, tardiness and incomplete uniform. Regenerate if you changed attendance afterwards.',
                    'Choose Submit to Coordinator. Print gives the form.',
                ],
            ],
            [
                'id'    => 'coordinator-review',
                'title' => 'Review reports',
                'who'   => 'Homeroom unit coordinator',
                'steps' => [
                    'Open Coordinator Review, find the submitted report, and choose Approve, or Return with remarks to send it back to the adviser.',
                ],
            ],
            [
                'id'    => 'admission-slips',
                'title' => 'Issue a class admission slip',
                'who'   => 'Registrar',
                'steps' => [
                    'Open Class Admission Slips. Students who need a slip are listed under Awaiting Admission Slip, with the infraction and subjects.',
                    'Choose Issue Slip. Set the determination, Excused or Unexcused, then the basis such as a medical certificate or a letter from the parent or guardian, the inclusive dates and the reason. Attach a supporting document if you have one.',
                    'Print the slip. Students can also request slips in AtlasGo, and they then appear here for the Registrar.',
                ],
            ],
            [
                'id'    => 'academic-calendar',
                'title' => 'Maintain the academic calendar',
                'who'   => 'CID',
                'steps' => [
                    'Open Academic Calendar and add the date range and type (holiday, suspension or activity). Attendance and schedule features pick it up automatically.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['registrar', 'class-records', 'student-clearance'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'scm-documents',
        'title'    => 'SCM documents',
        'group'    => 'cid',
        'icon'     => 'DocumentCheckIcon',
        'summary'  => 'Quarterly document packets per section: attendance, grading, director’s list, low grades and standing.',
        'keywords' => ['scm', 'packet', 'director list', 'low grades', 'grading sheet', 'attendance summary', 'standing', 'smct', 'gwa', 'class profile', 'anecdotal', 'lock packet', 'mark as checked'],
        'access'   => ['permissions' => ['scm.packet.view', 'scm.packet.view-all', 'scm.config.manage']],
        'route'    => 'scm.index',
        'audience' => ['Advisers', 'Grade coordinators', 'SSD chief', 'CID Chief', 'Registrar'],
        'overview' => [
            'An SCM packet is the set of documents for one section for one quarter, built from class records and attendance: class profile, attendance summaries, grading sheet, director’s list, low grades and report, GWA summary, anecdotal records, academic and behavior documents, and character rating. While a packet is a draft it shows live data. Submitting it freezes the numbers; the PDF and Excel then read only the frozen copy.',
            'Who can do what depends on your office or designation, not on a role. An adviser works on their own section. A grade coordinator views and checks their grade range but not a section they advise. Heads of the academic and student divisions can view everything. The SSD chief locks packets. Only an Administrator can unlock.',
        ],
        'flow' => ['Adviser builds and submits', 'Coordinator marks as checked', 'SSD chief locks'],
        'tasks' => [
            [
                'id'    => 'build-packet',
                'title' => 'Build and submit a packet',
                'who'   => 'Advisers',
                'steps' => [
                    'Open SCM Documents (Command Center) and choose Open on your section for the quarter, or Generate.',
                    'Check each document. A banner says when a packet cannot be built yet and links to SCM Settings.',
                    'Choose Submit packet. Confirm if Atlas warns that something is incomplete (Submit anyway), or Keep editing to fix it first.',
                    'Print packet (PDF), Print this document, or Download Excel.',
                ],
            ],
            [
                'id'    => 'check-lock',
                'title' => 'Check, return and lock',
                'who'   => 'Coordinators, SSD chief',
                'steps' => [
                    'Review the submitted packet and choose Mark as checked, or Return to adviser with a reason.',
                    'The SSD chief chooses Lock packet when it is final. An Administrator can Unlock.',
                ],
            ],
            [
                'id'    => 'scm-settings',
                'title' => 'Maintain SCM settings',
                'who'   => 'Administrators, CID',
                'steps' => [
                    'Open SCM Documents, then Settings. Subject groups define the grade columns by label, grade level, strand and the subject name they match, with units and whether they count toward SMCT.',
                    'Copy from last school year to start from the previous setup, and edit groups as needed. Add signatories and save them.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'Director’s list and low grades look off.', 'a' => 'The director’s list takes a GWA of 1.50 or better with at most 7 unexcused points. A low grade is above 2.75. Check the section’s class records and attendance first; the packet reads from them.'],
        ],
        'related' => ['class-records', 'homeroom-advisory'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'teacher-attendance',
        'title'    => 'Teacher attendance',
        'group'    => 'cid',
        'icon'     => 'SignalIcon',
        'summary'  => 'Classroom presence recorded by tapping an ID on the room’s NFC card, with a QR fallback.',
        'keywords' => ['teacher attendance', 'nfc', 'tap in', 'classroom', 'qr', 'late', 'no tap', 'adjusted', 'room card'],
        'access'   => ['roles' => ['CID Chief', 'AUH']],
        'route'    => 'teacher-attendance.index',
        'audience' => ['Faculty', 'Academic unit heads', 'CID Chief'],
        'overview' => [
            'Teachers tap their ID on the NFC card at the classroom door when class begins. If NFC is not available they can use the QR fallback while on the approved campus network. Atlas compares the tap with the scheduled class, including days with an adjusted schedule, and marks it on time, late or no tap.',
        ],
        'tasks' => [
            [
                'id'    => 'tap-in',
                'title' => 'Tap in to a class',
                'who'   => 'Faculty',
                'steps' => [
                    'Tap your ID on the classroom’s NFC card, or scan the room’s QR code and confirm.',
                    'Check the confirmation that shows the class, room and time.',
                ],
            ],
            [
                'id'    => 'monitor-teacher',
                'title' => 'Monitor attendance',
                'who'   => 'Academic unit heads, CID Chief',
                'steps' => [
                    'Open Attendance Monitor. The top shows total classes today, on time, late, no tap or absent, and upcoming.',
                    'Filter by date, teacher or room, and choose Export Excel. Each row shows the time, teacher, subject, section, room, status, tap time and whether the schedule was adjusted.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'I tapped but I am marked absent.', 'a' => 'The tap may have been for a different room or outside the class window. Tell your Academic Unit Head so the record can be corrected.'],
        ],
        'related' => ['faculty-loading'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'learn',
        'title'    => 'Learn (course management)',
        'group'    => 'cid',
        'icon'     => 'BookOpenIcon',
        'summary'  => 'Run a course: syllabus, modules, assignments, quizzes, discussions and grading.',
        'keywords' => ['learn', 'lms', 'course', 'syllabus', 'module', 'assignment', 'rubric', 'quiz', 'question bank', 'discussion', 'grading', 'analytics', 'submissions'],
        'access'   => ['roles' => ['Faculty', 'CID Chief']],
        'route'    => 'learn.index',
        'audience' => ['Faculty', 'Students'],
        'overview' => [
            'Learn gives each class a course. A course holds a syllabus, modules with pages, files and videos, assignments with rubrics, quizzes drawn from your question bank, and discussions. Courses from a past school year are read-only.',
        ],
        'tasks' => [
            [
                'id'    => 'build-course',
                'title' => 'Build a course',
                'who'   => 'Faculty',
                'steps' => [
                    'Open Learn, then My Courses, and choose the course.',
                    'Write the syllabus and Save syllabus. Add a module, then add pages, uploaded files, videos and links to it.',
                    'Create assignments with the submission type (text entry, file upload or link) and rubric criteria. You can start from a saved template or save your criteria as one.',
                ],
            ],
            [
                'id'    => 'build-quiz',
                'title' => 'Create a quiz',
                'who'   => 'Faculty',
                'steps' => [
                    'Choose New quiz, set shuffling of questions and options, and add questions: multiple choice, true or false, multiple select, short answer or essay. Mark the correct options and difficulty.',
                    'Start from a saved question, or save a question to My question bank to reuse it.',
                ],
            ],
            [
                'id'    => 'grade-course',
                'title' => 'Grade and review',
                'who'   => 'Faculty',
                'steps' => [
                    'Use View submissions and View attempts to grade assignments and quizzes, and View discussion to read and grade posts.',
                    'Analytics and the quiz trend show how the class did. Grades collects the course’s results.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['quiz', 'class-records'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'quiz',
        'title'    => 'Live quiz',
        'group'    => 'cid',
        'icon'     => 'PresentationChartLineIcon',
        'summary'  => 'Host a live, game-style quiz in class with a join PIN, a leaderboard and a session report.',
        'keywords' => ['quiz', 'live quiz', 'kahoot', 'pin', 'join', 'leaderboard', 'double points', 'host', 'session', 'report', 'players'],
        'access'   => ['roles' => ['Administrator', 'Faculty', 'Staff', 'MIS', 'HR'], 'permissions' => ['quiz.manage', 'quiz.view_all']],
        'route'    => 'quiz.index',
        'audience' => ['Faculty', 'Staff', 'Students (play)'],
        'overview' => [
            'A live quiz runs on a host screen. Players join with a game PIN or by scanning the QR code on the host screen, choose or randomize a nickname, and answer on their own devices. Correct answers score points, and questions can be worth double points. After the session, a report shows how each question went.',
        ],
        'tasks' => [
            [
                'id'    => 'create-live-quiz',
                'title' => 'Create a quiz',
                'who'   => 'Hosts',
                'steps' => [
                    'Open Quiz and choose Create Quiz. Give it a title and an optional description.',
                    'Add questions. Set the time per question, the options, an optional image and an optional explanation shown after the answer. Mark a question 2× Double points if it is worth twice the score.',
                    'Settings let you shuffle the answer order and require class roster join, so only students on a roster can enter.',
                ],
            ],
            [
                'id'    => 'host-quiz',
                'title' => 'Host a session',
                'who'   => 'Hosts',
                'steps' => [
                    'Choose Host on a quiz. Show the screen so players can scan the QR code or enter the PIN.',
                    'Choose Start when everyone has joined. Remove a player if needed.',
                    'After each question you can Show Leaderboard. Use Skip / End Question to move on.',
                    'Open the report from Recent sessions afterwards.',
                ],
            ],
            [
                'id'    => 'join-quiz',
                'title' => 'Join a quiz',
                'who'   => 'Players',
                'steps' => [
                    'Open the Join page, enter the game PIN from the host screen and choose Enter.',
                    'Pick your name from the roster or type a nickname (or use a random one), then Join.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'A student cannot join.', 'a' => 'Check the PIN, and whether the quiz requires a class roster. A student not on the roster cannot join a roster-only session.'],
        ],
        'related' => ['learn'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'science-laboratory',
        'title'    => 'Science laboratory',
        'group'    => 'cid',
        'icon'     => 'BeakerIcon',
        'summary'  => 'Request laboratory reservations, equipment and reagents, and manage laboratories, inventory, maintenance and safety.',
        'keywords' => ['science lab', 'laboratory', 'reservation', 'lrf', 'cid-19', 'cid-20', 'reagent', 'equipment', 'inventory', 'calibration', 'maintenance', 'safety', 'waste', 'sds', 'endorse'],
        'access'   => ['permissions' => ['lab.view', 'lab.request', 'lab.manage']],
        'route'    => 'science-lab.dashboard',
        'audience' => ['Faculty', 'Science research assistants', 'CID'],
        'overview' => [
            'One request can combine a laboratory reservation, equipment for the class and reagents. Each part has its own printable form: the Laboratory Reservation Form (LRF), the equipment accountability form (CID-20) and the reagent request (CID-19). The module also holds laboratories, an equipment registry, inventory, maintenance, calibration, safety and waste management.',
        ],
        'flow' => ['Teacher requests', 'Endorsed', 'Approved', 'Equipment or reagents released', 'Completed', 'Satisfaction rating'],
        'tasks' => [
            [
                'id'    => 'request-lab',
                'title' => 'Request a laboratory, equipment or reagents',
                'who'   => 'Faculty',
                'steps' => [
                    'Open Science Laboratory, then Request & Reservation, and choose New Request.',
                    'Enter the grade level and section, the number of students, the subject, the teacher in charge and the preferred laboratory. Set the dates and times.',
                    'Add the students in the group, one per line. Tick I need laboratory equipment or materials, or I need reagents, and add each item. For reagents, confirm that the SDS was read.',
                    'Continue to sign with your PIN, which you must have set in your profile, and submit.',
                ],
            ],
            [
                'id'    => 'process-lab-request',
                'title' => 'Process a request',
                'who'   => 'Lab staff, approvers',
                'steps' => [
                    'Use Endorse, Approve or Decline on the request depending on your role.',
                    'On the day, use Mark Received or Receive & Inspect for equipment, and Release Reagents for reagents. Choose Complete when done. The requester then completes a satisfaction rating (Complete CSM).',
                    'Print LRF, Print CID-20 and Print CID-19 produce the forms.',
                ],
            ],
            [
                'id'    => 'manage-lab',
                'title' => 'Manage the laboratory',
                'who'   => 'Lab staff',
                'steps' => [
                    'Laboratories, Equipment Registry, Inventory, Maintenance, Calibration, Safety and Waste Management each keep their own records.',
                    'The Lab Dashboard shows request counts by status, the reservation calendar and client satisfaction.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'It asks me to set a signing PIN.', 'a' => 'Signing the request needs your PIN. Set it in your profile under Digital Signature, then return to the request.'],
        ],
        'related' => ['computer-labs', 'csm-feedback'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'alternative-learning-program',
        'title'    => 'Alternative learning program (ALP)',
        'group'    => 'cid',
        'icon'     => 'AcademicCapIcon',
        'summary'  => 'Accredit and run student organizations and programs through an annual cycle: members, activities, finances and reports.',
        'keywords' => ['alp', 'alternative learning program', 'organization', 'cycle', 'members', 'officers', 'activities', 'consent', 'qms', 'certify', 'registrar', 'adviser', 'coordinator', 'scholars', 'calendar'],
        'access'   => ['permissions' => ['alp.view', 'alp.manage', 'alp.advise', 'alp.coordinate', 'alp.registrar-certify', 'alp.approve', 'alp.reports', 'alp.audit']],
        'route'    => 'alp.index',
        'audience' => ['Advisers', 'Coordinators', 'Registrar', 'Campus Director'],
        'overview' => [
            'ALP covers accreditation and governance of student organizations and learning programs. Each program has an annual cycle with its members and officers, activities with attendance, financial entries and the documents required to close the year. The cycle moves through adviser, coordinator, Registrar and Campus Director review. Approvals and certifications are PIN-signed, and the QMS forms can be printed from the program.',
        ],
        'tasks' => [
            [
                'id'    => 'run-cycle',
                'title' => 'Run a program cycle',
                'who'   => 'Advisers',
                'steps' => [
                    'Open Alternative Learning Program, choose the school year, and Open a program’s cycle. Use Calendar for the program calendar and Sync designations to refresh advisers from designations.',
                    'Fill in the profile and objectives and save. On the Members tab register members and officers. Mark who signs as ALP president where the head officer has another title.',
                    'Create activities (Regular, Major or Community service), mark those that need parent consent, and record sessions and attendance. Create the activity, submit it, and have it approved and completed through its stages.',
                    'Record financial entries and the year-end requirements, which the page lists while any are still open.',
                ],
            ],
            [
                'id'    => 'review-alp',
                'title' => 'Review and certify',
                'who'   => 'Coordinators, Registrar, Campus Director',
                'steps' => [
                    'Open the cycle and use Certify or Return at your stage. Enter your signature PIN first.',
                    'Preview PDF shows the QMS package before you approve it.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['registrar', 'competitions-and-cid-dashboard'],
        'updated' => '2026-10-05',
    ],
    [
        'slug'     => 'competitions-and-cid-dashboard',
        'title'    => 'CID dashboard and competitions',
        'group'    => 'cid',
        'icon'     => 'TrophyIcon',
        'summary'  => 'The CID overview of assessments, attendance and class record status, and the competitions and winnings log.',
        'keywords' => ['cid dashboard', 'competition', 'winnings', 'award', 'coach', 'co-coach', 'participants', 'representation', 'assessment load', 'cid activity'],
        'access'   => ['permissions' => ['cid.dashboard', 'cid.competitions.view', 'cid.competitions.manage']],
        'route'    => 'cid.dashboard.index',
        'audience' => ['CID Chief', 'Faculty', 'Coaches'],
        'overview' => [
            'The CID Dashboard shows today’s assessments by section, sections at the daily maximum, teachers present today by tap-in, class records pending review and this week’s CID activities, with the assessment load by section for the month, the teacher attendance rate for the week and class record status. Competitions & Winnings is the log of competition entries by employees and by students you coach, with their awards.',
        ],
        'tasks' => [
            [
                'id'    => 'cid-dashboard',
                'title' => 'Use the CID dashboard',
                'who'   => 'CID Chief',
                'steps' => [
                    'Open CID Dashboard. A warning appears when a section reaches its assessment limit today.',
                    'Choose New Activity to add a CID activity (Meeting, Event, Training or Other), with date, time, section and subject.',
                ],
            ],
            [
                'id'    => 'log-competition',
                'title' => 'Log a competition',
                'who'   => 'Coaches, CID',
                'steps' => [
                    'Open Competitions & Winnings and choose Add Competition.',
                    'Pick the competition type and level and enter the title and organizer. Say whether the participation represents PSHS.',
                    'Add employee participants and their awards, and student participants and their awards. Add the coach and any co-coach.',
                    'If the entry needs graphic design such as a certificate or tarpaulin, an IT job request can be filed automatically.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['it-job-requests', 'class-records'],
        'updated' => '2026-10-05',
    ],
];
