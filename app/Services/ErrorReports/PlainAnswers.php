<?php

namespace App\Services\ErrorReports;

use App\Support\Errors\ErrorCatalog;
use Illuminate\Support\Str;

/** Plain-language answers for situations that are not bugs. Never mentions files, classes or SQL. */
class PlainAnswers
{
    /** @param array<int,string> $fields @return array{title:string,body:string,steps:array<int,string>} */
    public static function for(string $kind, array $fields = []): array
    {
        return match ($kind) {
            'input_error' => self::fromCatalog(422, 'Please check these fields', self::fieldsBody($fields)),
            'permission'  => self::fromCatalog(403),
            'session'     => self::fromCatalog(419),
            'rate_limit'  => self::fromCatalog(429),
            'offline'     => [
                'title' => 'Your connection dropped',
                'body'  => "Atlas can't reach the server right now, so nothing could be saved.",
                'steps' => ['Check your Wi-Fi or data connection.', 'Wait for the red bar to disappear, then try again.', 'Copy any unsaved text first so you can paste it back.'],
            ],
            default => self::fromCatalog(500),
        };
    }

    private static function fromCatalog(int $status, ?string $title = null, ?string $body = null): array
    {
        $e = ErrorCatalog::for($status);

        return ['title' => $title ?? $e['title'], 'body' => $body ?? $e['message'], 'steps' => $e['fixes']];
    }

    private static function fieldsBody(array $fields): string
    {
        if ($fields === []) {
            return 'Some of the information could not be accepted.';
        }
        $names = collect($fields)->map(fn ($f) => Str::headline(Str::afterLast((string) $f, '.')))->unique()->values()->all();

        return 'The form was not saved. Please check: '.implode(', ', $names).'.';
    }
}
