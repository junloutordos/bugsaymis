<?php

namespace App\Services\Calendar\Exceptions;

use RuntimeException;

/** Google refused the call because the Calendar API is not enabled for our project — not a sign-in problem. */
class GoogleApiUnavailableException extends RuntimeException {}
