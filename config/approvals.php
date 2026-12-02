<?php

return [
    // Kill switch for both the "waiting for your approval" and the decision emails.
    'emails_enabled' => (bool) env('APPROVAL_EMAILS_ENABLED', true),
];
