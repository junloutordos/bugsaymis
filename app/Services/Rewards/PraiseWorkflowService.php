<?php

namespace App\Services\Rewards;

use App\Models\PraiseAppeal;
use App\Models\PraiseAwardType;
use App\Models\PraiseCriterionScore;
use App\Models\PraiseNomination;
use App\Models\PraiseSurveyRoster;
use App\Models\PraiseSystemForward;
use App\Models\RecognitionLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PraiseWorkflowService
{
    private const MAX_DOCUMENT_BYTES = 5 * 1024 * 1024;

    private const ALLOWED_DOCUMENT_MIMES = [
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function __construct(
        private PraiseQualificationService $qualifications,
        private PraiseScoringService $scoring,
    ) {
    }

    public function submit(array $data, User $nominator): PraiseNomination
    {
        $awardType = PraiseAwardType::findOrFail($data['award_type_id']);
        $nominee = isset($data['nominee_id']) ? User::findOrFail($data['nominee_id']) : null;
        $check = $nominee ? $this->qualifications->evaluate($nominee, $awardType) : [];

        return DB::transaction(function () use ($data, $nominator, $awardType, $nominee, $check) {
            $paths = $this->storeDocuments($data['supporting_documents'] ?? []);

            $nomination = PraiseNomination::create([
                'award_type_id' => $awardType->id,
                'level' => $awardType->level,
                'nominee_id' => $nominee?->id,
                'nominated_by' => $nominator->id,
                'team_members' => $data['team_members'] ?? null,
                'narrative_fields' => $data['narrative_fields'] ?? [],
                'supporting_documents' => $paths ?: null,
                'qualification_snapshot' => array_merge($check, [
                    'clearance_attested' => (bool) ($data['clearance_attested'] ?? false),
                    'cash_advance_attested' => (bool) ($data['cash_advance_attested'] ?? false),
                ]),
                'extra_fields' => $data['extra_fields'] ?? null,
                'status' => PraiseNomination::STATUS_SUBMITTED,
                'period' => $data['period'] ?? null,
            ]);

            $this->log($nomination, $nominator, 'submitted', null, PraiseNomination::STATUS_SUBMITTED);

            return $nomination;
        });
    }

    public function screen(PraiseNomination $nomination, string $decision, ?string $remarks, User $actor): PraiseNomination
    {
        if ($nomination->status !== PraiseNomination::STATUS_SUBMITTED) {
            throw ValidationException::withMessages(['status' => 'Only submitted nominations can be screened.']);
        }

        return DB::transaction(function () use ($nomination, $decision, $remarks, $actor) {
            if ($decision === 'fail') {
                $nomination->update(['status' => PraiseNomination::STATUS_SCREENED_FAIL, 'remarks' => $remarks]);
                $this->log($nomination, $actor, 'screened_fail', $remarks, PraiseNomination::STATUS_SCREENED_FAIL);

                return $nomination;
            }

            if ($nomination->awardType->isClassification()) {
                $tier = $this->scoring->classify($nomination->awardType, $nomination->extra_fields ?? []);
                $snapshot = array_merge($nomination->qualification_snapshot ?? [], [
                    'classification_tier' => $tier['tier'] ?? null,
                    'classification_value' => $tier['value'] ?? null,
                ]);
                $nomination->update(['status' => PraiseNomination::STATUS_EVALUATED, 'remarks' => $remarks, 'qualification_snapshot' => $snapshot]);
                $this->log($nomination, $actor, 'screened_pass_classified', $remarks, PraiseNomination::STATUS_EVALUATED);

                return $nomination;
            }

            if ($nomination->awardType->isEligibilityOnly()) {
                $nomination->update(['status' => PraiseNomination::STATUS_EVALUATED, 'remarks' => $remarks]);
                $this->log($nomination, $actor, 'screened_pass_evaluation_waived', $remarks, PraiseNomination::STATUS_EVALUATED);

                return $nomination;
            }

            $nomination->update(['status' => PraiseNomination::STATUS_SCREENED_PASS, 'remarks' => $remarks]);
            $this->log($nomination, $actor, 'screened_pass', $remarks, PraiseNomination::STATUS_SCREENED_PASS);

            return $nomination;
        });
    }

    public function recordEvaluation(PraiseNomination $nomination, array $criterionScores, User $rater): PraiseNomination
    {
        if (! in_array($nomination->status, [PraiseNomination::STATUS_SCREENED_PASS, PraiseNomination::STATUS_UNDER_EVALUATION], true)) {
            throw ValidationException::withMessages(['status' => 'This nomination is not open for evaluation.']);
        }

        $awardType = $nomination->awardType;

        if ($awardType->hasRaterComposition()) {
            $specialistRoles = array_keys($awardType->rater_composition);
            $hasMatchingSeat = count($specialistRoles) === 1
                ? $rater->isPraiseSpecialistFor($awardType->id)
                : collect($specialistRoles)->contains(fn ($role) => $rater->isPraiseSpecialistFor($awardType->id, $role));

            if (! $hasMatchingSeat) {
                throw ValidationException::withMessages(['rater' => 'Only a specialist committee seat for this award type may score this nomination.']);
            }
        } elseif (! $rater->isPraiseCommitteeMember($nomination->level)) {
            throw ValidationException::withMessages(['rater' => 'Only active PRAISE Committee members may score nominations.']);
        }

        return DB::transaction(function () use ($nomination, $criterionScores, $rater) {
            foreach ($criterionScores as $row) {
                PraiseCriterionScore::updateOrCreate(
                    [
                        'nomination_id' => $nomination->id,
                        'criterion_id' => $row['criterion_id'],
                        'rater_id' => $rater->id,
                    ],
                    [
                        'score' => $row['score'],
                        'remarks' => $row['remarks'] ?? null,
                        'rater_source' => $row['rater_source'] ?? null,
                    ]
                );
            }

            if ($nomination->status === PraiseNomination::STATUS_SCREENED_PASS) {
                $nomination->update(['status' => PraiseNomination::STATUS_UNDER_EVALUATION]);
            }

            $nomination->refresh();
            if (! $this->maybeAdvanceToEvaluated($nomination, $rater)) {
                $this->log($nomination, $rater, 'evaluation_submitted', 'Evaluation recorded; not yet complete', $nomination->status);
            }

            return $nomination->fresh();
        });
    }

    private function maybeAdvanceToEvaluated(PraiseNomination $nomination, ?User $actor): bool
    {
        if (! in_array($nomination->status, [PraiseNomination::STATUS_SCREENED_PASS, PraiseNomination::STATUS_UNDER_EVALUATION], true)) {
            return false;
        }

        $awardType = $nomination->awardType;
        $manualEntryReady = $this->scoring->manualEntryCriteriaComplete($nomination);

        $quorumMet = $awardType->hasRaterComposition()
            ? $this->scoring->ratersMeetingComposition($nomination)['met']
            : $this->scoring->distinctRatersWhoScoredAllCriteria($nomination) >= $awardType->min_evaluators;

        if ($quorumMet && $manualEntryReady) {
            $nomination->update(['status' => PraiseNomination::STATUS_EVALUATED]);
            $this->log($nomination, $actor, 'evaluated', 'Quorum and required manual entries complete', PraiseNomination::STATUS_EVALUATED);

            return true;
        }

        return false;
    }

    public function recordSurveyResponse(PraiseSurveyRoster $roster, array $itemScores, ?string $remarks = null): PraiseCriterionScore
    {
        $nomination = $roster->nomination;

        if (! in_array($nomination->status, [PraiseNomination::STATUS_SCREENED_PASS, PraiseNomination::STATUS_UNDER_EVALUATION], true)) {
            throw ValidationException::withMessages(['status' => 'This nomination is not open for evaluation.']);
        }

        return DB::transaction(function () use ($roster, $itemScores, $remarks) {
            $score = PraiseCriterionScore::updateOrCreate(
                [
                    'nomination_id' => $roster->nomination_id,
                    'criterion_id' => $roster->criterion_id,
                    'rater_id' => $roster->respondent_type === 'user' ? $roster->user_id : null,
                    'rater_student_id' => $roster->respondent_type === 'student' ? $roster->student_id : null,
                ],
                [
                    'item_scores' => $itemScores,
                    'score' => $this->normalizeLikertAverage($itemScores),
                    'rater_source' => $roster->rater_source,
                    'remarks' => $remarks,
                ]
            );

            $nomination = $roster->nomination()->first();
            $actor = $roster->respondent_type === 'user' ? $roster->user()->first() : null;
            $this->maybeAdvanceToEvaluated($nomination, $actor);

            return $score;
        });
    }

    public function normalizeLikertAverage(array $itemScores): float
    {
        if (empty($itemScores)) {
            return 0.0;
        }

        $avg = array_sum($itemScores) / count($itemScores);

        return round((($avg - 1) / 4) * 100, 2);
    }

    public function decide(PraiseNomination $nomination, string $decision, ?string $remarks, User $chair): PraiseNomination
    {
        if ($nomination->status !== PraiseNomination::STATUS_EVALUATED) {
            throw ValidationException::withMessages(['status' => 'Only evaluated nominations can be decided.']);
        }

        if (! $chair->isPraiseCommitteeChair($nomination->level)) {
            throw ValidationException::withMessages(['chair' => 'Only the PRAISE Committee chairperson may record a decision.']);
        }

        $newStatus = $decision === 'approved' ? PraiseNomination::STATUS_APPROVED : PraiseNomination::STATUS_REJECTED;

        return DB::transaction(function () use ($nomination, $newStatus, $decision, $remarks, $chair) {
            $nomination->update(['status' => $newStatus, 'remarks' => $remarks]);
            $this->log($nomination, $chair, $decision, $remarks, $newStatus);

            return $nomination;
        });
    }

    public function forwardToSystem(PraiseNomination $nomination, User $forwarder): PraiseSystemForward
    {
        if ($nomination->level !== 'campus' || $nomination->status !== PraiseNomination::STATUS_APPROVED) {
            throw ValidationException::withMessages(['status' => 'Only an approved campus-level nomination can be forwarded to the System level.']);
        }

        if (PraiseSystemForward::where('nomination_id', $nomination->id)->exists()) {
            throw ValidationException::withMessages(['nomination' => 'This nomination has already been forwarded.']);
        }

        if (! $forwarder->isPraiseCommitteeChair('campus') && ! $forwarder->isPraiseCommitteeSecretariat('campus')) {
            throw ValidationException::withMessages(['forwarder' => 'Only the PRAISE Committee chairperson or secretariat may forward a nomination.']);
        }

        return DB::transaction(function () use ($nomination, $forwarder) {
            $forward = PraiseSystemForward::create([
                'nomination_id' => $nomination->id,
                'forwarded_by' => $forwarder->id,
                'forwarded_at' => now(),
                'status' => 'submitted',
            ]);

            $this->log($nomination, $forwarder, 'forwarded_to_system', null, $nomination->status);

            return $forward;
        });
    }

    public function decideSystemForward(PraiseSystemForward $forward, string $decision, ?string $remarks, User $chair): PraiseSystemForward
    {
        if (! in_array($decision, ['approved', 'rejected', 'deferred'], true)) {
            throw ValidationException::withMessages(['decision' => 'Invalid decision.']);
        }

        if (! $chair->isPraiseCommitteeChair('system')) {
            throw ValidationException::withMessages(['chair' => 'Only the System-level PRAISE Committee chairperson may decide a forwarded nomination.']);
        }

        return DB::transaction(function () use ($forward, $decision, $remarks, $chair) {
            $forward->update([
                'status' => $decision,
                'decided_by' => $chair->id,
                'decided_at' => now(),
                'remarks' => $remarks,
            ]);

            $this->log($forward->nomination, $chair, "system_{$decision}", $remarks, $forward->nomination->status);

            return $forward->fresh();
        });
    }

    public function fileAppeal(PraiseNomination $nomination, string $scope, string $reason, User $filedBy): PraiseAppeal
    {
        if ($scope === 'campus') {
            if (! in_array($nomination->status, [PraiseNomination::STATUS_SCREENED_FAIL, PraiseNomination::STATUS_REJECTED], true)) {
                throw ValidationException::withMessages(['status' => 'Only a screened-fail or rejected nomination can be appealed at the campus level.']);
            }
        } elseif ($scope === 'system') {
            $forward = PraiseSystemForward::where('nomination_id', $nomination->id)->first();
            if (! $forward || $forward->status !== 'rejected') {
                throw ValidationException::withMessages(['status' => 'Only a System-level-rejected nomination can be appealed at the system level.']);
            }
        } else {
            throw ValidationException::withMessages(['scope' => 'Invalid appeal scope.']);
        }

        if (PraiseAppeal::where('nomination_id', $nomination->id)->where('scope', $scope)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['nomination' => 'An appeal for this decision is already pending.']);
        }

        return DB::transaction(function () use ($nomination, $scope, $reason, $filedBy) {
            $appeal = PraiseAppeal::create([
                'nomination_id' => $nomination->id,
                'scope' => $scope,
                'filed_by' => $filedBy->id,
                'filed_at' => now(),
                'reason' => $reason,
                'status' => 'pending',
            ]);

            $this->log($nomination, $filedBy, "appeal_filed_{$scope}", $reason, $nomination->status);

            return $appeal;
        });
    }

    public function decideAppeal(PraiseAppeal $appeal, string $decision, ?string $remarks, User $chair): PraiseAppeal
    {
        if (! in_array($decision, ['denied', 'granted'], true)) {
            throw ValidationException::withMessages(['decision' => 'Invalid decision.']);
        }

        if (! $chair->isPraiseCommitteeChair($appeal->scope)) {
            throw ValidationException::withMessages(['chair' => 'Only the relevant PRAISE Committee chairperson may decide this appeal.']);
        }

        return DB::transaction(function () use ($appeal, $decision, $remarks, $chair) {
            $appeal->update([
                'status' => $decision,
                'decided_by' => $chair->id,
                'decided_at' => now(),
                'decision_remarks' => $remarks,
            ]);

            $nomination = $appeal->nomination;

            if ($decision === 'granted') {
                if ($appeal->scope === 'campus') {
                    $reopenedStatus = $nomination->status === PraiseNomination::STATUS_SCREENED_FAIL
                        ? PraiseNomination::STATUS_SUBMITTED
                        : PraiseNomination::STATUS_EVALUATED;
                    $nomination->update(['status' => $reopenedStatus]);
                } else {
                    PraiseSystemForward::where('nomination_id', $nomination->id)->update(['status' => 'submitted']);
                }
            }

            $this->log($nomination, $chair, "appeal_{$decision}", $remarks, $nomination->fresh()->status);

            return $appeal->fresh();
        });
    }

    private function storeDocuments(array $dataUris): array
    {
        $paths = [];

        foreach ($dataUris as $dataUri) {
            if (! preg_match('/^data:([^;]+);base64,(.+)$/', $dataUri, $m)) {
                throw ValidationException::withMessages(['supporting_documents' => 'Invalid file format.']);
            }

            $mime = strtolower(trim($m[1]));
            if (! isset(self::ALLOWED_DOCUMENT_MIMES[$mime])) {
                throw ValidationException::withMessages(['supporting_documents' => 'Files must be PDF, Word, JPG, or PNG.']);
            }

            $binary = base64_decode($m[2], true);
            if ($binary === false || strlen($binary) > self::MAX_DOCUMENT_BYTES) {
                throw ValidationException::withMessages(['supporting_documents' => 'Invalid or oversized file.']);
            }

            $path = 'rewards/praise-documents/' . uniqid() . '.' . self::ALLOWED_DOCUMENT_MIMES[$mime];
            Storage::disk('s3')->put($path, $binary);
            $paths[] = $path;
        }

        return $paths;
    }

    private function log(PraiseNomination $nomination, ?User $actor, string $action, ?string $notes, string $statusSnapshot): void
    {
        RecognitionLog::create([
            'nomination_id' => $nomination->id,
            'actor_id' => $actor?->id,
            'action' => $action,
            'notes' => $notes,
            'status_snapshot' => $statusSnapshot,
        ]);
    }
}
