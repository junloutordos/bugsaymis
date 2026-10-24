<?php

/** Reports & tools. */
return [
    [
        'slug'     => 'reports-and-audit-logs',
        'title'    => 'Reports and audit logs',
        'group'    => 'tools',
        'icon'     => 'ChartBarIcon',
        'summary'  => 'System reports for monthly figures, and the audit log of who changed what.',
        'keywords' => ['reports', 'monthly reports', 'audit log', 'activity', 'changes', 'old value', 'new value', 'guard activity', 'kiosk'],
        'access'   => ['permissions' => ['reports.view', 'roles.assign']],
        'route'    => 'reports.audit_logs',
        'audience' => ['Administrators', 'Report viewers'],
        'overview' => [
            'Monthly Reports is the entry for system-wide reports. Many modules also have their own reports, covered in their guides. The Audit Logs page records system activity and changes with who did it, when, the action, the target, and the old and new values where a value changed.',
        ],
        'tasks' => [
            [
                'id'    => 'search-audit',
                'title' => 'Search the audit log',
                'who'   => 'Administrators',
                'steps' => [
                    'Open Reports, then Audit Logs, and search by the text you know, such as a name or an action.',
                    'Read each row: time, user, action, target and details. For edits, Old and New show what changed.',
                    'The Guard activity filter, with the guard and kiosk device selectors, narrows the log to gate kiosk events.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['users-and-roles', 'gate-attendance'],
        'routes'  => ['reports.index', 'reports.audit_logs', 'reports.show'],
        'page_tasks' => ['reports.audit_logs' => 'search-audit'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'chat',
        'title'    => 'Chat',
        'group'    => 'tools',
        'icon'     => 'ChatBubbleLeftRightIcon',
        'summary'  => 'Direct and group messages with colleagues, with file attachments.',
        'keywords' => ['chat', 'message', 'direct message', 'group chat', 'attachment', 'archive', 'seen', 'conversation'],
        'access'   => ['permissions' => ['chat.access']],
        'route'    => 'chat.index',
        'audience' => ['Employees'],
        'overview' => [
            'Chat is real-time messaging inside Atlas. A small status shows whether you are connected. Messages show Sent and then Seen. Files can be dropped into a conversation, up to 10 MB each.',
        ],
        'tasks' => [
            [
                'id'    => 'start-chat',
                'title' => 'Start a conversation',
                'steps' => [
                    'Open Chat and choose + New.',
                    'Pick Direct Message and choose a person, or Group Chat, give the group a name (required) and add people.',
                    'Type your message. Enter sends and Shift+Enter starts a new line. Drop a file onto the conversation to attach it.',
                ],
            ],
            [
                'id'    => 'manage-chats',
                'title' => 'Archive and delete',
                'steps' => [
                    'Use Archive on a conversation to tidy your list. Open the Archived tab to find it and choose Unarchive.',
                    'Use Delete message on a message you sent. It then shows as Message deleted.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'It says Connecting for a long time.', 'a' => 'Messages may not arrive live until the connection is back. Reload the page. If it keeps failing, send an error report.'],
        ],
        'related' => ['notifications', 'reporting-a-problem'],
        'routes'  => ['chat.index'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'meetings',
        'title'    => 'Meetings: recording, transcripts and minutes',
        'group'    => 'tools',
        'icon'     => 'VideoCameraIcon',
        'summary'  => 'Record or upload a meeting, get a transcript and draft minutes, and keep within the transcription budget.',
        'keywords' => ['meetings', 'recording', 'transcription', 'minutes', 'agenda', 'participants', 'upload', 'archive', 'usage', 'limits', 'budget', 'secretary', 'transcribe now', 'pilot'],
        'access'   => [],
        'route'    => 'meetings.index',
        'audience' => ['Meeting secretaries', 'Campus Director', 'Division chiefs', 'MIS', 'Administrators (usage)'],
        'overview' => [
            'Meetings is in pilot testing. A permitted user records a meeting in the browser, or uploads a recording, and Atlas transcribes it and prepares draft minutes with the agenda and participants. The transcript and minutes can be edited. Transcription is billed per minute, so there are monthly limits for the campus, for each user and for a single meeting.',
            'Recording and uploading are limited to people with the meeting recording permission, such as the Secretary role, the Campus Director, division chiefs and MIS. Others can only view meetings they are part of.',
        ],
        'tasks' => [
            [
                'id'    => 'record-meeting',
                'title' => 'Record or upload a meeting',
                'who'   => 'Meeting recorders',
                'steps' => [
                    'Open Meetings and start a recording, or choose Upload a recording and select the audio. Add the title, agenda and participants.',
                    'While recording, Atlas asks Still recording? after a quiet period, and warns you before the recording limit is reached.',
                    'When you stop, the meeting is processed. A recording that ended unexpectedly is still processed with the audio received.',
                ],
                'tip' => 'Recordings of 60 minutes or less are transcribed automatically. Longer ones wait for your confirmation: open the meeting and choose Transcribe now.',
            ],
            [
                'id'    => 'read-minutes',
                'title' => 'Read the transcript and minutes',
                'steps' => [
                    'Open the meeting from the list and move through its sections: the minutes, agenda, participants and the transcript.',
                    'Audio is kept for a limited time under the retention policy. After that the page says the audio has been deleted; the transcript and minutes stay.',
                ],
            ],
            [
                'id'    => 'archive-meeting',
                'title' => 'Archive and restore',
                'steps' => [
                    'Delete on a meeting archives it instead of removing it. Open the Archived filter and choose Restore to bring it back.',
                ],
            ],
            [
                'id'    => 'meeting-usage',
                'title' => 'Manage usage and limits',
                'who'   => 'Administrators, budget managers',
                'steps' => [
                    'Open Meeting usage and pick the month. It shows the minutes and estimated cost, usage by organizer and the last six months.',
                    'Change the campus, per-user and per-meeting limits and choose Save limits. Administrators are alerted at 80 and 100 percent of the campus budget.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'I cannot start a recording.', 'a' => 'You may not have the recording permission, or the monthly limit is used up. Ask an administrator to give you the Secretary role or review the limits.'],
            ['q' => 'The transcript is still waiting.', 'a' => 'A meeting over 60 minutes needs confirmation. Open it and choose Transcribe now. Confirmation expires, so do it within about two weeks.'],
        ],
        'related' => ['reporting-a-problem', 'users-and-roles'],
        'routes'  => ['meetings.index', 'meetings.usage', 'meetings.show'],
        'page_tasks' => ['meetings.usage' => 'meeting-usage'],
        'updated' => '2026-10-24',
    ],
    [
        'slug'     => 'changelog',
        'title'    => 'Changelog and what’s new',
        'group'    => 'tools',
        'icon'     => 'DocumentTextIcon',
        'summary'  => 'The release history of Atlas, with the features and fixes in each version.',
        'keywords' => ['changelog', 'release', 'version', 'what is new', 'update', 'features', 'fixes', 'release notes'],
        'access'   => [],
        'route'    => 'changelog.index',
        'audience' => ['Everyone'],
        'overview' => [
            'The changelog lists every released version with its date and the features and fixes it shipped, and marks the current version. A window announcing what’s new may appear after a release. Qualifying releases are also emailed to employees.',
        ],
        'tasks' => [
            [
                'id'    => 'read-changelog',
                'title' => 'Browse the release history',
                'steps' => [
                    'Open Changelog. The top shows the current version and the counts of releases, features shipped and fixes shipped.',
                    'Search the list for a topic, or choose Print for a copy.',
                ],
            ],
        ],
        'problems' => [],
        'related' => ['reporting-a-problem'],
        'routes'  => ['changelog.index'],
        'updated' => '2026-10-24',
    ],
];
