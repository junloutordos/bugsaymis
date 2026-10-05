<?php

namespace App\Support\Errors;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ErrorRenderer
{
    public static function render(Throwable $e, Request $request): ?Response
    {
        if ($e instanceof ValidationException || $e instanceof AuthenticationException || $e instanceof HttpResponseException) {
            return null;
        }
        if ($request->is('api/*')) {
            return null; // mobile/API contract is unchanged
        }

        $status = ErrorPayload::statusFor($e);
        if ($status < 400) {
            return null;
        }

        $payload = ErrorPayload::fromThrowable($e, $request->user(), $request);

        if ($status >= 500) {
            Log::error("[{$payload['reference']}] ".get_class($e).': '.$e->getMessage());
        }

        $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

        if ($request->header('X-Inertia') && ! $request->isMethod('GET')) {
            return back()->with('error_payload', $payload);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($payload, $status, $headers);
        }

        return Inertia::render('Errors/ErrorScreen', ['error' => $payload])
            ->toResponse($request)
            ->setStatusCode($status);
    }
}
