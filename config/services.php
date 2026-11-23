<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'ap-southeast-1'),
        // SNS topic that receives SES bounce/complaint events (webhook rejects any other topic).
        'sns_topic_arn' => env('SES_SNS_TOPIC_ARN'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id'     => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect'      => env('GOOGLE_REDIRECT_URI'),
        // ID-token audience for AtlasGo Google sign-in — the Firebase web
        // client ID the app requests via serverClientId (public, not a secret)
        'mobile_client_id' => env('GOOGLE_MOBILE_CLIENT_ID', '54745889381-7cn2j3rr588ba5o2fl7fte8gpjl52hmm.apps.googleusercontent.com'),
        // ID-token audience for Dyna's macOS Google sign-in — a separate iOS-type OAuth
        // client (bundle ph.edu.pshs.crc.atlas.dyna), NOT the same client as AtlasGo above.
        'dyna_client_id' => env('GOOGLE_DYNA_CLIENT_ID', '54745889381-ktoq4bpe7fdo3joecs68tia0atl32ger.apps.googleusercontent.com'),
    ],

    // Per-user Google Calendar sync (My Calendar). Off until the OAuth client/redirect is set up.
    'google_calendar' => [
        'enabled'  => env('GOOGLE_CALENDAR_ENABLED', false),
        'redirect' => env('GOOGLE_CALENDAR_REDIRECT_URI'),
    ],

    'google_drive' => [
        'credentials'  => env('GOOGLE_DRIVE_CREDENTIALS'),
        'folder_id'    => env('GOOGLE_DRIVE_FOLDER_ID'),
        // DTS documents: the Records "External Communications" shared drive in production (a Drive ID is
        // not a secret — access is by membership). Elsewhere it follows the backup folder so dev never
        // writes into the real Records drive. GOOGLE_DRIVE_DTS_FOLDER_ID overrides both.
        'dts_folder_id' => env('GOOGLE_DRIVE_DTS_FOLDER_ID', env('APP_ENV') === 'production'
            ? '0ALkiEWHqgzuqUk9PVA'
            : env('GOOGLE_DRIVE_FOLDER_ID')),
        // Atlas Sentinel device document backups — same fallback pattern
        'ict_backup_folder_id' => env('GOOGLE_DRIVE_ICT_BACKUP_FOLDER_ID', env('GOOGLE_DRIVE_FOLDER_ID')),
    ],

    // Google Workspace Admin SDK (Directory API) — domain-wide delegation
    // service account, impersonates an admin mailbox to manage/read the
    // @crc.pshs.edu.ph directory (students + employees).
    'google_workspace' => [
        'credentials'      => env('GOOGLE_WORKSPACE_CREDENTIALS'),
        'admin_email'      => env('GOOGLE_WORKSPACE_ADMIN_EMAIL'),
        'domain'           => env('GOOGLE_WORKSPACE_DOMAIN', 'crc.pshs.edu.ph'),
        // Organizer mailbox for AMS activity Calendar events — defaults to the
        // same admin mailbox already authorized for domain-wide delegation.
        'calendar_organizer_email' => env('GOOGLE_CALENDAR_ORGANIZER_EMAIL', env('GOOGLE_WORKSPACE_ADMIN_EMAIL')),
    ],

    'firebase' => [
        // Absolute path to the Firebase service-account JSON file.
        // Used for FCM push notifications to parent mobile devices.
        // Set FIREBASE_CREDENTIALS=/path/to/service-account.json in .env
        'credentials' => env('FIREBASE_CREDENTIALS'),
    ],

    'kms' => [
        'signing_key_arn' => env('KMS_SIGNING_KEY_ARN'),
        'region'          => env('AWS_DEFAULT_REGION', 'ap-southeast-1'),
    ],

    'rekognition' => [
        'region' => env('AWS_DEFAULT_REGION', 'ap-southeast-1'),
    ],

    'sms_gate' => [
        // Local mode:  http://<phone-lan-ip>:8080/message
        // Cloud mode:  https://api.sms-gate.app/3rdparty/v1/messages
        'url'       => env('SMS_GATE_URL'),
        'username'  => env('SMS_GATE_USERNAME'),
        'password'  => env('SMS_GATE_PASSWORD'),
        'device_id' => env('SMS_GATE_DEVICE_ID'),
    ],

    'transcribe' => [
        'region' => env('TRANSCRIBE_REGION', 'ap-southeast-1'),
    ],

    'software_requests' => [
        // SHA-256 of the bearer token Claude Code uses on /api/software-requests-agent/*. Unset = endpoints locked.
        'agent_token_hash' => env('SOFTWARE_REQUEST_AGENT_TOKEN_SHA256'),
    ],

    'status' => [
        // Independent public status page: where the MIS publishes incidents.json and what /status redirects to.
        'public_url' => env('STATUS_PUBLIC_URL', 'https://status.bugsaymis.online'),
        'bucket' => env('STATUS_BUCKET'),
        'region' => env('STATUS_BUCKET_REGION', 'ap-northeast-1'),
        'distribution_id' => env('STATUS_DISTRIBUTION_ID'),
    ],

    'status_probe' => [
        // Shared secret for GET /_probe (header X-Atlas-Probe). Unset = endpoint answers 404 to everyone.
        'secret' => env('STATUS_PROBE_SECRET'),
    ],

    'bedrock' => [
        'region' => env('BEDROCK_REGION', 'us-east-1'),
        // Cross-region inference profile ID for Claude Sonnet 5, e.g. 'us.anthropic.claude-sonnet-5-...-v1:0'
        // Confirm the current ID with: aws bedrock list-inference-profiles --region us-east-1
        'inference_profile_id' => env('BEDROCK_INFERENCE_PROFILE_ID'),
        // Model for Dyna only (meeting minutes, triage and teacher remarks keep the shared one above). Unset = use the shared one.
        'dyna_model_id' => env('BEDROCK_DYNA_MODEL_ID'),
    ],

];
