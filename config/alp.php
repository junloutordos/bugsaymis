<?php

return [
    // The Campus Registrar who signs Form 28 when no officer has been
    // certified yet. Several accounts hold the Registrar role (including a
    // shared office account), so the signatory is pinned by email instead of
    // picking "whoever has the role".
    'registrar_email' => env('ALP_REGISTRAR_EMAIL', 'mdmallonga@crc.pshs.edu.ph'),

    // Accounts whose Registrar certification counts as the Campus Registrar's own: her personal account and the
    // Registrar's Office account she certifies through (it holds her e-signature). An Administrator or any other
    // account that certifies never prints a Registrar signature or date.
    'registrar_signer_emails' => array_filter(array_map('trim', explode(',', (string) env('ALP_REGISTRAR_SIGNER_EMAILS', 'mdmallonga@crc.pshs.edu.ph,registrar@crc.pshs.edu.ph')))),
];
