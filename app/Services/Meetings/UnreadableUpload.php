<?php

namespace App\Services\Meetings;

/** An uploaded file that cannot be decoded as audio: the user must fix the file, retrying the job cannot help. */
class UnreadableUpload extends \RuntimeException {}
