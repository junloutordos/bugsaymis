<?php

namespace App\Http\Controllers\ClassRecord;

use App\Http\Controllers\Controller;
use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordCharacterSubmission;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\ClassRecord\ClassRecordMonitorScopeService;
use App\Services\ClassRecord\QuarterApprovalService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only monitoring dashboard for CID Chief and Academic Unit Heads —
 * answers "who has created a class record this SY, and who hasn't yet."
 * Never exposes a write path; every class-record mutation still lives behind
 * class-records.admin or record ownership, unaffected by this controller.
 */
class ClassRecordMonitorController extends Controller
{
    public function __construct(private readonly ClassRecordMonitorScopeService $monitorScope)
    {
    }

    public function index(): Response
    {
        abort_unless($this->monitorScope->canMonitor(Auth::user()), 403);

        $currentSY = SchoolYear::where('is_current', true)->first(['id', 'name']);

        if (! $currentSY) {
            return Inertia::render('ClassRecord/Monitor/Index', [
                'schoolYear' => null,
                'stats' => $this->emptyStats(),
                'rows' => [],
                'isCidChief' => $this->monitorScope->isCidChiefOrAdmin(Auth::user()),
                'remindersLastRun' => Cache::get('class-records.reminders.last-run'),
            ]);
        }

        $facultyIds = $this->monitorScope->facultyIdsInScope(Auth::user());

        $assignments = LoadAssignment::with([
            'subject:id,name,subject_type,grade_level',
            'section:id,levelid,sectionname',
            'faculty:id,name',
        ])
            ->where('school_year_id', $currentSY->id)
            ->where('assignment_type', 'teaching')
            ->whereNotNull('subject_id')
            ->when($facultyIds !== null, fn ($q) => $q->whereIn('user_id', $facultyIds))
            ->get()
            // Same subject+section can be assigned across both terms of one SY —
            // collapse to the single card a monitor should see per pairing.
            ->unique(fn ($la) => "{$la->user_id}_{$la->subject_id}_{$la->section_id}");

        // A shared PEHM record lives under its creator's teacher_id; each co-teacher
        // (class_record_teachers) owns their own subject on it, so it is filed under
        // every teacher+subject+section pairing it covers.
        $records = ClassRecord::with('coTeachers:id,class_record_id,user_id,subject_id')
            ->where('school_year_id', $currentSY->id)
            ->where('status', '<>', 'archived')
            ->whereNotNull('subject_id')
            ->when($facultyIds !== null, fn ($q) => $q->where(fn ($w) => $w
                ->whereIn('teacher_id', $facultyIds)
                ->orWhereHas('coTeachers', fn ($c) => $c->whereIn('user_id', $facultyIds))))
            ->get(['id', 'teacher_id', 'subject_id', 'section_id', 'status', 'checked_at', 'category_label']);

        $recordsByPair = collect();
        foreach ($records as $r) {
            $keys = $r->coTeachers
                ->toBase()
                ->map(fn ($c) => "{$c->user_id}_{$c->subject_id}_{$r->section_id}")
                ->push("{$r->teacher_id}_{$r->subject_id}_{$r->section_id}")
                ->unique();
            foreach ($keys as $key) {
                $recordsByPair[$key] = ($recordsByPair[$key] ?? collect())->push($r);
            }
        }

        $approvals = app(QuarterApprovalService::class);
        $states = $approvals->stateMap($records);
        $openByRecord = ClassRecordQuarterApproval::open()
            ->whereIn('class_record_id', $records->pluck('id'))->get()->groupBy('class_record_id');
        // Display precedence when one pairing has several category records: the most advanced state wins.
        $stateRank = ['draft' => 0, 'returned' => 1, 'reopened' => 1, 'unlock_pending' => 2, 'awaiting_auh' => 3,
            'awaiting_acidaa' => 4, 'awaiting_cid' => 5, 'approved' => 6];

        // CIM 4.6 Character Rating completion per teacher x record x quarter (SWR-2026-0006).
        $quarterRows = ClassRecordQuarter::whereIn('class_record_id', $records->pluck('id'))->get(['id', 'class_record_id', 'quarter']);
        $quarterIds = $quarterRows->mapWithKeys(fn ($q) => ["{$q->class_record_id}:{$q->quarter}" => $q->id]);
        $charSubs = ClassRecordCharacterSubmission::whereIn('class_record_quarter_id', $quarterRows->pluck('id'))->get()
            ->mapWithKeys(fn ($s) => ["{$s->class_record_quarter_id}:{$s->rater_id}" => $s->status]);

        $rows = $assignments->map(function (LoadAssignment $la) use ($recordsByPair, $states, $openByRecord, $stateRank, $approvals, $quarterIds, $charSubs) {
            $key = "{$la->user_id}_{$la->subject_id}_{$la->section_id}";
            $records = $recordsByPair->get($key, collect());
            // A subject can be split into multiple category-labeled records
            // (e.g. STEM Research "Ongoing"/"Completed") — report the most
            // advanced status among them for this one summary row.
            $rank = ['draft' => 0, 'submitted' => 1, 'checked' => 2];
            $best = $records->sortByDesc(fn ($r) => $rank[$r->status] ?? -1)->first();

            $grade = (int) ($la->subject?->grade_level ?? 0);
            $sectionLabel = $la->section?->sectionname
                ?? ($grade === 0 ? 'Grades 11–12 — Cross-section' : "Grade {$grade} — Cross-section");

            $quarters = [];
            foreach ([1, 2, 3, 4] as $q) {
                $quarters[$q] = $records->map(fn ($r) => $states[$r->id][$q] ?? 'draft')
                    ->sortByDesc(fn ($st) => $stateRank[$st] ?? 0)->first() ?? 'draft';
            }
            $open = $records->flatMap(fn ($r) => $openByRecord->get($r->id, collect()));
            $character = [];
            foreach ([1, 2, 3, 4] as $q) {
                $st = $records->map(function ($r) use ($quarterIds, $charSubs, $la, $q) {
                    $qid = $quarterIds["{$r->id}:{$q}"] ?? null;

                    return $qid ? ($charSubs["{$qid}:{$la->user_id}"] ?? 'none') : 'none';
                });
                $character[$q] = $st->isEmpty() || $st->every(fn ($v) => $v === 'none') ? 'none'
                    : ($st->every(fn ($v) => $v === 'complete') ? 'complete' : 'in_progress');
            }

            return [
                'teacher_id' => $la->user_id,
                'teacher_name' => $la->faculty?->name,
                'subject_name' => $la->subject?->name,
                'section_label' => $sectionLabel,
                'status' => $best?->status ?? 'not_created',
                'class_record_id' => $best?->id,
                'record_count' => $records->count(),
                'quarters' => $quarters,
                'character' => $character,
                'overdue' => $open->contains(fn ($a) => $approvals->isOverdue($a)),
                'stranded' => $open->contains(fn ($a) => $approvals->isStranded($a)),
            ];
        })->values();

        $stats = [
            'total_assignments' => $rows->count(),
            'created' => $rows->where('status', '!=', 'not_created')->count(),
            'missing' => $rows->where('status', 'not_created')->count(),
            'draft' => $rows->where('status', 'draft')->count(),
            'submitted' => $rows->where('status', 'submitted')->count(),
            'checked' => $rows->where('status', 'checked')->count(),
        ];

        return Inertia::render('ClassRecord/Monitor/Index', [
            'schoolYear' => ['id' => $currentSY->id, 'name' => $currentSY->name],
            'stats' => $stats,
            'rows' => $rows,
            'isCidChief' => $this->monitorScope->isCidChiefOrAdmin(Auth::user()),
            'remindersLastRun' => Cache::get('class-records.reminders.last-run'),
        ]);
    }

    private function emptyStats(): array
    {
        return [
            'total_assignments' => 0,
            'created' => 0,
            'missing' => 0,
            'draft' => 0,
            'submitted' => 0,
            'checked' => 0,
        ];
    }
}
