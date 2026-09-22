<?php

namespace App\Services\Rewards;

use App\Models\PraiseAwardType;
use App\Models\PraiseNomination;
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

    private function log(PraiseNomination $nomination, User $actor, string $action, ?string $notes, string $statusSnapshot): void
    {
        RecognitionLog::create([
            'nomination_id' => $nomination->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'notes' => $notes,
            'status_snapshot' => $statusSnapshot,
        ]);
    }
}
