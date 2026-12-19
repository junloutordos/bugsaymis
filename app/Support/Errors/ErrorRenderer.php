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
        // The error page must never be the thing that fails (e.g. DB/Redis down while resolving
        // the user or Inertia shared props) — fall back to Laravel's static error rendering.
        try {
            return self::build($e, $request);
        } catch (Throwable) {
            return self::lastResort($e, $request);
        }
    }

    private static function build(Throwable $e, Request $request): ?Response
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

        // Session expiry on an Inertia visit is handled client-side by router.on('invalid')
        // (sessionExpired overlay) — leave Laravel's default 419/405 response for it.
        if ($request->header('X-Inertia') && in_array($status, [419, 405], true)) {
            return null;
        }

        $payload = ErrorPayload::fromThrowable($e, $request->user(), $request);

        if ($status >= 500) {
            Log::error("[{$payload['reference']}] ".get_class($e).': '.$e->getMessage());
            \App\Services\ErrorReports\ErrorOccurrenceRecorder::record($e, $request, $payload['reference'], $status);
        }

        $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

        if ($request->header('X-Inertia') && ! $request->isMethod('GET')) {
            // withErrors makes Inertia take the error path (onError), never onSuccess — a plain
            // redirect would make a failed save look like a successful one to the page.
            return back()->withErrors(['_error' => $payload['message']])->with('error_payload', $payload);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($payload, $status, $headers);
        }

        return Inertia::render('Errors/ErrorScreen', ['error' => $payload])
            ->toResponse($request)
            ->setStatusCode($status);
    }

    /** The error page itself failed (database or Redis down): a static page that needs nothing from the app, for browser visits only. */
    private static function lastResort(Throwable $e, Request $request): ?Response
    {
        $file = public_path('errors/unavailable.html');
        if ($request->is('api/*') || $request->expectsJson() || ! is_file($file)) {
            return null;
        }
        $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
        if ($status < 500) {
            return null;
        }

        return new Response((string) file_get_contents($file), 503, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store', 'Retry-After' => '30']);
    }
}
