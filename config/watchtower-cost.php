<?php

return [

    // AWS service name (Str::is wildcard patterns allowed) → atlas-modules.php module key that incurs it directly.
    'direct' => [
        'Amazon Rekognition' => 'online_punch',
        'Amazon Transcribe'  => 'meetings',
        '*Bedrock*'          => 'dyna',
    ],

    // Services split by each module's share of database time (db_ms) instead of request time.
    'database_services' => [
        'Amazon Relational Database Service',
    ],

    // Plain-language rules shown in the "How is this estimated?" popover.
    'method' => [
        'Direct services are assigned to the module that uses them: Rekognition → Online Time Punch, Transcribe → Meetings, Bedrock models → Dyna.',
        'Database (RDS) cost is split by each module\'s share of database query time.',
        'All other shared infrastructure (containers, servers, load balancer, cache, network, logs) is split by each module\'s share of request processing time.',
        'These are estimates from usage, not billed amounts.',
    ],
];
