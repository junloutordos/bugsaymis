<?php

namespace App\Services\Correspondence;

use App\Jobs\SendCorrespondenceNotice;
use App\Mail\CorrespondenceReleasedMail;
use App\Models\Correspondence\Correspondence;
use App\Models\Correspondence\CorrespondenceEvent;
use App\Models\Correspondence\CorrespondenceRecipient;
use App\Models\User;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Outgoing correspondences (SWR-2026-0030): a signed letter filed by an employee,
 * reviewed and released by RMU, delivered to the parents/guardians as a notice
 * email carrying a personal secure link — never the letter itself.
 */
class CorrespondenceService
{
    public const MAX_PDF_BYTES = 10 * 1024 * 1024;

    private const PARENT_COLUMNS = ['mother' => 'memailaddress', 'father' => 'femailaddress'];

    // ── Audit trail ───────────────────────────────────────────────────────────

    /** Append-only row; written without model events so it is not double-logged into audit_logs. */
    public function log(int $correspondenceId, string $event, ?int $actorId = null, ?int $recipientId = null, array $meta = [], ?string $ip = null): void
    {
        CorrespondenceEvent::withoutEvents(fn () => CorrespondenceEvent::create([
            'correspondence_id' => $correspondenceId,
            'recipient_id'      => $recipientId,
            'event'             => $event,
            'actor_id'          => $actorId,
            'meta'              => $meta ?: null,
            'ip_address'        => $ip,
            'created_at'        => now(),
        ]));
    }

    // ── Filing (requester) ────────────────────────────────────────────────────

    public function file(User $user, array $data, string $fileBase64, string $fileName, ?string $ip = null): Correspondence
    {
        [$path, $name] = $this->storePdf($fileBase64, $fileName);

        $c = DB::transaction(function () use ($user, $data, $path, $name) {
            return Correspondence::create([
                'reference_no' => $this->nextReference(),
                'type'         => $data['type'],
                'subject'      => $data['subject'],
                'remarks'      => $data['remarks'] ?? null,
                'student_id'   => $data['student_id'],
                'requested_by' => $user->id,
                'status'       => 'pending',
                'file_path'    => $path,
                'file_name'    => $name,
            ]);
        });

        $this->log($c->id, 'filed', $user->id, null, ['file_name' => $name], $ip);
        $this->notifyRmu($c);

        return $c;
    }

    /** Requester edits a Pending (or Returned) letter; a Returned one goes back to the queue. */
    public function update(Correspondence $c, User $user, array $data, ?string $fileBase64, ?string $fileName, ?string $ip = null): Correspondence
    {
        abort_unless(in_array($c->status, ['pending', 'returned'], true), 422, 'This request can no longer be edited.');

        $changes = [
            'type'       => $data['type'],
            'subject'    => $data['subject'],
            'remarks'    => $data['remarks'] ?? null,
            'student_id' => $data['student_id'],
        ];

        if ($fileBase64) {
            [$path, $name] = $this->storePdf($fileBase64, $fileName ?? 'letter.pdf');
            $changes['file_path'] = $path;
            $changes['file_name'] = $name;
        }

        $resubmitted = $c->status === 'returned';
        if ($resubmitted) {
            $changes['status'] = 'pending';
        }

        $c->update($changes);
        $this->log($c->id, $resubmitted ? 'resubmitted' : 'edited', $user->id, null, [], $ip);

        if ($resubmitted) {
            $this->notifyRmu($c);
        }

        return $c;
    }

    public function withdraw(Correspondence $c, User $user, ?string $ip = null): void
    {
        abort_unless(in_array($c->status, ['pending', 'returned'], true), 422, 'Only an unreleased request can be withdrawn.');

        $c->update(['status' => 'withdrawn', 'withdrawn_at' => now()]);
        $this->log($c->id, 'withdrawn', $user->id, null, [], $ip);
    }

    // ── RMU review ────────────────────────────────────────────────────────────

    public function returnToRequester(Correspondence $c, User $rmu, string $reason, ?string $ip = null): void
    {
        abort_unless($c->status === 'pending', 422, 'Only a pending request can be returned.');

        $c->update([
            'status'        => 'returned',
            'return_reason' => $reason,
            'returned_by'   => $rmu->id,
            'returned_at'   => now(),
        ]);
        $this->log($c->id, 'returned', $rmu->id, null, ['reason' => $reason], $ip);

        if ($c->requester) {
            NotificationService::notifyUser($c->requester, 'RMU Correspondence', $c->reference_no, 'Returned for correction', route('correspondences.show', $c->id), $reason);
        }
    }

    /**
     * What RMU sees at the recipient step: each parent's address on the student record
     * and a flag (ok | missing | invalid | duplicate). Nothing is guessed or "fixed" here.
     */
    public function candidates(int $studentId): array
    {
        $student = DB::table('students')->where('id', $studentId)->first(['id', 'memailaddress', 'femailaddress']);

        $out  = [];
        $seen = [];
        foreach (self::PARENT_COLUMNS as $relationship => $column) {
            $raw    = trim((string) ($student->{$column} ?? ''));
            $status = 'missing';

            if ($raw !== '') {
                $status = filter_var($raw, FILTER_VALIDATE_EMAIL) ? 'ok' : 'invalid';
            }
            if ($status === 'ok') {
                $key = Str::lower($raw);
                if (isset($seen[$key])) {
                    $status = 'duplicate';
                }
                $seen[$key] = true;
            }

            $out[] = ['relationship' => $relationship, 'email' => $raw, 'status' => $status];
        }

        return $out;
    }

    /** The date-of-birth gate needs a usable birthday on record. */
    public function studentBirthday(int $studentId): ?Carbon
    {
        return $this->parseBirthday(DB::table('students')->where('id', $studentId)->value('birthday'));
    }

    public function parseBirthday(?string $value): ?Carbon
    {
        $value = trim((string) $value);
        if ($value === '' || str_starts_with($value, '0000')) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d', substr($value, 0, 10))->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Release the letter. $rows: [ ['relationship'=>'mother|father','email'=>..,
     * 'email_confirmation'=>.. (required when the address differs from the record),
     * 'send'=>bool, 'update_record'=>bool], ... ]
     */
    public function release(Correspondence $c, User $rmu, array $rows, ?string $ip = null): Correspondence
    {
        abort_unless($c->status === 'pending', 422, 'Only a pending request can be released.');

        if (! $this->studentBirthday($c->student_id)) {
            throw ValidationException::withMessages([
                'recipients' => 'This scholar has no valid birthday on record, so parents cannot verify and open the letter. Update the student record first.',
            ]);
        }

        $record  = collect($this->candidates($c->student_id))->keyBy('relationship');
        $chosen  = [];
        $errors  = [];
        $usedKey = [];

        foreach ($rows as $row) {
            $rel = $row['relationship'] ?? null;
            if (! isset(self::PARENT_COLUMNS[$rel]) || empty($row['send'])) {
                continue;
            }

            $email = trim((string) ($row['email'] ?? ''));
            $label = ucfirst($rel);

            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors["recipients.{$rel}"] = "{$label}'s email address is not a valid address.";
                continue;
            }

            $onRecord = Str::lower($record[$rel]['email']) === Str::lower($email) && $record[$rel]['status'] !== 'invalid';
            if (! $onRecord) {
                if (Str::lower(trim((string) ($row['email_confirmation'] ?? ''))) !== Str::lower($email)) {
                    $errors["recipients.{$rel}"] = "Please type {$label}'s new address a second time to confirm it.";
                    continue;
                }
            }

            $key = Str::lower($email);
            if (isset($usedKey[$key])) {
                continue; // same inbox for both parents: send once
            }
            $usedKey[$key] = true;

            $chosen[] = [
                'relationship'  => $rel,
                'email'         => $email,
                'source'        => $onRecord ? 'record' : 'manual',
                'update_record' => ! $onRecord && ! empty($row['update_record']),
                'old'           => $record[$rel]['email'],
            ];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        if (! $chosen) {
            throw ValidationException::withMessages(['recipients' => 'Select at least one parent/guardian with a valid email address.']);
        }

        $recipientIds = DB::transaction(function () use ($c, $rmu, $chosen, $ip) {
            $ids = [];

            foreach ($chosen as $r) {
                if ($r['update_record']) {
                    DB::table('students')->where('id', $c->student_id)->update([self::PARENT_COLUMNS[$r['relationship']] => $r['email']]);
                    $this->log($c->id, 'student_email_updated', $rmu->id, null, [
                        'relationship' => $r['relationship'],
                        'old'          => $r['old'] !== '' ? CorrespondenceRecipient::maskEmail($r['old']) : null,
                        'new'          => CorrespondenceRecipient::maskEmail($r['email']),
                    ], $ip);
                }
                if ($r['source'] === 'manual') {
                    $this->log($c->id, 'email_entered', $rmu->id, null, [
                        'relationship' => $r['relationship'],
                        'old'          => $r['old'] !== '' ? CorrespondenceRecipient::maskEmail($r['old']) : null,
                        'new'          => CorrespondenceRecipient::maskEmail($r['email']),
                    ], $ip);
                }

                $recipient = CorrespondenceRecipient::create([
                    'correspondence_id' => $c->id,
                    'relationship'      => $r['relationship'],
                    'email'             => $r['email'],
                    'email_source'      => $r['source'],
                    'email_status'      => 'pending',
                ]);
                $ids[] = $recipient->id;
            }

            $c->update(['status' => 'released', 'released_by' => $rmu->id, 'released_at' => now()]);
            $this->log($c->id, 'released', $rmu->id, null, ['recipients' => count($ids)], $ip);

            return $ids;
        });

        foreach ($recipientIds as $id) {
            SendCorrespondenceNotice::dispatch($id);
        }

        $this->notifyRequesterReleased($c->fresh(['requester']), count($recipientIds));

        return $c;
    }

    /** Resend = a fresh link for the same recipient (old link dies, attempts/lock reset). */
    public function resend(CorrespondenceRecipient $recipient, User $rmu, ?string $ip = null): void
    {
        abort_unless($recipient->correspondence?->status === 'released', 422, 'Only a released letter can be resent.');

        CorrespondenceRecipient::withoutEvents(fn () => $recipient->update([
            'email_status'    => 'pending',
            'email_error'     => null,
            'failed_attempts' => 0,
            'locked_at'       => null,
            'revoked_at'      => null,
        ]));
        $this->log($recipient->correspondence_id, 'resend_requested', $rmu->id, $recipient->id, [], $ip);

        SendCorrespondenceNotice::dispatch($recipient->id, true);
    }

    public function revoke(CorrespondenceRecipient $recipient, User $rmu, ?string $ip = null): void
    {
        CorrespondenceRecipient::withoutEvents(fn () => $recipient->update(['revoked_at' => now()]));
        $this->log($recipient->correspondence_id, 'link_revoked', $rmu->id, $recipient->id, [], $ip);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function nextReference(): string
    {
        $year = (int) date('Y');

        $row = DB::table('correspondence_sequences')->where('year', $year)->lockForUpdate()->first();
        if (! $row) {
            DB::table('correspondence_sequences')->insert(['year' => $year, 'last_number' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $n = 1;
        } else {
            $n = $row->last_number + 1;
            DB::table('correspondence_sequences')->where('id', $row->id)->update(['last_number' => $n, 'updated_at' => now()]);
        }

        return sprintf('RMU-%d-%04d', $year, $n);
    }

    /** Validate and store a base64 PDF on private S3 (Cloudflare blocks multipart uploads). @return array{0:string,1:string} */
    private function storePdf(string $dataUri, string $originalName): array
    {
        $base64  = str_contains($dataUri, ',') ? explode(',', $dataUri, 2)[1] : $dataUri;
        $content = base64_decode($base64, true);

        if ($content === false || $content === '') {
            throw ValidationException::withMessages(['file_base64' => 'Invalid file data. Please attach the PDF again.']);
        }
        if (strlen($content) > self::MAX_PDF_BYTES) {
            throw ValidationException::withMessages(['file_base64' => 'The PDF must be 10 MB or smaller.']);
        }
        if (! str_starts_with($content, '%PDF')) {
            throw ValidationException::withMessages(['file_base64' => 'Only PDF files are accepted.']);
        }

        $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', pathinfo($originalName, PATHINFO_FILENAME)) ?: 'letter';
        $name = Str::limit($safe, 100, '') . '.pdf';
        $key  = 'correspondences/' . date('Y') . '/' . Str::random(40) . '.pdf';

        Storage::disk('s3')->put($key, $content);

        return [$key, $name];
    }

    private function notifyRmu(Correspondence $c): void
    {
        try {
            User::havingPermission('rmu.correspondences.send')->where('status', '<>', 'inactive')->get()->each(
                fn (User $u) => NotificationService::notifyUser($u, 'RMU Correspondence', $c->reference_no, 'New letter for release', route('correspondences.show', $c->id))
            );
        } catch (\Throwable $e) {
            logger()->warning('Correspondence: RMU notification failed', ['id' => $c->id, 'error' => $e->getMessage()]);
        }
    }

    private function notifyRequesterReleased(Correspondence $c, int $recipientCount): void
    {
        $requester = $c->requester;
        if (! $requester) {
            return;
        }

        try {
            NotificationService::notifyUser($requester, 'RMU Correspondence', $c->reference_no, 'Released to parent/guardian', route('correspondences.show', $c->id));
            if ($requester->email) {
                Mail::to($requester->email)->queue(new CorrespondenceReleasedMail($c, $recipientCount));
            }
        } catch (\Throwable $e) {
            logger()->warning('Correspondence: requester confirmation failed', ['id' => $c->id, 'error' => $e->getMessage()]);
        }
    }
}
