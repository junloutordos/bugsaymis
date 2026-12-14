<?php

return [
    // The school itself, as OpenStreetMap maps it (way 909499082). Only the campus is this precise:
    // everywhere else on the Live Access map is city level.
    'campus' => ['label' => 'PSHS-CRC Campus', 'lat' => 8.96917, 'lon' => 125.59471],

    // The CloudWatch log group the web server writes its access log to (Live Access threat signals).
    'access_log_group' => env('WATCHTOWER_ACCESS_LOG_GROUP', '/ecs/crcmis'),
];
