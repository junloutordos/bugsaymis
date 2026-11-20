<?php

namespace App\Services\StudentSignature;

use Illuminate\Http\Exceptions\HttpResponseException;

/** Signing is locked: the client gets 423 {locked:true}. Thrown by StudentSignatureWorkflow. */
class SigningLockedException extends HttpResponseException
{
    public function __construct()
    {
        parent::__construct(response()->json(['locked' => true, 'message' => 'Your signing is locked. Unlock it first.'], 423));
    }
}
