<?php

namespace App\Services\TeacherEvaluation;

use App\Models\FacultyLoading\AcademicTerm;
use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class PeriodService
{
    public function __construct(private TaskGenerationService $tasks, private ResultService $results) {}

    public function create(array $data): Period
    {
        $this->assertPublished((int) $data['form_id']);
        $term = AcademicTerm::findOrFail($data['academic_term_id']);

        return Period::create([
            'school_year_id' => $term->school_year_id,
            'academic_term_id' => $term->id,
            'form_id' => $data['form_id'],
            'name' => $data['name'],
            'opens_on' => $data['opens_on'] ?? null,
            'closes_on' => $data['closes_on'] ?? null,
            'status' => 'draft',
        ]);
    }

    public function update(Period $period, array $data): Period
    {
        if ($period->status === 'finalized') {
            throw new \DomainException('A finalized period cannot be edited.');
        }
        $period->update(array_intersect_key($data, array_flip(['name', 'opens_on', 'closes_on'])));

        return $period;
    }

    public function open(Period $period, User $by): Period
    {
        if ($period->status !== 'draft') {
            throw new \DomainException('Only a draft period can be opened.');
        }
        $this->assertNoOtherOpen($period);

        return DB::transaction(function () use ($period, $by) {
            $this->tasks->generate($period);
            $period->update(['status' => 'open', 'opened_at' => now(), 'opened_by' => $by->id]);

            return $period;
        });
    }

    /** @return array{created:int, removed:int, updated:int} */
    public function sync(Period $period): array
    {
        if ($period->status !== 'open') {
            throw new \DomainException('Only an open period can be synced.');
        }

        return $this->tasks->generate($period);
    }

    public function incomplete(Period $period): int
    {
        return Task::where('period_id', $period->id)->whereIn('status', ['pending', 'in_progress'])->count();
    }

    public function close(Period $period, User $by, bool $force = false): Period
    {
        if ($period->status !== 'open') {
            throw new \DomainException('Only an open period can be closed.');
        }
        $incomplete = $this->incomplete($period);
        if ($incomplete > 0 && ! $force) {
            throw new IncompleteTasksException($incomplete);
        }
        $period->update(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $by->id]);

        return $period;
    }

    public function reopen(Period $period, User $by): Period
    {
        if ($period->status !== 'closed') {
            throw new \DomainException('Only a closed period can be reopened.');
        }
        $this->assertNoOtherOpen($period);
        $period->update(['status' => 'open', 'closed_at' => null, 'closed_by' => null]);

        return $period;
    }

    public function finalize(Period $period, User $by): Period
    {
        if ($period->status !== 'closed') {
            throw new \DomainException('Close the evaluation before finalizing results.');
        }

        $finalized = DB::transaction(function () use ($period, $by) {
            // Unsubmitted drafts are identified opinions that never enter results: drop them at finalize.
            Task::where('period_id', $period->id)->where('status', '!=', 'submitted')->update(['draft' => null]);
            $this->results->compute($period);
            $period->update(['status' => 'finalized', 'finalized_at' => now(), 'finalized_by' => $by->id]);

            return $period;
        });

        // The student evaluation fills Quality on some IPCR rows, which may have been the last thing they waited for.
        app(\App\Services\IPCRV2\Rating\RowRatingService::class)->noticeAllResolved();

        return $finalized;
    }

    private function assertPublished(int $formId): void
    {
        if (! Form::whereKey($formId)->where('status', 'published')->exists()) {
            throw new \DomainException('Only a published form can be used for a period.');
        }
    }

    private function assertNoOtherOpen(Period $period): void
    {
        if (Period::where('status', 'open')->where('id', '!=', $period->id)->exists()) {
            throw new \DomainException('Another evaluation period is already open. Close it first.');
        }
    }
}
