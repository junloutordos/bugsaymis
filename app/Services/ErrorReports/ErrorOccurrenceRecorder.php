<?php

namespace App\Services\ErrorReports;

use App\Models\ErrorOccurrence;
use Illuminate\Http\Request;
use Throwable;

/** Persists a server error so a user's report can later be matched to something that really happened. */
class ErrorOccurrenceRecorder
{
    public static function fingerprint(string $class, ?string $file, ?int $line, ?string $route): string
    {
        return sha1($class.'|'.$file.':'.$line.'|'.$route);
    }

    /** The message with SQL and bound values removed: exception text is stored and later shown to the AI. */
    public static function safeMessage(Throwable $e): string
    {
        $message = (string) $e->getMessage();
        foreach ([' (Connection:', ' (SQL:'] as $marker) {
            if (($at = strpos($message, $marker)) !== false) {
                $message = substr($message, 0, $at);
            }
        }
        $message = preg_replace("/Duplicate entry '.*?' for key/s", "Duplicate entry '[value]' for key", $message) ?? $message;

        return mb_substr(trim($message), 0, 500);
    }

    /** Never throws: the error page must not be the thing that fails. */
    public static function record(Throwable $e, Request $request, string $reference, int $status): ?ErrorOccurrence
    {
        try {
            $frames = self::appFrames($e);
            $top = $frames[0] ?? ['file' => self::relative($e->getFile()), 'line' => $e->getLine()];
            $route = $request->route()?->getName();

            return ErrorOccurrence::create([
                'reference'       => $reference,
                'request_id'      => $request->attributes->get('request_id'),
                'user_id'         => $request->user()?->id,
                'status'          => $status,
                'exception_class' => get_class($e),
                'message'         => self::safeMessage($e),
                'frames'          => $frames,
                'route_name'      => $route,
                'url_path'        => mb_substr($request->path(), 0, 300),
                'fingerprint'     => self::fingerprint(get_class($e), $top['file'], $top['line'], $route),
                'created_at'      => now(),
            ]);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<int, array{file:string,line:int,function:string}> top 5 frames that live in app/ */
    private static function appFrames(Throwable $e): array
    {
        $candidates = [['file' => $e->getFile(), 'line' => $e->getLine(), 'function' => '']];
        foreach ($e->getTrace() as $t) {
            if (isset($t['file'])) {
                $candidates[] = ['file' => $t['file'], 'line' => $t['line'] ?? 0, 'function' => $t['function'] ?? ''];
            }
        }

        $frames = [];
        foreach ($candidates as $c) {
            $rel = self::relative($c['file']);
            if (str_starts_with($rel, 'app/')) {
                $frames[] = ['file' => $rel, 'line' => (int) $c['line'], 'function' => (string) $c['function']];
            }
            if (count($frames) === 5) {
                break;
            }
        }

        return $frames;
    }

    private static function relative(string $path): string
    {
        return ltrim(str_replace(base_path(), '', $path), '/');
    }
}
