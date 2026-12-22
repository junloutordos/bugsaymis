<?php

namespace App\Services\ALP;

use App\Models\ALP\AlpNotice;
use App\Models\ALP\AlpNoticeFile;
use App\Models\ALP\AlpProgramCycle;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ALP Notices: posted by the ALP Coordinator (the cycle's coordinator, or anyone with alp.coordinate / alp.manage),
 * read by the active members of the clubs they are addressed to. A notice or attachment that is taken down stays in the database for the audit.
 */
class AlpNoticeService
{
    public function __construct(
        private readonly AlpAccessService $access,
        private readonly AlpFileService $files,
        private readonly AlpWorkflowService $workflow,
    ) {}

    /** Whether the user may post to every club (the ALP-wide coordinator role). */
    public function postsToAllClubs(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyPermission(['alp.manage', 'alp.coordinate']) || $this->access->isAlpCoordinator($user);
    }

    /** The clubs of the school year the user may post a notice to (open clubs only), for the register's composer. */
    public function postableClubs(User $user, ?int $schoolYearId): Collection
    {
        if (! $schoolYearId) {
            return collect();
        }
        $cycles = $this->openCycles($schoolYearId)->load('program:id,code,name');

        return $this->postsToAllClubs($user) ? $cycles : $cycles->filter(fn (AlpProgramCycle $c) => $this->access->canManage($user, $c))->values();
    }

    /**
     * Publish a notice. $cycleIds are the clubs it is for when audience is 'selected'; 'all' resolves to every club of
     * the school year that is not closed, at posting time. $files: [['name' => string, 'data' => data URI], ...].
     *
     * @param  array<int>  $cycleIds
     * @param  array<int, array{name: string, data: string}>  $files
     */
    public function create(User $actor, array $data, array $cycleIds, array $files = []): AlpNotice
    {
        $audience = $data['audience'] ?? 'selected';
        $cycles = $audience === 'all'
            ? $this->openCycles((int) $data['school_year_id'])
            : AlpProgramCycle::whereIn('id', $cycleIds)->where('school_year_id', $data['school_year_id'])->get();

        abort_if($cycles->isEmpty(), 422, 'Choose at least one ALP club for this notice.');
        $this->authorizePost($actor, $audience, $cycles);

        // Validate and store the files first, so a bad file leaves nothing half-published.
        $stored = array_map(fn (array $file) => $this->storeFile($file), $files);

        return DB::transaction(function () use ($actor, $data, $audience, $cycles, $stored) {
            $notice = AlpNotice::create([
                'school_year_id' => $data['school_year_id'],
                'category' => $data['category'],
                'title' => trim($data['title']),
                'body' => AlpRichText::clean($data['body'] ?? ''),
                'memo_no' => $data['memo_no'] ?? null,
                'issued_by' => $data['issued_by'] ?? null,
                'date_issued' => $data['date_issued'],
                'effective_from' => $data['effective_from'] ?? null,
                'effective_to' => $data['effective_to'] ?? $data['effective_from'] ?? null,
                'audience' => $audience,
                'status' => 'published',
                'published_at' => now(),
                'record_only' => (bool) ($data['record_only'] ?? false),
                'created_by' => $actor->id,
            ]);
            $notice->cycles()->attach($cycles->pluck('id')->all());
            foreach ($stored as $file) {
                $notice->files()->create($file + ['uploaded_by' => $actor->id]);
            }
            foreach ($cycles as $cycle) {
                $this->workflow->log($cycle, $actor, 'notice_published', $notice, ['title' => $notice->title, 'category' => $notice->category, 'memo_no' => $notice->memo_no]);
            }

            return $notice;
        });
    }

    public const MAX_FILES = 5;

    /** Corrections after publishing: the wording, dates and attachments. A removed file keeps its row (audit). */
    public function update(AlpNotice $notice, User $actor, array $data, array $files = []): AlpNotice
    {
        abort_if($notice->status === 'archived', 422, 'An archived notice can no longer be edited.');
        $this->authorizePost($actor, $notice->audience, $notice->cycles);

        // Only this notice's own files can be removed; ids of other notices are ignored.
        $removing = $notice->files()->whereIn('id', $data['remove_file_ids'] ?? [])->get();
        if ($files && $notice->files()->count() - $removing->count() + count($files) > self::MAX_FILES) {
            throw ValidationException::withMessages(['files' => 'Attach at most '.self::MAX_FILES.' files to one notice.']);
        }
        $stored = array_map(fn (array $file) => $this->storeFile($file), $files);

        return DB::transaction(function () use ($notice, $actor, $data, $stored, $removing) {
            $notice->update([
                'category' => $data['category'] ?? $notice->category,
                'title' => trim($data['title'] ?? $notice->title),
                'body' => array_key_exists('body', $data) ? AlpRichText::clean($data['body']) : $notice->body,
                'memo_no' => $data['memo_no'] ?? $notice->memo_no,
                'issued_by' => $data['issued_by'] ?? $notice->issued_by,
                'date_issued' => $data['date_issued'] ?? $notice->date_issued,
                'effective_from' => $data['effective_from'] ?? $notice->effective_from,
                'effective_to' => $data['effective_to'] ?? $data['effective_from'] ?? $notice->effective_to,
            ]);
            foreach ($removing as $file) {
                $file->update(['removed_at' => now(), 'removed_by' => $actor->id]);
            }
            foreach ($stored as $file) {
                $notice->files()->create($file + ['uploaded_by' => $actor->id]);
            }
            foreach ($notice->cycles as $cycle) {
                $this->workflow->log($cycle, $actor, 'notice_updated', $notice, ['title' => $notice->title] + ($removing->isEmpty() ? [] : ['removed_files' => $removing->pluck('original_name')->all()]));
            }

            return $notice->refresh();
        });
    }

    public function archive(AlpNotice $notice, User $actor, string $reason): AlpNotice
    {
        abort_if($notice->status === 'archived', 422, 'This notice is already archived.');
        $this->authorizePost($actor, $notice->audience, $notice->cycles);

        $notice->update(['status' => 'archived', 'archived_at' => now(), 'archived_by' => $actor->id, 'archive_reason' => $reason]);
        foreach ($notice->cycles as $cycle) {
            $this->workflow->log($cycle, $actor, 'notice_archived', $notice, ['title' => $notice->title, 'reason' => $reason]);
        }

        return $notice->refresh();
    }

    /** Take a notice down for everyone. The row, its files and the reason stay in the database. */
    public function delete(AlpNotice $notice, User $actor, string $reason): void
    {
        $this->authorizePost($actor, $notice->audience, $notice->cycles);

        $notice->update(['status' => 'deleted', 'deleted_at' => now(), 'deleted_by' => $actor->id, 'delete_reason' => $reason]);
        foreach ($notice->cycles as $cycle) {
            $this->workflow->log($cycle, $actor, 'notice_deleted', $notice, ['title' => $notice->title, 'reason' => $reason]);
        }
    }

    /** Published notices addressed to a club the student is an active member of, newest first. */
    public function forStudent(Student $student): Collection
    {
        return AlpNotice::query()
            ->where('status', 'published')
            ->whereHas('cycles.memberships', fn ($q) => $q->where('student_id', $student->id)->where('status', 'active'))
            ->with(['files', 'cycles.program:id,code,name', 'creator:id,name'])
            ->orderByDesc('date_issued')->orderByDesc('id')
            ->get();
    }

    /** Whether the student is an active member of a club the notice is addressed to. */
    public function visibleToStudent(AlpNotice $notice, Student $student): bool
    {
        return $notice->status === 'published'
            && $notice->cycles()->whereHas('memberships', fn ($q) => $q->where('student_id', $student->id)->where('status', 'active'))->exists();
    }

    /** A notice as the web pages show it. $fileRoute is the named route that serves an attachment: [notice id, file id]. */
    public function present(AlpNotice $n, string $fileRoute): array
    {
        return [
            'id' => $n->id,
            'category' => $n->category,
            'title' => $n->title,
            'body' => $n->body,
            'memo_no' => $n->memo_no,
            'issued_by' => $n->issued_by,
            'date_issued' => $n->date_issued?->toDateString(),
            'effective_from' => $n->effective_from?->toDateString(),
            'effective_to' => $n->effective_to?->toDateString(),
            'audience' => $n->audience,
            'status' => $n->status,
            'record_only' => $n->record_only,
            'published_at' => $n->published_at?->toIso8601String(),
            'notified_at' => $n->notified_at?->toIso8601String(),
            'created_by' => $n->creator?->name,
            'archived_at' => $n->archived_at?->toIso8601String(),
            'archive_reason' => $n->archive_reason,
            'clubs' => $n->cycles->map(fn ($c) => ['id' => $c->id, 'code' => $c->program?->code, 'name' => $c->program?->name])->values()->all(),
            'files' => $n->files->map(fn (AlpNoticeFile $f) => [
                'id' => $f->id, 'name' => $f->original_name, 'mime' => $f->mime, 'size' => $f->size,
                'url' => route($fileRoute, [$n->id, $f->id]),
            ])->values()->all(),
        ];
    }

    /** Ids of the given notices this student has not opened yet. */
    public function unreadIds(Student $student, Collection $notices): array
    {
        $read = DB::table('alp_notice_reads')->where('student_id', $student->id)->whereIn('alp_notice_id', $notices->pluck('id'))->pluck('alp_notice_id');

        return $notices->pluck('id')->diff($read)->values()->all();
    }

    public function markRead(AlpNotice $notice, Student $student): void
    {
        DB::table('alp_notice_reads')->insertOrIgnore(['alp_notice_id' => $notice->id, 'student_id' => $student->id, 'read_at' => now()]);
    }

    public function markAllRead(Student $student): void
    {
        foreach ($this->unreadIds($student, $this->forStudent($student)) as $id) {
            DB::table('alp_notice_reads')->insertOrIgnore(['alp_notice_id' => $id, 'student_id' => $student->id, 'read_at' => now()]);
        }
    }

    /**
     * The published suspension / schedule-change notices that cover dates for this club, earliest first. The
     * attendance grid flags these dates with their memo; the recorded attendance itself is never touched.
     *
     * @return array<int, array{id: int, category: string, title: string, memo_no: ?string, from: string, to: string, files: array}>
     */
    public function suspensionsFor(AlpProgramCycle $cycle): array
    {
        return AlpNotice::query()
            ->where('status', 'published')
            ->whereIn('category', AlpNotice::SUSPENDING)
            ->whereNotNull('effective_from')
            ->whereHas('cycles', fn ($q) => $q->where('alp_program_cycles.id', $cycle->id))
            ->with('files')
            ->orderBy('effective_from')
            ->get()
            ->map(fn (AlpNotice $n) => [
                'id' => $n->id,
                'category' => $n->category,
                'title' => $n->title,
                'memo_no' => $n->memo_no,
                'from' => $n->effective_from->toDateString(),
                'to' => ($n->effective_to ?? $n->effective_from)->toDateString(),
                'files' => $n->files->map(fn ($f) => ['id' => $f->id, 'name' => $f->original_name, 'url' => route('alp.notices.files.show', [$n->id, $f->id])])->values()->all(),
            ])->values()->all();
    }

    /** Whether the user sees notices of every club (managers, coordinators-at-large, approvers, auditors). */
    public function seesAllClubs(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyPermission(['alp.manage', 'alp.coordinate', 'alp.registrar-certify', 'alp.approve', 'alp.reports', 'alp.audit']) || $this->access->isAlpCoordinator($user);
    }

    /**
     * The audit register: notices the user may see, filtered. Filters: school_year_id, cycle_id, category, status
     * (published|archived), q (title or memo no.), from/to (dates the notice covers, or its date issued when it covers none).
     */
    public function register(User $user, array $filters): Collection
    {
        $query = AlpNotice::query()->where('status', '<>', 'deleted')->with(['files', 'cycles.program:id,code,name', 'creator:id,name']);

        if (! $this->seesAllClubs($user)) {
            $query->whereHas('cycles', fn ($q) => $q->where('alp_program_cycles.coordinator_id', $user->id)->orWhere('alp_program_cycles.adviser_id', $user->id));
        }
        if (! empty($filters['school_year_id'])) {
            $query->where('school_year_id', $filters['school_year_id']);
        }
        if (! empty($filters['cycle_id'])) {
            $query->whereHas('cycles', fn ($q) => $q->where('alp_program_cycles.id', $filters['cycle_id']));
        }
        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['q'])) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($filters['q'])).'%';
            $query->where(fn ($q) => $q->where('title', 'like', $term)->orWhere('memo_no', 'like', $term));
        }
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        if ($from || $to) {
            $query->where(function ($q) use ($from, $to) {
                $q->where(function ($covers) use ($from, $to) {
                    $covers->whereNotNull('effective_from');
                    $to && $covers->where('effective_from', '<=', $to);
                    $from && $covers->whereRaw('COALESCE(effective_to, effective_from) >= ?', [$from]);
                })->orWhere(function ($issued) use ($from, $to) {
                    $issued->whereNull('effective_from');
                    $from && $issued->where('date_issued', '>=', $from);
                    $to && $issued->where('date_issued', '<=', $to);
                });
            });
        }

        return $query->orderByDesc('date_issued')->orderByDesc('id')->get();
    }

    /** Every club of the school year that is still open (not closed). */
    public function openCycles(int $schoolYearId): Collection
    {
        return AlpProgramCycle::where('school_year_id', $schoolYearId)->where('status', '<>', 'closed')->get();
    }

    private function authorizePost(User $actor, string $audience, Collection $cycles): void
    {
        if ($this->postsToAllClubs($actor)) {
            return;
        }
        abort_if($audience === 'all', 403, 'Only the ALP Coordinator can post a notice to all clubs.');
        foreach ($cycles as $cycle) {
            $this->access->authorizeManage($actor, $cycle);
        }
    }

    /** @return array{file_id: string, original_name: string, mime: string, size: int} */
    private function storeFile(array $file): array
    {
        $data = (string) ($file['data'] ?? '');
        if (! preg_match('/^data:([^;]+);base64,(.+)$/s', $data, $m)) {
            throw ValidationException::withMessages(['files' => 'Each attachment must be a base64 data URI.']);
        }
        $fileId = $this->files->uploadDataUri('notices', $data);

        return [
            'file_id' => $fileId,
            'original_name' => mb_substr(basename((string) ($file['name'] ?? 'attachment')), 0, 200),
            'mime' => strtolower($m[1]),
            'size' => strlen((string) base64_decode($m[2], true)),
        ];
    }
}
