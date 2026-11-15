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
                'id'    => 'talk-to-dyna',
                'title' => 'Talk to Dyna',
                'steps' => [
                    'Select the microphone button next to the message box. It only shows if an administrator turned voice on for you.',
                    'Allow the microphone when your browser asks, then speak normally. The orb shows when Dyna is listening, thinking or speaking.',
                    'Talk over Dyna to interrupt it, or select the stop button. Mute turns your microphone off without ending the session.',
                    'If Dyna prepares something for you to confirm, tap Confirm on the card. Saying yes is not enough.',
                ],
                'tip' => 'Voice works best in English. Names and Filipino words can be misheard, so check the captions and the card before you confirm.',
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
    [
        'slug'     => 'my-calendar',
        'title'    => 'My Calendar',
        'group'    => 'tools',
        'icon'     => 'CalendarDaysIcon',
        'summary'  => 'One full-screen calendar for your own events, reminders, leave, travel, requests and campus activities, with optional Google Calendar sync.',
        'keywords' => ['calendar', 'my calendar', 'event', 'reminder', 'google calendar', 'sync', 'schedule', 'agenda'],
        'access'   => [],
        'route'    => 'calendar.index',
        'audience' => ['Employees'],
        'overview' => [
            'My Calendar brings your own events together with items from other modules: leave, travel, campus activities, facility and vehicle bookings, service requests and IT job requests. Use the layer toggles to show or hide each kind. Switch between month, week, day and agenda views.',
            'Events you create here are private to you. Items from other modules are read-only; open them in their own module to change them. When you view Atlas as another user, the calendar is read-only.',
        ],
        'tasks' => [
            [
                'id'    => 'add-event',
                'title' => 'Add an event',
                'steps' => [
                    'Click a day or drag across a time range, or use the quick-add box, to start a new event.',
                    'Enter the title, date and time (or mark it all day), and optionally a location, description and colour.',
                    'Save. Click the event later to edit or delete it.',
                ],
            ],
            [
                'id'    => 'set-reminder',
                'title' => 'Set a reminder',
                'steps' => [
                    'Open the event and add a reminder. New events start with one 10 minutes before, shown in Atlas.',
                    'Choose how long before the event it should fire and where you want to receive it.',
                    'If you change the event time, its reminders move with it.',
                ],
            ],
            [
                'id'    => 'google-sync',
                'title' => 'Sync with Google Calendar',
                'steps' => [
                    'Choose Connect Google and sign in with the Google account you want to link, then allow access.',
                    'Your Google events appear under the Google Calendar layer, and your Atlas events are copied to Google. Use Sync now for an immediate refresh.',
                    'Disconnect removes Google-synced events from Atlas. Your own events stay, and copies already in Google are not deleted.',
                ],
                'tip' => 'Google sync only appears when it has been turned on for your campus.',
            ],
        ],
        'problems' => [
            ['q' => 'An item from another module will not let me edit it.', 'a' => 'Only your own events can be edited here. Open the item in its own module, such as Leave or Travel, to change it.'],
            ['q' => 'I do not see Google Calendar.', 'a' => 'Google sync is released in stages. If the Connect Google option is missing, it is not available for your account yet.'],
        ],
        'related' => ['changelog'],
        'routes'  => ['calendar.index'],
        'page_tasks' => ['calendar.index' => 'add-event'],
        'updated' => '2026-11-15',
    ],
    [
        'slug'     => 'dyna-access',
        'title'    => 'Dyna access',
        'group'    => 'tools',
        'icon'     => 'SparklesIcon',
        'summary'  => 'Choose who can use Dyna, set daily limits, and switch Dyna off for everyone if needed.',
        'keywords' => ['dyna', 'assistant', 'ai', 'access', 'grant', 'block', 'limit', 'kill switch'],
        'access'   => ['roles' => ['Administrator']],
        'route'    => 'dyna-access.index',
        'audience' => ['Administrators'],
        'overview' => [
            'Nobody can use Dyna until you give them access. You can turn it on for a whole role, or for one person at a time, with an optional end date. A block on a person always wins over their role.',
            'Master settings apply to everyone: the on and off switch, the default number of questions per day, and whether voice is on by default. Each person can have their own limits.',
        ],
        'tasks' => [
            [
                'id'    => 'grant-access',
                'title' => 'Give someone access',
                'steps' => [
                    'Open Dyna Access and find the person with the search box.',
                    'Choose Grant. Add an end date and a note if the access is a trial, then confirm.',
                    'To give access to several people, tick their rows and choose Grant access in the bar that appears.',
                ],
                'tip' => 'Use Remove exception to put someone back to whatever their role gives them.',
            ],
            [
                'id'    => 'set-limits',
                'title' => 'Set a person\'s limits',
                'steps' => [
                    'Choose Limits on the person\'s row.',
                    'Set their questions per day, whether voice is on, and how Dyna confirms actions.',
                    'Save. Leave a field on its default to follow the master settings.',
                ],
                'tip' => 'Approvals, money and signature steps always ask for a tap, whatever you choose here.',
            ],
            [
                'id'    => 'switch-off',
                'title' => 'Switch Dyna off for everyone',
                'steps' => [
                    'In Master settings, untick Dyna is on and choose Save settings.',
                    'Confirm. Nobody can chat with Dyna until you tick it again.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'Someone cannot see Dyna.', 'a' => 'Check their row. No access means neither their role nor an exception allows it, and Blocked overrides everything. Students and parents never get Dyna.'],
        ],
        'related' => [],
        'routes'  => ['dyna-access.index'],
        'page_tasks' => ['dyna-access.index' => 'grant-access'],
        'updated' => '2026-11-15',
    ],
    [
        'slug'     => 'dyna-assistant',
        'title'    => 'Dyna assistant',
        'group'    => 'tools',
        'icon'     => 'SparklesIcon',
        'summary'  => 'Ask Dyna how anything in Atlas works, get help finding data, and let it prepare tasks for you.',
        'keywords' => ['dyna', 'assistant', 'ai', 'chat', 'ask', 'help', 'reminder'],
        'access'   => [],
        'route'    => 'dyna.web.index',
        'audience' => ['Employees who have been given Dyna'],
        'overview' => [
            'Dyna is an assistant built into Atlas. Ask it how a module works, where to find something, or what a number means, and it answers from Atlas help and the data your role is allowed to see. It only talks about Atlas.',
            'You will see the sparkle button at the top of the page only if an administrator has given you Dyna. If you do not see it, ask them.',
        ],
        'tasks' => [
            [
                'id'    => 'ask-dyna',
                'title' => 'Ask Dyna a question',
                'steps' => [
                    'Select the sparkle button at the top of any page, or press Ctrl+J (Cmd+J on a Mac).',
                    'Type your question and press Enter. Use Shift+Enter for a new line.',
                    'Select Stop to cut an answer short, or Regenerate to ask again. Edit your last message to rephrase it.',
                ],
                'tip' => 'Dyna can see which page you are on, so you can ask what this page does. Select the x on Viewing to stop sharing it.',
            ],
            [
                'id'    => 'confirm-action',
                'title' => 'Let Dyna prepare something for you',
                'steps' => [
                    'Ask for what you need, such as a reminder or a leave application.',
                    'Dyna shows a card with exactly what it will do. Nothing is saved until you select Confirm.',
                    'For a leave application, Dyna opens the normal form already filled in. You review it and sign with your PIN yourself.',
                ],
                'tip' => 'Dyna never deletes anything and never sees your PIN.',
            ],
            [
                'id'    => 'manage-chats',
                'title' => 'Find or delete an earlier chat',
                'steps' => [
                    'Open the clock icon in the panel, or the full Dyna page, to see your chats.',
                    'Select a chat to continue it. Use the pencil to rename it and the bin to delete it.',
                ],
            ],
        ],
        'problems' => [
            ['q' => 'Dyna says something is not available for my role.', 'a' => 'Dyna only uses what your role can already open in Atlas. Ask the owner of that module if you need access.'],
            ['q' => 'The microphone does not work.', 'a' => 'Check that the browser is allowed to use the microphone for Atlas (the icon in the address bar), then try again. If a call or another app is using the microphone, close it first.'],
            ['q' => 'I reached my daily limit.', 'a' => 'Each person has a number of questions per day. It resets at midnight. An administrator can change your limit.'],
        ],
        'related' => ['my-calendar'],
        'routes'  => ['dyna.web.index'],
        'page_tasks' => ['dyna.web.index' => 'ask-dyna'],
        'updated' => '2026-11-15',
    ],
];
