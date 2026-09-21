<?php

return [
    // The Campus Registrar who signs Form 28 when no officer has been
    // certified yet. Several accounts hold the Registrar role (including a
    // shared office account), so the signatory is pinned by email instead of
    // picking "whoever has the role".
    'registrar_email' => env('ALP_REGISTRAR_EMAIL', 'mdmallonga@crc.pshs.edu.ph'),
];
