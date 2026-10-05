<?php

namespace App\Support\Errors;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ErrorPayload
{
    /** Statuses whose own exception message is generic/leaky — always use catalog text. */
    private const CATALOG_ONLY = [404, 405, 419, 429];

    public static function statusFor(Throwable $e): int
    {
        return match (true) {
            $e instanceof HttpExceptionInterface => $e->getStatusCode(),
            $e instanceof AuthorizationException => $e->status() ?? 403,
            $e instanceof ModelNotFoundException => 404,
            $e instanceof TokenMismatchException => 419,
            default => 500,
        };
    }

    public static function fromThrowable(Throwable $e, ?User $user = null, ?Request $request = null): array
    {
        $status = self::statusFor($e);
        $entry = ErrorCatalog::for($status);

        $own = trim((string) $e->getMessage());
        $useOwn = $own !== ''
            && $status >= 400 && $status < 500
            && ! in_array($status, self::CATALOG_ONLY, true)
            && ($e instanceof HttpExceptionInterface || $e instanceof AuthorizationException);

        $payload = [
            'status' => $status,
            'code' => $entry['code'],
            'title' => $entry['title'],
            'message' => $useOwn ? $own : $entry['message'],
            'fixes' => $entry['fixes'],
            'reference' => 'ERR-'.now()->format('ymd').'-'.strtoupper(Str::random(5)),
        ];

        if ($status === 429 && $e instanceof HttpExceptionInterface) {
            $retry = $e->getHeaders()['Retry-After'] ?? null;
            if (is_numeric($retry)) {
                $payload['retry_after'] = (int) $retry;
            }
        }

        if ($user && $user->hasPermission('error-reports.manage')) {
            $payload['debug'] = [
                'exception' => get_class($e),
                'location' => str_replace(base_path().'/', '', $e->getFile()).':'.$e->getLine(),
                'method' => $request?->method(),
                'path' => $request?->path(),
                'sql_code' => $e instanceof QueryException ? ($e->errorInfo[1] ?? null) : null,
            ];
        }

        return $payload;
    }
}
