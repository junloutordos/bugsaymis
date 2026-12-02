<?php

namespace App\Services\SCM;

use App\Jobs\NotifyScmGradesReleasedJob;
use App\Models\SCM\ScmFormIntervention;
use App\Models\SCM\ScmPacket;
use App\Services\AuditLogger;
use App\Services\SCM\Documents\AcademicDocuments;
use App\Services\SCM\Documents\AttendanceDocuments;
use App\Services\SCM\Documents\BehaviorDocuments;
use Illuminate\Support\Facades\DB;

class ScmPacketService
{
    public function __construct(
        private ScmDataCollector $collector,
        private AttendanceDocuments $attendance,
        private AcademicDocuments $academic,
        private BehaviorDocuments $behavior,
        private ScmSignatoryResolver $signatories,
        private ScmCharacterRatingSource $characterSource,
    ) {
    }

    public function generate(int $sectionId, int $schoolYearId, int $quarter): ScmPacket
    {
        return ScmPacket::firstOrCreate(
            ['section_id' => $sectionId, 'school_year_id' => $schoolYearId, 'quarter' => $quarter],
            ['status' => 'draft'],
        );
    }

    public function viewModel(ScmPacket $packet): array
    {
        if ($packet->isFrozen() && is_array($packet->snapshot)) {
            return $packet->snapshot;
        }

        return $this->buildLive($packet);
    }

    public function buildLive(ScmPacket $packet): array
    {
        $data = $this->collector->collect($packet);
        $rules = ScmRules::forSchoolYear($packet->school_year_id);
        $rosterIds = array_column($data['students'], 'id');

        $narratives = [];
        foreach ($packet->narratives()->whereIn('student_id', $rosterIds)->get() as $n) {
            $narratives["{$n->student_id}|{$n->kind}|{$n->subject_key}"] = $n->fields;
        }

        $interventions = [];
        foreach (ScmFormIntervention::where('packet_id', $packet->id)->whereIn('student_id', $rosterIds)->orderBy('sort')->orderBy('id')->get() as $i) {
            $interventions["{$i->student_id}|{$i->subject_key}"][] = [
                'date' => $i->intervention_date?->toDateString(), 'intervention' => $i->intervention, 'remarks' => (string) $i->remarks,
            ];
        }

        $ratings = [];
        foreach ($packet->characterRatings()->whereIn('student_id', $rosterIds)->get() as $r) {
            $ratings[$r->student_id][$r->trait] ??= array_fill(0, 7, null);
            $ratings[$r->student_id][$r->trait][$r->indicator - 1] = $r->rating;
        }

        $teacherRatings = $this->characterSource->forSection($packet->section_id, $packet->school_year_id, $packet->quarter, array_map('intval', $rosterIds));

        $signatories = $this->signatories->resolve($packet->section_id, $packet->school_year_id);
        $acidaa = collect($signatories)->firstWhere('role_key', 'acid_aa');
        $fallbackHead = $acidaa && $acidaa['name'] !== '' ? ['name' => $acidaa['name'], 'title' => $acidaa['title']] : null;

        $documents = [
            'class_profile' => $this->attendance->classProfile($data, $rules),
            'attendance_graph' => $this->attendance->attendanceGraph($data),
            'attendance_infraction' => $this->attendance->attendanceInfraction($data),
            'attendance_summary' => $this->attendance->attendanceSummary($data),
            'unexcused_summary' => $this->attendance->unexcusedSummary($data, $rules),
            'grading_sheet' => $this->academic->gradingSheet($data),
            'directors_list' => $this->academic->directorsList($data, $rules),
            'low_grade_summary' => $this->academic->lowGradeSummary($data, $rules),
            'low_grade_report' => $this->academic->lowGradeReport($data, $rules, $narratives),
            'smct_gwa_summary' => $this->academic->smctGwaSummary($data, $rules, $narratives),
            'anecdotal_report' => $this->behavior->anecdotalReport($data, $rules, $narratives),
            'academic_behavior_summary' => $this->behavior->academicBehaviorSummary($data),
            // Not in ScmDocuments::ORDER: it has its own PDF layout (the CID form) and is reached through the forms route.
            'academic_performance_form' => $this->academic->academicPerformanceForms($data, $rules, $narratives, $interventions, $fallbackHead),
            'character_rating' => $this->behavior->characterRating($data, $ratings, $teacherRatings, (int) $rules->get('character_min_raters')),
        ];

        // Cell-level Character Rating overrides (teacher cells the adviser changed or filled) join the Adjustments list.
        $adjustments = $data['adjustments'];
        $adjustments['character_cells'] = [];
        $adjustments['character_traits'] = [];
        foreach (array_merge($documents['character_rating']['males'], $documents['character_rating']['females']) as $row) {
            foreach ($row['cell_adjustments'] as $a) {
                $adjustments['character_cells'][] = $a + ['student_id' => $row['student_id'], 'name' => $row['name']];
            }
            foreach ($row['trait_adjustments'] as $a) {
                $adjustments['character_traits'][] = $a + ['student_id' => $row['student_id'], 'name' => $row['name']];
            }
        }

        return [
            'meta' => $data['meta'] + ['rules' => $rules->all()],
            'roster' => array_map(fn ($s) => ['id' => $s['id'], 'name' => $s['name'], 'sex' => $s['sex'], 'scholar' => $s['scholar']], $data['students']),
            'documents' => $documents,
            'signatories' => $signatories,
            'narratives' => $narratives,
            'ratings' => $ratings,
            'adjustments' => $adjustments,
            'context' => collect($data['students'])->mapWithKeys(fn ($s) => [$s['id'] => $s['context'] + ['guidance' => $s['guidance']]])->all(),
        ];
    }

    public function submit(ScmPacket $p, int $userId): ScmPacket
    {
        abort_unless($p->status === 'draft', 422, 'Only a draft packet can be submitted.');
        $snapshot = $this->buildLive($p);

        return $this->move($p, 'submit', 'submitted', [
            'snapshot' => $snapshot, 'snapshot_at' => now(), 'submitted_by' => $userId, 'submitted_at' => now(),
            'teacher_roster' => $this->collector->gradeTeachers($p),
        ], $userId);
    }

    public function check(ScmPacket $p, int $userId): ScmPacket
    {
        abort_unless($p->status === 'submitted', 422, 'Only a submitted packet can be checked.');

        return $this->move($p, 'check', 'checked', ['checked_by' => $userId, 'checked_at' => now()], $userId);
    }

    public function lock(ScmPacket $p, int $userId): ScmPacket
    {
        abort_unless($p->status === 'checked', 422, 'Only a checked packet can be locked.');

        $submitter = $p->submitted_by;
        $locked = $this->move($p, 'lock', 'locked', ['locked_by' => $userId, 'locked_at' => now()], $userId);
        $this->emailSubmitter($submitter, $locked, 'approved');

        return $locked;
    }

    /** Make a locked packet's grades visible to its students; the notification job fans out push + email. */
    public function release(ScmPacket $p, int $userId): ScmPacket
    {
        abort_unless($p->status === 'locked', 422, 'Only a locked (fully approved) packet can be released to students.');
        abort_if($p->isReleased(), 422, 'This packet is already released.');

        $p = $this->move($p, 'release', 'locked', ['released_at' => now(), 'released_by' => $userId], $userId);
        NotifyScmGradesReleasedJob::dispatch($p->id)->afterCommit();

        return $p;
    }

    public function retract(ScmPacket $p, int $userId, string $reason): ScmPacket
    {
        abort_unless($p->isReleased(), 422, 'This packet is not released.');

        return $this->move($p, 'retract', 'locked', ['released_at' => null, 'released_by' => null, 'release_notified_at' => null], $userId, $reason);
    }

    public function unlock(ScmPacket $p, int $userId, string $reason): ScmPacket
    {
        abort_unless($p->status === 'locked', 422, 'Only a locked packet can be unlocked.');

        return $this->move($p, 'unlock', 'draft', $this->clearedStamps($p), $userId, $reason);
    }

    public function returnToDraft(ScmPacket $p, int $userId, string $reason): ScmPacket
    {
        abort_unless(in_array($p->status, ['submitted', 'checked'], true), 422, 'Only a submitted or checked packet can be returned.');

        $submitter = $p->submitted_by; // read before the stamps are cleared
        $returned = $this->move($p, 'return', 'draft', $this->clearedStamps($p), $userId, $reason);
        $this->emailSubmitter($submitter, $returned, 'returned', $reason);

        return $returned;
    }

    private function emailSubmitter(?int $submitterId, ScmPacket $p, string $outcome, ?string $reason = null): void
    {
        \App\Services\Approvals\ApprovalDecisionNotifier::send(
            $submitterId ? \App\Models\User::find($submitterId) : null,
            'SCM Packet', "SCM-{$p->id}", $outcome, ['Quarter' => 'Q'.$p->quarter], $reason, route('scm.packets.show', $p),
        );
    }

    /** Back to draft: every timestamp is cleared and a new signing round starts (earlier signatures stay as history). */
    private function clearedStamps(ScmPacket $p): array
    {
        return [
            'sign_cycle' => (int) $p->sign_cycle + 1, 'teacher_roster' => null,
            'snapshot' => null, 'snapshot_at' => null, 'submitted_by' => null, 'submitted_at' => null,
            'checked_by' => null, 'checked_at' => null, 'locked_by' => null, 'locked_at' => null,
            'released_at' => null, 'released_by' => null, 'release_notified_at' => null,
        ];
    }

    private function move(ScmPacket $p, string $action, string $to, array $stamps, int $userId, ?string $reason = null): ScmPacket
    {
        DB::transaction(function () use ($p, $action, $to, $stamps, $userId, $reason) {
            $from = $p->status;
            $p->update($stamps + ['status' => $to]);
            AuditLogger::log([
                'user_id' => $userId, 'action' => "scm.packet.{$action}",
                'auditable_type' => ScmPacket::class, 'auditable_id' => $p->id,
                'new_values' => array_filter(['from' => $from, 'to' => $to, 'reason' => $reason]),
            ]);
        });

        return $p->fresh();
    }
}
