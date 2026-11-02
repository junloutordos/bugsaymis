<?php

namespace App\Services\ErrorReports;

use App\Models\ErrorOccurrence;
use App\Models\ErrorReport;
use App\Models\User;

/**
 * Decides whether what a user just experienced is a real bug (the server or browser recorded a failure)
 * or something they can fix themselves. Server records are the only trusted evidence; the browser buffer is a hint.
 */
class ErrorEvidenceService
{
    public const WINDOW_MINUTES = 15;

    /**
     * @param  array<int,array<string,mixed>>  $activity
     * @return array{level:string,kind:string,findings:array<int,array{ok:bool,text:string}>,occurrence_id:?int,fingerprint:?string,plain_answer:?array,open_match:?array{id:int,report_no:string,affected_count:int,status:string}}
     */
    public function evaluate(User $user, array $activity, ?string $reference): array
    {
        // The browser buffer can hold events from long ago; only the last few minutes describe this problem.
        $cutoff = now()->subMinutes(self::WINDOW_MINUTES)->getTimestampMs();
        $activity = array_values(array_filter($activity, fn ($e) => ! is_array($e) || ! isset($e['at']) || (int) $e['at'] >= $cutoff));

        $occurrence = $this->findOccurrence($user, $activity, $reference);
        if ($occurrence) {
            return $this->result('server_confirmed', 'bug', [
                ['ok' => false, 'text' => 'The server recorded a problem at '.$occurrence->created_at->format('g:i A').'.'],
            ], $occurrence);
        }

        if ($this->has($activity, fn ($e) => ($e['t'] ?? null) === 'offline')) {
            return $this->result('user_described', 'offline', [['ok' => false, 'text' => 'Your connection dropped.']], null, PlainAnswers::for('offline'));
        }

        $failed = $this->first($activity, function ($e) {
            if (($e['t'] ?? null) !== 'request') {
                return false;
            }
            $status = (int) ($e['status'] ?? -1);

            return $status === 0 || $status >= 500;
        });
        $jsError = $this->first($activity, fn ($e) => ($e['t'] ?? null) === 'js_error');
        if ($failed || $jsError) {
            return $this->result('client_captured', 'bug', [
                ['ok' => false, 'text' => $failed ? 'A request on this page failed.' : 'The page hit an error in your browser.'],
            ]);
        }

        foreach ([422 => 'input_error', 403 => 'permission', 419 => 'session', 429 => 'rate_limit'] as $status => $kind) {
            $hit = $this->first($activity, fn ($e) => ($e['t'] ?? null) === 'request' && (int) ($e['status'] ?? 0) === $status);
            if ($hit) {
                $fields = $kind === 'input_error' ? array_values(array_filter((array) ($hit['fields'] ?? []), 'is_string')) : [];

                return $this->result('user_described', $kind, [['ok' => false, 'text' => 'The system could not accept this action.']], null, PlainAnswers::for($kind, $fields));
            }
        }

        return $this->result('user_described', 'none', [['ok' => true, 'text' => 'We did not find an error on our side.']]);
    }

    private function findOccurrence(User $user, array $activity, ?string $reference): ?ErrorOccurrence
    {
        $mine = fn ($q) => $q->where(fn ($w) => $w->where('user_id', $user->id)->orWhereNull('user_id'));

        if ($reference) {
            $hit = $mine(ErrorOccurrence::query())->where('reference', $reference)->first();
            if ($hit) {
                return $hit;
            }
        }

        $ids = collect($activity)->where('t', 'request')->pluck('requestId')->filter(fn ($v) => is_string($v) && $v !== '')->unique()->values()->all();
        if ($ids) {
            $hit = $mine(ErrorOccurrence::query())->whereIn('request_id', $ids)->latest('created_at')->first();
            if ($hit) {
                return $hit;
            }
        }

        return ErrorOccurrence::where('user_id', $user->id)
            ->where('created_at', '>=', now()->subMinutes(self::WINDOW_MINUTES))
            ->latest('created_at')->first();
    }

    private function result(string $level, string $kind, array $findings, ?ErrorOccurrence $occ = null, ?array $answer = null): array
    {
        $fingerprint = $occ?->fingerprint;
        $match = $fingerprint ? ErrorReport::where('fingerprint', $fingerprint)
            ->whereIn('status', ['open', 'in_progress'])->whereNull('duplicate_of_id')->where('kind', 'bug')
            ->orderBy('id')->first() : null;

        return [
            'level'         => $level,
            'kind'          => $kind,
            'findings'      => $findings,
            'occurrence_id' => $occ?->id,
            'fingerprint'   => $fingerprint,
            'plain_answer'  => $answer,
            'open_match'    => $match ? ['id' => $match->id, 'report_no' => $match->report_no, 'affected_count' => (int) $match->affected_count, 'status' => $match->status] : null,
        ];
    }

    private function has(array $activity, callable $fn): bool
    {
        return $this->first($activity, $fn) !== null;
    }

    private function first(array $activity, callable $fn): ?array
    {
        foreach ($activity as $e) {
            if (is_array($e) && $fn($e)) {
                return $e;
            }
        }

        return null;
    }
}
