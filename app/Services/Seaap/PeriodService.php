<?php

namespace App\Services\Seaap;

use App\Models\ALP\AlpMembership;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\Seaap\Period;
use App\Models\Seaap\Task;
use App\Models\User;
use App\Services\StudentClearance\StudentClearanceService;
use Illuminate\Support\Facades\DB;

class PeriodService
{
    public function __construct(private StudentClearanceService $clearances) {}

    public function create(array $data): Period
    {
        $term = AcademicTerm::findOrFail($data['academic_term_id']);
        if (Period::where('academic_term_id', $term->id)->exists()) {
            throw new \DomainException('There is already an evaluation for that semester.');
        }

        return Period::create([
            'school_year_id' => $term->school_year_id,
            'academic_term_id' => $term->id,
            'instrument_version' => config('seaap.instrument_version'),
            'name' => $data['name'],
            'opens_on' => $data['opens_on'] ?? null,
            'closes_on' => $data['closes_on'] ?? null,
            'campus_only' => $data['campus_only'] ?? true,
            'status' => 'draft',
        ]);
    }

    public function open(Period $period, User $by): Period
    {
        if ($period->status !== 'draft') {
            throw new \DomainException('Only a draft evaluation can be opened.');
        }
        $this->assertNoOtherOpen($period);

        return DB::transaction(function () use ($period, $by) {
            $this->generate($period);
            $period->update(['status' => 'open', 'opened_at' => now(), 'opened_by' => $by->id]);
            $this->clearances->refreshClubEvaluationHold($period->school_year_id);

            return $period;
        });
    }

    /** @return array{created:int, removed:int, updated:int} */
    public function sync(Period $period): array
    {
        if ($period->status !== 'open') {
            throw new \DomainException('Only an open evaluation can be updated from the club rosters.');
        }

        return DB::transaction(function () use ($period) {
            $result = $this->generate($period);
            $this->clearances->refreshClubEvaluationHold($period->school_year_id);

            return $result;
        });
    }

    public function close(Period $period, User $by): Period
    {
        if ($period->status !== 'open') {
            throw new \DomainException('Only an open evaluation can be closed.');
        }
        $period->update(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $by->id]);

        return $period;
    }

    public function reopen(Period $period, User $by): Period
    {
        if ($period->status !== 'closed') {
            throw new \DomainException('Only a closed evaluation can be reopened.');
        }
        if ($period->releases()->exists()) {
            throw new \DomainException('Withdraw the released results before reopening, so advisers’ figures cannot change under them.');
        }
        $this->assertNoOtherOpen($period);
        $period->update(['status' => 'open', 'closed_at' => null, 'closed_by' => null]);

        return $period;
    }

    /** One task per current member of a club that has an adviser; submitted tasks are never touched. */
    private function generate(Period $period): array
    {
        $wanted = AlpMembership::query()
            ->join('alp_program_cycles as c', 'c.id', '=', 'alp_memberships.alp_program_cycle_id')
            ->where('alp_memberships.school_year_id', $period->school_year_id)
            ->whereIn('alp_memberships.status', ['active', 'completed'])
            ->whereNotNull('c.adviser_id')
            ->get(['alp_memberships.student_id', 'c.id as cycle_id', 'c.adviser_id'])
            ->keyBy('student_id');
        $existing = Task::where('period_id', $period->id)->get()->keyBy('student_id');
        $result = ['created' => 0, 'removed' => 0, 'updated' => 0];

        foreach ($wanted as $studentId => $row) {
            $task = $existing->get($studentId);
            if (! $task) {
                Task::create(['period_id' => $period->id, 'student_id' => $studentId, 'alp_program_cycle_id' => $row->cycle_id, 'adviser_id' => $row->adviser_id]);
                $result['created']++;
            } elseif ($task->status !== 'submitted'
                && ((int) $task->alp_program_cycle_id !== (int) $row->cycle_id || (int) $task->adviser_id !== (int) $row->adviser_id)) {
                // Answers begun about one adviser must not be submitted against another.
                $task->update(['alp_program_cycle_id' => $row->cycle_id, 'adviser_id' => $row->adviser_id, 'status' => 'pending', 'draft' => null]);
                $result['updated']++;
            }
        }

        $gone = $existing->reject(fn (Task $t) => $wanted->has($t->student_id) || $t->status === 'submitted');
        Task::whereIn('id', $gone->pluck('id'))->delete();
        $result['removed'] = $gone->count();

        return $result;
    }

    private function assertNoOtherOpen(Period $period): void
    {
        if (Period::where('status', 'open')->where('id', '!=', $period->id)->exists()) {
            throw new \DomainException('Another ALP adviser evaluation is already open. Close it first.');
        }
    }
}
