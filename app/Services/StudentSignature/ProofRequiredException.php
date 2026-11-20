<?php

namespace App\Services\StudentSignature;

use Illuminate\Http\Exceptions\HttpResponseException;

/** A fresh emailed-code proof is needed first: the client gets 409 {proof_required:'email'}. */
class ProofRequiredException extends HttpResponseException
{
    public function __construct()
    {
        parent::__construct(response()->json(['proof_required' => 'email', 'message' => 'Enter the code we email you to continue.'], 409));
    }
}
