<?php

namespace App\Http\Controllers\Administration;

use App\Http\Controllers\Controller;
use App\Jobs\NotifyAnnouncementJob;
use App\Jobs\SendAnnouncementEmail;
use App\Models\Administration\AnnouncementRecipient;
use App\Services\AnnouncementDelivery;
use App\Services\NoticeAudienceResolver;
use App\Models\Administration\Announcement;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class AnnouncementController extends Controller
{
    public function index(): Response
    {
        $user      = Auth::user();
        $canManage = $user->isSuperAdmin() || $user->hasPermission('announcements.manage');

        $query = Announcement::with(['createdBy:id,name', 'targets:id,name'])
            ->withCount([
                'recipients',
                'recipients as email_sent_count'    => fn ($q) => $q->where('email_status', 'sent'),
                'recipients as email_failed_count'  => fn ($q) => $q->where('email_status', 'failed'),
                'recipients as email_pending_count' => fn ($q) => $q->where('email_status', 'pending'),
                'recipients as email_skipped_count' => fn ($q) => $q->where('email_status', 'skipped'),
            ])
            ->orderByDesc(DB::raw('COALESCE(published_at, created_at)'));

        if (! $canManage) {
            $query->visibleTo($user);
        }

        $announcements = $query->get()->map(fn ($a) => [
            'id'           => $a->id,
            'title'        => $a->title,
            'body'         => $a->body,
            'poster_path'  => $a->poster_path,
            'audience'     => $a->audience,
            'status'       => $a->status,
            'published_at' => $a->published_at?->toIso8601String(),
            'created_at'   => $a->created_at?->toIso8601String(),
            'created_by'   => $a->createdBy?->name,
            'target_ids'   => $a->audience === 'specific' ? $a->targets->pluck('id')->all() : [],
            'target_count' => $a->audience === 'specific' ? $a->targets->count() : null,
            // null = published before email tracking existed (no recipient rows)
            'email_counts' => $canManage && $a->recipients_count > 0 ? [
                'total'   => $a->recipients_count,
                'sent'    => $a->email_sent_count,
                'failed'  => $a->email_failed_count,
                'pending' => $a->email_pending_count,
                'skipped' => $a->email_skipped_count,
            ] : null,
        ]);

        return Inertia::render('Administration/Announcements/Index', [
            'announcements' => $announcements,
            'employees'     => $canManage
                ? User::employees()->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name', 'position'])
                : [],
            'canManage'     => $canManage,
            'audienceCounts' => $canManage ? app(NoticeAudienceResolver::class)->counts() : null,
        ]);
    }

    public function show(Announcement $announcement): Response
    {
        $user      = Auth::user();
        $canManage = $user->isSuperAdmin() || $user->hasPermission('announcements.manage');

        if (! $canManage) {
            abort_unless(
                Announcement::visibleTo($user)->whereKey($announcement->id)->exists(),
                404
            );
        }

        $announcement->load(['createdBy:id,name', 'targets:id,name']);

        $payload = [
            'id'           => $announcement->id,
            'title'        => $announcement->title,
            'body'         => $announcement->body,
            'poster_path'  => $announcement->poster_path,
            'audience'     => $announcement->audience,
            'status'       => $announcement->status,
            'published_at' => $announcement->published_at?->toIso8601String(),
            'created_at'   => $announcement->created_at?->toIso8601String(),
            'created_by'   => $announcement->createdBy?->name,
            'target_ids'   => $announcement->audience === 'specific' ? $announcement->targets->pluck('id')->all() : [],
            'target_count' => $announcement->audience === 'specific' ? $announcement->targets->count() : null,
        ];

        $recipients = [];
        $stats = null;

        if ($canManage) {
            $recipients = $announcement->recipients()->orderBy('name')->get()->map(fn ($r) => [
                'id'          => $r->id,
                'type'        => $r->recipient_type,
                'name'        => $r->name,
                'email'       => $r->email,
                'status'      => $r->email_status,
                'emailed_at'  => $r->emailed_at?->toIso8601String(),
                'error'       => $r->email_error,
            ])->all();

            $byStatus = collect($recipients)->countBy('status');
            $stats = [
                'total'   => count($recipients),
                'sent'    => $byStatus['sent'] ?? 0,
                'failed'  => $byStatus['failed'] ?? 0,
                'pending' => $byStatus['pending'] ?? 0,
                'skipped' => $byStatus['skipped'] ?? 0,
                'read'    => $announcement->acknowledgments()->count(),
                'by_type' => collect($recipients)->countBy('type')->all(),
            ];
        }

        return Inertia::render('Administration/Announcements/Show', [
            'announcement' => $payload,
            'recipients'   => $recipients,
            'stats'        => $stats,
            'canManage'    => $canManage,
            'audienceCounts' => $canManage ? app(NoticeAudienceResolver::class)->counts() : null,
            'employees'    => $canManage
                ? User::employees()->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name', 'position'])
                : [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateAnnouncement($request);

        DB::transaction(function () use ($data) {
            $announcement = Announcement::create([
                'title'      => $data['title'],
                'body'       => $data['body'],
                'audience'   => $data['audience'],
                'created_by' => Auth::id(),
            ]);

            if ($data['audience'] === 'specific') {
                $announcement->targets()->sync($data['targets']);
            }

            $this->storePoster($announcement, $data);
        });

        return back()->with('success', 'Announcement created as draft. Publish it when ready.');
    }

    public function update(Request $request, Announcement $announcement): RedirectResponse
    {
        $data = $this->validateAnnouncement($request);

        DB::transaction(function () use ($announcement, $data) {
            $announcement->update([
                'title'    => $data['title'],
                'body'     => $data['body'],
                'audience' => $data['audience'],
            ]);

            $announcement->targets()->sync($data['audience'] === 'specific' ? $data['targets'] : []);

            $this->storePoster($announcement, $data);
        });

        return back()->with('success', 'Announcement updated.');
    }

    public function publish(Announcement $announcement): RedirectResponse
    {
        if ($announcement->isPublished()) {
            return back()->withErrors(['status' => 'This announcement is already published.']);
        }

        $announcement->update(['status' => 'published', 'published_at' => now()]);

        // Snapshot recipients now so the details page is accurate immediately;
        // the job then emails each one and sends bell/push notifications.
        app(AnnouncementDelivery::class)->snapshot($announcement);

        NotifyAnnouncementJob::dispatch($announcement->id);

        return back()->with('success', 'Announcement published. Recipients are being notified and emailed.');
    }

    public function resendRecipient(Announcement $announcement, AnnouncementRecipient $recipient): RedirectResponse
    {
        abort_unless($recipient->announcement_id === $announcement->id, 404);

        $recipient->update(['email_status' => 'pending', 'email_error' => null]);
        SendAnnouncementEmail::dispatch($announcement->id, $recipient->id, true);

        return back()->with('success', 'Email re-queued for ' . ($recipient->name ?: 'recipient') . '.');
    }

    public function resendBulk(Request $request, Announcement $announcement): RedirectResponse
    {
        $data = $request->validate([
            'recipient_ids'   => 'nullable|array',
            'recipient_ids.*' => 'integer',
            'only_unsent'     => 'boolean',
        ]);

        $onlyUnsent = (bool) ($data['only_unsent'] ?? false);
        $query = $announcement->recipients();

        if ($onlyUnsent) {
            $query->whereIn('email_status', ['pending', 'failed']);
        } elseif (! empty($data['recipient_ids'])) {
            $query->whereIn('id', $data['recipient_ids']);
        }

        $ids = $query->pluck('id');

        if ($ids->isEmpty()) {
            return back()->withErrors(['email' => $onlyUnsent ? 'Everyone has already been emailed.' : 'No recipients selected.']);
        }

        $announcement->recipients()->whereIn('id', $ids)->update(['email_status' => 'pending', 'email_error' => null]);
        $ids->each(fn ($id) => SendAnnouncementEmail::dispatch($announcement->id, $id, ! $onlyUnsent));

        return back()->with('success', "Re-queued {$ids->count()} email(s).");
    }

    public function destroy(Announcement $announcement): RedirectResponse
    {
        if ($announcement->poster_path) {
            try {
                Storage::disk('s3')->delete($announcement->poster_path);
            } catch (\Throwable $e) {
                logger()->warning('Announcement poster delete failed', ['id' => $announcement->id, 'error' => $e->getMessage()]);
            }
        }

        $announcement->delete(); // pivot + recipients cascade

        // Not back(): from the details page that would be the deleted record's own URL.
        return redirect()->route('announcements.index')->with('success', 'Announcement deleted.');
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function validateAnnouncement(Request $request): array
    {
        return $request->validate([
            'title'         => 'required|string|max:255',
            'body'          => 'required|string|max:10000',
            'audience'      => 'required|in:all,employees,students,parents,specific',
            'targets'       => 'required_if:audience,specific|array',
            'targets.*'     => 'integer|exists:users,id',
            'poster_base64' => 'nullable|string',
            'poster_mime'   => 'nullable|string|in:image/jpeg,image/png,image/webp',
        ], [
            'targets.required_if' => 'Select at least one recipient for a specific-audience announcement.',
        ]);
    }

    /** Decode base64 poster (Cloudflare-safe JSON upload) and store in S3. */
    private function storePoster(Announcement $announcement, array $data): void
    {
        if (empty($data['poster_base64'])) {
            return;
        }

        $raw = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $data['poster_base64']), true);
        if ($raw === false) {
            return;
        }

        $ext  = match ($data['poster_mime'] ?? 'image/jpeg') {
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => 'jpg',
        };
        $path = "announcements/{$announcement->id}_" . time() . ".{$ext}";

        Storage::disk('s3')->put($path, $raw);

        if ($announcement->poster_path && $announcement->poster_path !== $path) {
            try {
                Storage::disk('s3')->delete($announcement->poster_path);
            } catch (\Throwable) {
            }
        }

        $announcement->update(['poster_path' => $path]);
    }
}
