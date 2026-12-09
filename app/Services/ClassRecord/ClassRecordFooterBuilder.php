<?php

namespace App\Services\ClassRecord;

use App\Models\ClassRecord\ClassRecord;
use App\Models\ClassRecord\ClassRecordQuarter;
use App\Models\ClassRecord\ClassRecordQuarterApproval as Approval;
use App\Models\DigitalSignature;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\PersonNameFormatter;
use Illuminate\Support\Carbon;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Footer shown under the grid on every class-record export (PDF/print and
 * Excel): signatories with stage dates, the two template certifications, and
 * the legend + activity list. One builder feeds both writers so they cannot
 * drift apart. Unsigned stages resolve a name from the current holder
 * (teacher / unit head of the teacher's office / CID Chief role) and leave the
 * signature line and dates blank.
 */
class ClassRecordFooterBuilder
{
    public const CERTIFICATIONS = [
        'I certify that the grade breakdown used in this class record is based from the BOT approved Curriculum Guide.',
        'I certify that this class record has been checked to ascertain the correctness of the sequence of names of students, the grade breakdown, and the formula in order to generate the correct grades of students.',
    ];

    public function __construct(
        private readonly DigitalSignatureService $signatures,
        private readonly PersonNameFormatter $names,
        private readonly ClassRecordSignoffService $signoff,
    ) {}

    public function build(ClassRecord $record, ClassRecordQuarter $quarter): array
    {
        $approval = $this->approvalFor($quarter);
        // Record-level sign-off is only the source for a record that never entered the per-quarter flow;
        // once any quarter has an approval, the others print blank rather than an old whole-record signoff.
        $usesQuarterFlow = $approval !== null || Approval::where('class_record_id', $record->id)->exists();
        [$signatories, $hasSignature, $url] = $approval
            ? $this->fromApproval($record, $approval)
            : $this->fromRecord($usesQuarterFlow ? $this->blankSignoff($record) : $record);

        return [
            'signatories' => $signatories,
            'certifications' => self::CERTIFICATIONS,
            'legend' => $this->legend($record, $quarter),
            'verify_url' => $url,
            'qr_svg_base64' => base64_encode(QrCode::format('svg')->size(90)->margin(1)->generate($url)),
            'has_signature' => $hasSignature,
        ];
    }

    /**
     * The quarter's own submission, but only while it still stands: in review, or approved and still
     * locked. A returned/withdrawn submission, or an approved one that was since unlocked for
     * correction, prints as an unsigned template (its signatures are an audit trail, not a signoff).
     * Records backfilled from the old record-level flow keep printing from the record's own columns.
     */
    private function approvalFor(ClassRecordQuarter $quarter): ?Approval
    {
        $a = Approval::where('class_record_id', $quarter->class_record_id)->where('quarter', $quarter->quarter)
            ->where('type', Approval::TYPE_SUBMISSION)->orderByDesc('cycle')->first();

        if (! $a || ! $quarter->is_locked) {
            return null;
        }

        return in_array($a->status, [...Approval::OPEN_STATUSES, Approval::STATUS_APPROVED], true) ? $a : null;
    }

    /** @return array{0: array, 1: bool, 2: string} signatories, has_signature, verify url */
    private function fromApproval(ClassRecord $record, Approval $a): array
    {
        $teacher = $record->teacher_id ? User::find($record->teacher_id) : null;
        $rows = DigitalSignature::where('signable_type', Approval::class)->where('signable_id', $a->id)
            ->with('signer')->orderBy('signed_at')->get();
        $sigs = $rows->keyBy(fn ($s) => $s->metadata['stage'] ?? '');
        $teacherSigs = $rows->filter(fn ($s) => $this->isTeacherStage($s));
        if ($a->legacy_record_signoff) {
            // Stages signed before per-quarter approval live on the record itself; later stages on the approval.
            $legacy = DigitalSignature::where('signable_type', ClassRecord::class)->where('signable_id', $record->id)
                ->with('signer')->orderBy('signed_at')->get();
            $teacherSigs = $legacy->filter(fn ($s) => $this->isTeacherStage($s))->merge($teacherSigs);
            $sigs = $legacy->keyBy(fn ($s) => $s->metadata['stage'] ?? '')
                ->toBase()   // Eloquent collections merge by model key; we need the stage keys
                ->merge($sigs->toBase());
        }
        $teacherSig = $sigs->get(ClassRecordSignoffService::STAGE_TEACHER);
        $auhSig = $a->auh_at ? $sigs->get(ClassRecordSignoffService::STAGE_AUH) : null;
        $acidaaSig = $a->acidaa_at ? $sigs->get(ClassRecordSignoffService::STAGE_ACIDAA) : null;
        $cidSig = $a->cid_at ? $sigs->get(ClassRecordSignoffService::STAGE_CID) : null;
        $approved = $a->status === Approval::STATUS_APPROVED;

        $cidHolder = $a->cidBy ?? $this->signoff->cidChiefFor($record);
        $hasAcidaa = $a->acidaa_user_id !== null || $a->acidaa_at !== null;

        $signatories = [
            $this->preparedRow($record, $teacherSig, $teacher, $teacherSigs, [
                ['Date submitted:', $a->requested_at],
            ]),
            $this->row('auh', 'Checked by:', $this->signoff->auhPosition($record), $auhSig, $a->auhBy ?? $a->auhUser, [
                ['Date received:', $a->requested_at],
                ['Date checked:', $a->auh_at],
            ]),
        ];
        if ($hasAcidaa) {
            $signatories[] = $this->row('acidaa', 'Checked by:', 'Assistant CID Chief for Academic Affairs', $acidaaSig, $a->acidaaBy ?? $a->acidaaUser, [
                ['Date received:', $a->auh_at],
                ['Date checked:', $a->acidaa_at],
            ]);
        }
        $signatories[] = $this->row('cid', 'Checked by:', 'Curriculum and Instruction Division Chief', $cidSig, $cidHolder, [
            ['Date received:', $hasAcidaa ? $a->acidaa_at : $a->auh_at],
            ['Date checked:', $a->cid_at],
        ]);
        if (! $approved) {
            foreach ($signatories as $i => $row) {
                $signatories[$i]['pending'] = $row['key'] !== 'prepared' && ! $row['signed'];
            }
        }

        return [
            $signatories,
            $teacherSig !== null || $auhSig !== null || $acidaaSig !== null || $cidSig !== null,
            tap(route('document.verify.doc', ['type' => 'class-record-quarter', 'id' => $a->id]), fn () => \App\Services\Signature\SignedPdfRegistry::tagDocument('class-record-quarter', $a->id)),
        ];
    }

    private function isTeacherStage(DigitalSignature $s): bool
    {
        return in_array($s->metadata['stage'] ?? '', [ClassRecordSignoffService::STAGE_TEACHER, QuarterApprovalService::STAGE_COSIGN], true);
    }

    /**
     * The "Prepared by" row. On a shared record (PEHM co-teaching) it also carries `teachers`: one block per
     * teacher on the record, primary first, each with their own signature once they have signed. Records with
     * a single teacher leave `teachers` empty and print exactly as before.
     */
    private function preparedRow(ClassRecord $record, ?DigitalSignature $teacherSig, ?User $teacher, $teacherSigs, array $dates): array
    {
        $row = $this->row('prepared', 'Prepared by:', 'Subject Teacher', $teacherSig, $teacher, $dates);
        $row['teachers'] = [];

        $record->loadMissing('coTeachers.subject:id,name');
        if ($record->coTeachers->isEmpty()) {
            return $row;
        }

        $userIds = collect([$record->teacher_id])->merge($record->coTeachers->pluck('user_id'))
            ->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $sigByUser = $teacherSigs->filter(fn ($s) => $s->signer_id)->keyBy(fn ($s) => (int) $s->signer_id);
        // A signer who is not a teacher on the record (an administrator submitting) still prints.
        $userIds = $userIds->merge($sigByUser->keys()->diff($userIds))->values();
        $users = User::whereIn('id', $userIds)->get()->keyBy('id');

        foreach ($userIds as $id) {
            $subjects = $record->coTeachers->where('user_id', $id)->map(fn ($c) => $c->subject?->name)->filter()->unique()->implode(' / ');
            $position = 'Subject Teacher'.($subjects !== '' ? ' — '.$subjects : '');
            $row['teachers'][] = $this->row('teacher', 'Prepared by:', $position, $sigByUser->get($id), $users->get($id), []);
        }

        return $row;
    }

    /** A copy of the record with its record-level sign-off cleared, so fromRecord() prints the blank template. */
    private function blankSignoff(ClassRecord $record): ClassRecord
    {
        $blank = $record->replicate();
        $blank->setAttribute('id', $record->id);
        $blank->exists = true;
        $blank->forceFill([
            'status' => 'draft', 'submitted_at' => null, 'auh_checked_at' => null, 'auh_checked_by_id' => null,
            'acidaa_checked_at' => null, 'acidaa_checked_by_id' => null, 'checked_at' => null, 'checked_by_id' => null,
        ]);

        return $blank;
    }

    /** Record-level signoff (data from before per-quarter approval, or a never-submitted quarter). */
    private function fromRecord(ClassRecord $record): array
    {
        // Always the full teacher row: callers (e.g. the PDF controller) may have eager-loaded a
        // column-restricted `teacher:id,name,position`, which has no office_id or titles.
        $teacher = $record->teacher_id ? User::find($record->teacher_id) : null;
        $recordSigs = DigitalSignature::where('signable_type', ClassRecord::class)
            ->where('signable_id', $record->id)
            ->with('signer')
            ->orderBy('signed_at')
            ->get();
        $sigs = $recordSigs->keyBy(fn ($s) => $s->metadata['stage'] ?? '');

        // A stage's signature only counts while the record still stands at that stage. Signature
        // rows are an append-only audit trail, so after a record is reverted to draft the old
        // ones remain in the table but must not print as if the stage were still signed.
        $teacherSig = $record->submitted_at ? $sigs->get(ClassRecordSignoffService::STAGE_TEACHER) : null;
        $auhSig = $record->auh_checked_at ? $sigs->get(ClassRecordSignoffService::STAGE_AUH) : null;
        $acidaaSig = $record->acidaa_checked_at ? $sigs->get(ClassRecordSignoffService::STAGE_ACIDAA) : null;
        $cidSig = $record->checked_at ? $sigs->get(ClassRecordSignoffService::STAGE_CID) : null;

        $auhHolder = $this->signoff->auhApprover($record);
        $cidHolder = $this->signoff->cidChiefFor($record);

        $signatories = [
            $this->preparedRow($record, $teacherSig, $teacher,
                $record->submitted_at ? $recordSigs->filter(fn ($s) => $this->isTeacherStage($s)) : collect(), [
                ['Date submitted:', $record->submitted_at],
            ]),
            $this->row('auh', 'Checked by:', $this->signoff->auhPosition($record), $auhSig, $auhHolder, [
                ['Date received:', $record->submitted_at],
                ['Date checked:', $record->auh_checked_at],
            ]),
        ];
        $hasAcidaaStage = $this->signoff->needsAcidaaStage($record);
        if ($hasAcidaaStage) {
            $signatories[] = $this->row('acidaa', 'Checked by:', 'Assistant CID Chief for Academic Affairs', $acidaaSig, $this->signoff->acidaaFor($record), [
                ['Date received:', $record->auh_checked_at],
                ['Date checked:', $record->acidaa_checked_at],
            ]);
        }
        $signatories[] = $this->row('cid', 'Checked by:', 'Curriculum and Instruction Division Chief', $cidSig, $cidHolder, [
            ['Date received:', $hasAcidaaStage ? $record->acidaa_checked_at : $record->auh_checked_at],
            ['Date checked:', $record->checked_at],
        ]);

        $url = route('document.verify.doc', ['type' => 'class-record', 'id' => $record->id]);
        \App\Services\Signature\SignedPdfRegistry::tagDocument('class-record', $record->id);


        return [
            $signatories,
            $teacherSig !== null || $auhSig !== null || $acidaaSig !== null || $cidSig !== null,
            $url,
        ];
    }

    private function row(string $key, string $label, string $position, ?DigitalSignature $sig, ?User $fallback, array $dates): array
    {
        $person = $sig?->signer ?? $fallback;
        // Signed by someone covering the teacher (Access Control → Delegations): the signer prints, marked "for <teacher>".
        $forName = $sig?->metadata['on_behalf_of_name'] ?? null;
        if ($forName) {
            $position .= ' — for '.$forName;
        }

        return [
            'key' => $key,
            'label' => $label,
            'name' => $person ? $this->names->formal($person) : '',          // base name already uppercase; titles keep the user's case
            'position' => $position,
            'signed' => $sig !== null,
            'pending' => false,
            'signature_uri' => $sig?->signer ? $this->signatures->getSignatureDataUri($sig->signer) : null,
            'signed_at' => $sig?->signed_at?->timezone('Asia/Manila')->format('F j, Y'),
            'signed_at_raw' => $sig?->signed_at,
            'dates' => array_map(fn ($d) => [
                'label' => $d[0],
                'value' => $d[1] instanceof Carbon ? $d[1]->timezone('Asia/Manila')->format('F j, Y') : '',
            ], $dates),
        ];
    }

    private function legend(ClassRecord $record, ClassRecordQuarter $quarter): array
    {
        $quarter->loadMissing(['assessments.dates', 'gradingOption.categories']);
        $record->loadMissing('gradingOption.categories');
        $option = $quarter->gradingOption ?? $record->gradingOption;

        $abbreviations = [];
        $activities = [];
        foreach ($option?->leafCategories() ?? [] as $category) {
            $assessments = $quarter->assessments
                ->where('grading_category_id', $category->id)
                ->where('is_graded', true)
                ->sortBy(fn ($assessment) => $assessment->chronologicalSortKey())
                ->values();

            $n = $assessments->count();
            $abbreviations[] = [
                'abbr' => $category->code.($n > 1 ? implode(',', range(1, $n)) : ''),
                'meaning' => $category->name,
            ];
            foreach ($assessments as $i => $a) {
                $activities[] = [
                    'label' => $category->code.$a->displayNumber($category->code, $i),
                    'title' => (string) $a->title,
                    'date' => $a->activityDateStrings()->implode(', '),
                ];
            }
        }

        $fixed = [['T', 'Total'], ['%', 'Percent'], ['W%', 'Weighted Percentage']];
        if (! $option?->isComplianceMode()) {
            array_push($fixed, ['TW%', 'Total Weighted Percentage'], ['GE', 'General Equivalent'], ['AE', 'Adjectival Equivalent']);
        }
        foreach ($fixed as [$abbr, $meaning]) {
            $abbreviations[] = ['abbr' => $abbr, 'meaning' => $meaning];
        }

        return ['abbreviations' => $abbreviations, 'activities' => $activities];
    }
}
