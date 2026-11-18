<?php

namespace App\Services;

use App\Mail\AnnouncementMail;
use App\Models\Administration\Announcement;
use App\Models\Administration\AnnouncementRecipient;
use App\Models\User;
use App\Services\Notifications\NotificationPreferenceService as Prefs;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/**
 * Snapshots who an announcement reaches (one row per person, with the email
 * address as it was at publish time) and delivers the email for one row.
 */
class AnnouncementDelivery
{
    public function __construct(private NoticeAudienceResolver $resolver) {}

    /** Audience → recipient rows. Idempotent: does nothing if rows already exist. */
    public function snapshot(Announcement $announcement): int
    {
        if ($announcement->recipients()->exists()) {
            return $announcement->recipients()->count();
        }

        $rows = [];
        $now  = now();
        $base = ['announcement_id' => $announcement->id, 'created_at' => $now, 'updated_at' => $now,
                 'user_id' => null, 'student_id' => null, 'parent_contact_id' => null,
                 'email_status' => 'pending', 'emailed_at' => null, 'email_error' => null];

        if ($announcement->audience === 'specific') {
            $users = $announcement->targets()->where('status', '<>', 'inactive')->get();
            $students = $parents = collect();
        } else {
            $resolved = $this->resolver->resolve($announcement->audience);
            [$users, $students, $parents] = [$resolved['users'], $resolved['students'], $resolved['parents']];
        }

        foreach ($users as $u) {
            $rows[] = array_merge($base, ['recipient_type' => 'staff', 'user_id' => $u->id,
                'name' => $u->name, 'email' => $u->email ?: null]);
        }
        foreach ($students as $s) {
            $rows[] = array_merge($base, ['recipient_type' => 'student', 'student_id' => $s->id,
                'name' => $s->full_name, 'email' => $s->student_email ?: null]);
        }
        foreach ($parents as $p) {
            $rows[] = array_merge($base, ['recipient_type' => 'parent', 'parent_contact_id' => $p->id,
                'name' => $p->name, 'email' => $p->email ?: null]);
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            AnnouncementRecipient::insert($chunk);
        }

        return count($rows);
    }

    /** Send (or skip) the email for one recipient row. Returns sent|skipped|failed. */
    public function deliver(AnnouncementRecipient $recipient, Announcement $announcement): string
    {
        $skip = $this->skipReason($recipient);
        if ($skip) {
            $recipient->update(['email_status' => 'skipped', 'email_error' => $skip]);

            return 'skipped';
        }

        try {
            Mail::to($recipient->email)->send(new AnnouncementMail(
                $announcement,
                $recipient->name ?: 'there',
                $recipient->recipient_type === 'staff',
                $this->posterData($announcement),
            ));
            $recipient->update(['email_status' => 'sent', 'emailed_at' => now(), 'email_error' => null]);

            return 'sent';
        } catch (\Throwable $e) {
            $recipient->update(['email_status' => 'failed', 'email_error' => mb_substr($e->getMessage(), 0, 1000)]);
            logger()->warning('Announcement email failed', [
                'announcement_id' => $announcement->id,
                'recipient_id'    => $recipient->id,
                'error'           => $e->getMessage(),
            ]);

            return 'failed';
        }
    }

    private function skipReason(AnnouncementRecipient $r): ?string
    {
        if (empty($r->email)) {
            return 'No email on file for this recipient.';
        }

        if ($r->recipient_type === 'staff') {
            $user = $r->user_id ? User::find($r->user_id) : null;
            if (! $user || $user->status === 'inactive') {
                return 'Account is inactive.';
            }
            if (! Prefs::shouldDeliver($user, 'announcements', 'email')) {
                return 'Opted out of announcement emails.';
            }
        }

        if ($r->recipient_type === 'parent') {
            $parent = $r->parent_contact_id
                ? \App\Models\StudentAttendance\ParentContact::find($r->parent_contact_id) : null;
            if (! $parent || $parent->status !== 'active' || ! $parent->notify_email) {
                return 'Email notifications are turned off.';
            }
        }

        return null;
    }

    /** Poster bytes to embed inline (private bucket — no public URL). Null when absent or too large. */
    private function posterData(Announcement $announcement): ?array
    {
        if (! $announcement->poster_path) {
            return null;
        }

        try {
            $disk = Storage::disk('s3');
            if ($disk->size($announcement->poster_path) > 1_500_000) {
                return null;
            }
            $raw = $disk->get($announcement->poster_path);
            if ($raw === null) {
                return null;
            }

            return [
                'data' => $raw,
                'mime' => match (strtolower(pathinfo($announcement->poster_path, PATHINFO_EXTENSION))) {
                    'png' => 'image/png', 'webp' => 'image/webp', default => 'image/jpeg',
                },
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
