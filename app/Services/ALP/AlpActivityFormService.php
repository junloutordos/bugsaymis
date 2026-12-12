<?php

namespace App\Services\ALP;

use App\Models\ALP\AlpActivity;
use App\Models\ALP\AlpProgramCycle;
use App\Models\ALP\AlpReport;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * SWR-2026-0086 / 0087: the Activity Proposal (PSHS-00-F-DSA-01) and the Activity Report (PSHS-00-F-DSA-06).
 * Both are alp_reports rows tied to one activity (period "activity-{id}"), so they ride the existing signing chain,
 * QR verification and signed-PDF registry. Totals are always computed here, never taken from the client.
 */
class AlpActivityFormService
{
    public const PROPOSAL = 'activity_proposal';

    public const REPORT = 'activity_report';

    public const TYPES = [self::PROPOSAL, self::REPORT];

    /** URL segment => report type. */
    public const KINDS = ['proposal' => self::PROPOSAL, 'report' => self::REPORT];

    public const FORMS = [
        self::PROPOSAL => ['code' => 'PSHS-00-F-DSA-01', 'version' => 2, 'revision' => 2, 'date' => '03/05/22', 'title' => 'Activity Proposal'],
        self::REPORT => ['code' => 'PSHS-00-F-DSA-06', 'version' => 2, 'revision' => 0, 'date' => '02/01/20', 'title' => 'Activity Report'],
    ];

    /** EC / CC prefix of the AP and AR numbers. */
    public const CATEGORIES = ['EC' => 'Extra-curricular', 'CC' => 'Co-curricular / Community'];

    /** Activities planned from this date on need an approved proposal before they can be completed (earlier ones are left alone). */
    public const PROPOSAL_REQUIRED_FROM = '2026-12-13';

    public const MAX_PHOTOS = 8;

    public const RICH_LIMIT = 5000;

    public function __construct(private readonly AlpFileService $files, private readonly AlpOfficerResolver $officers) {}

    public static function period(AlpActivity $activity): string
    {
        return 'activity-'.$activity->id;
    }

    public static function typeFor(string $kind): string
    {
        return self::KINDS[$kind] ?? abort(404);
    }

    /** "PSHS-00-F-DSA-01-Ver02-Rev2-03/05/22", as printed in the form's footer. */
    public static function footerCode(AlpReport $report): string
    {
        $form = self::FORMS[$report->report_type];

        return sprintf('%s-Ver%02d-Rev%d-%s', $form['code'], $form['version'], $form['revision'], $form['date']);
    }

    public function find(AlpActivity $activity, string $type): ?AlpReport
    {
        return AlpReport::where('alp_program_cycle_id', $activity->alp_program_cycle_id)
            ->where('report_type', $type)->where('period', self::period($activity))->first();
    }

    public function proposalApproved(AlpActivity $activity): bool
    {
        return $this->find($activity, self::PROPOSAL)?->status === 'approved';
    }

    public function requiresProposal(AlpActivity $activity): bool
    {
        return $activity->created_at !== null && $activity->created_at->gte(Carbon::parse(self::PROPOSAL_REQUIRED_FROM));
    }

    /** The form's content as the editor first shows it: what the activity plan already knows. */
    public function blank(AlpActivity $activity, string $type): array
    {
        $cycle = $activity->cycle;
        $schedule = $this->scheduleText($activity);

        if ($type === self::REPORT) {
            $proposal = $this->find($activity, self::PROPOSAL);

            return [
                'title' => $activity->title,
                'activity_date' => $this->dateText($activity),
                'highlights' => '', 'accomplishments' => '', 'recommendations' => '',
                'photos' => [],
                'proposal_no' => $proposal?->form_no,
            ];
        }

        $risk = (array) $activity->risk_data;
        $hazards = array_values(array_filter((array) ($risk['hazards'] ?? [])));
        $controls = array_values((array) ($risk['controls'] ?? []));
        $budget = (float) $activity->budget_amount;

        return [
            'category' => $activity->activity_type === 'community_service' ? 'CC' : 'EC',
            'title' => $activity->title,
            'rationale' => '', 'description' => '',
            'venue' => (string) $activity->venue,
            'schedule' => $schedule,
            'participants' => [['group' => 'ALP members', ...$this->memberSex($cycle)]],
            'budget' => $budget > 0 ? [['item' => 'Activity budget', 'quantity' => 1, 'pshs' => $budget, 'other' => 0.0, 'remarks' => '']] : [],
            'funds_note' => '',
            'target_accomplishments' => AlpRichText::plain($activity->learning_outcomes),
            'materials' => $activity->resources_needed ? [['item' => AlpRichText::plain($activity->resources_needed), 'purpose' => '']] : [],
            'personnel' => [],
            'risks' => array_map(fn ($hazard, $i) => ['hazard' => (string) $hazard, 'impact' => '', 'mitigation' => (string) ($controls[$i] ?? '')], $hazards, array_keys($hazards)),
        ];
    }

    /** Active members by sex — the starting point of the "Intended participants" table. */
    private function memberSex(AlpProgramCycle $cycle): array
    {
        $students = $cycle->memberships()->where('status', 'active')->with('student:id,sex')->get()->pluck('student');

        return [
            'male' => $students->where('sex', 'Male')->count(),
            'female' => $students->where('sex', 'Female')->count(),
        ];
    }

    private function dateText(AlpActivity $activity): string
    {
        $start = $activity->start_date;
        $end = $activity->end_date;
        if (! $start) {
            return '';
        }
        if (! $end || $end->isSameDay($start)) {
            return $start->format('F j, Y');
        }

        return $start->format('F j').($start->year === $end->year ? '' : ', '.$start->year).' – '.$end->format($start->month === $end->month && $start->year === $end->year ? 'j, Y' : 'F j, Y');
    }

    private function scheduleText(AlpActivity $activity): string
    {
        $time = fn ($t) => $t ? Carbon::parse($t)->format('g:i A') : null;
        $range = collect([$time($activity->start_time), $time($activity->end_time)])->filter()->implode(' – ');

        return trim($this->dateText($activity).($range !== '' ? ', '.$range : ''));
    }

    /**
     * Clean and total the editor's content. Throws a validation error naming the first thing wrong.
     *
     * @return array<string,mixed>
     */
    public function normalize(string $type, array $in, AlpActivity $activity, bool $submitting): array
    {
        $cycle = $activity->cycle;
        $str = fn ($v, int $max = 255) => mb_substr(trim(strip_tags((string) $v)), 0, $max);
        $rich = function ($v, string $field) {
            $clean = AlpRichText::clean($v);
            if (mb_strlen(AlpRichText::plain($clean)) > self::RICH_LIMIT) {
                throw ValidationException::withMessages(["data.{$field}" => 'Keep this section to '.self::RICH_LIMIT.' characters or fewer.']);
            }

            return $clean;
        };
        $int = fn ($v) => max(0, min(100000, (int) $v));
        $money = fn ($v) => round(max(0, min(99999999, (float) $v)), 2);
        $rows = fn ($v, int $max = 40) => array_slice(array_values(array_filter((array) $v, 'is_array')), 0, $max);

        if ($type === self::REPORT) {
            $photos = $this->cleanPhotos($cycle, $in['photos'] ?? []);
            $data = [
                'title' => $str($in['title'] ?? $activity->title),
                'activity_date' => $str($in['activity_date'] ?? $this->dateText($activity)),
                'highlights' => $rich($in['highlights'] ?? '', 'highlights'),
                'accomplishments' => $rich($in['accomplishments'] ?? '', 'accomplishments'),
                'recommendations' => $rich($in['recommendations'] ?? '', 'recommendations'),
                'photos' => $photos,
                'proposal_no' => $this->find($activity, self::PROPOSAL)?->form_no,
            ];
            if ($submitting) {
                $this->requireFilled($data, ['title' => 'the title of the activity', 'activity_date' => 'the date of the activity', 'highlights' => 'the highlights of the activity', 'accomplishments' => 'the specific accomplishments', 'recommendations' => 'the recommendations']);
            }

            return $data;
        }

        $participants = array_map(fn ($r) => ['group' => $str($r['group'] ?? '', 120), 'male' => $int($r['male'] ?? 0), 'female' => $int($r['female'] ?? 0)], $rows($in['participants'] ?? []));
        $participants = array_map(fn ($r) => $r + ['total' => $r['male'] + $r['female']], array_values(array_filter($participants, fn ($r) => $r['group'] !== '' || $r['male'] + $r['female'] > 0)));
        $budget = array_map(fn ($r) => ['item' => $str($r['item'] ?? '', 200), 'quantity' => $int($r['quantity'] ?? 0), 'pshs' => $money($r['pshs'] ?? 0), 'other' => $money($r['other'] ?? 0), 'remarks' => $str($r['remarks'] ?? '', 200)], $rows($in['budget'] ?? []));
        $budget = array_map(fn ($r) => $r + ['total' => round($r['pshs'] + $r['other'], 2)], array_values(array_filter($budget, fn ($r) => $r['item'] !== '' || $r['pshs'] + $r['other'] > 0)));
        $pshs = round(array_sum(array_column($budget, 'pshs')), 2);
        $other = round(array_sum(array_column($budget, 'other')), 2);

        $category = $in['category'] ?? 'EC';
        if (! isset(self::CATEGORIES[$category])) {
            throw ValidationException::withMessages(['data.category' => 'Choose EC or CC.']);
        }

        $data = [
            'category' => $category,
            'title' => $str($in['title'] ?? $activity->title),
            'rationale' => $rich($in['rationale'] ?? '', 'rationale'),
            'description' => $rich($in['description'] ?? '', 'description'),
            'venue' => $str($in['venue'] ?? ''),
            'schedule' => $str($in['schedule'] ?? '', 255),
            'participants' => $participants,
            'participant_totals' => ['male' => array_sum(array_column($participants, 'male')), 'female' => array_sum(array_column($participants, 'female')), 'total' => array_sum(array_column($participants, 'total'))],
            'budget' => $budget,
            'budget_totals' => ['pshs' => $pshs, 'other' => $other, 'total' => round($pshs + $other, 2)],
            'funds_required' => ($pshs + $other) > 0,
            'funds_note' => $str($in['funds_note'] ?? '', 500),
            'target_accomplishments' => $rich($in['target_accomplishments'] ?? '', 'target_accomplishments'),
            'materials' => array_values(array_filter(array_map(fn ($r) => ['item' => $str($r['item'] ?? '', 200), 'purpose' => $str($r['purpose'] ?? '', 200)], $rows($in['materials'] ?? [])), fn ($r) => $r['item'] !== '')),
            'personnel' => array_values(array_filter(array_map(fn ($r) => ['name' => $str($r['name'] ?? '', 200), 'involvement' => $str($r['involvement'] ?? '', 200)], $rows($in['personnel'] ?? [])), fn ($r) => $r['name'] !== '')),
            'risks' => array_values(array_filter(array_map(fn ($r) => ['hazard' => $str($r['hazard'] ?? '', 300), 'impact' => $str($r['impact'] ?? '', 300), 'mitigation' => $str($r['mitigation'] ?? '', 500)], $rows($in['risks'] ?? [])), fn ($r) => $r['hazard'] !== '')),
        ];

        if ($submitting) {
            $this->requireFilled($data, [
                'title' => 'the title of the activity', 'rationale' => 'the rationale', 'description' => 'the brief description', 'venue' => 'the venue',
                'schedule' => 'the duration and schedule', 'participants' => 'the intended participants', 'target_accomplishments' => 'the target accomplishments', 'risks' => 'the risk assessment and management plan',
            ]);
            if ($data['participant_totals']['total'] < 1) {
                throw ValidationException::withMessages(['data.participants' => 'Enter the number of male and female participants.']);
            }
        }

        return $data;
    }

    private function requireFilled(array $data, array $labels): void
    {
        foreach ($labels as $key => $label) {
            $value = $data[$key] ?? null;
            $empty = is_array($value) ? $value === [] : trim(AlpRichText::plain($value)) === '';
            if ($empty) {
                throw ValidationException::withMessages(["data.{$key}" => "Fill in {$label} before submitting."]);
            }
        }
    }

    /**
     * The storage key of a file id, only if it is a plain file name directly inside this club's activity-forms folder.
     * File ids are reversible encodings of the key, so anything with a path segment ("..", slashes, backslashes, NUL) is refused.
     */
    public function ownedKey(AlpProgramCycle $cycle, string $fileId): ?string
    {
        $key = $this->files->decode($fileId);
        $folder = "ALP/{$cycle->school_year_id}/{$cycle->id}/activity-forms/";
        if (! $key || ! str_starts_with($key, $folder)) {
            return null;
        }
        $name = substr($key, strlen($folder));

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) && ! str_contains($name, '..') ? $key : null;
    }

    /** Only files this club uploaded for activity forms can be attached; at most MAX_PHOTOS. */
    private function cleanPhotos(AlpProgramCycle $cycle, $photos): array
    {
        $out = [];
        foreach (array_slice(array_values(array_filter((array) $photos, 'is_array')), 0, self::MAX_PHOTOS) as $photo) {
            if ($this->ownedKey($cycle, (string) ($photo['file_id'] ?? ''))) {
                $out[] = ['file_id' => $photo['file_id'], 'caption' => mb_substr(trim(strip_tags((string) ($photo['caption'] ?? ''))), 0, 160)];
            }
        }

        return $out;
    }

    /** base64 data URI → stored file id. Called by the upload endpoint. */
    public function storePhoto(AlpProgramCycle $cycle, string $dataUri): string
    {
        if (! preg_match('#^data:image/(jpeg|png);base64,#', $dataUri)) {
            throw ValidationException::withMessages(['photo_base64' => 'Only JPEG and PNG pictures can be attached.']);
        }

        return $this->files->uploadDataUri("{$cycle->school_year_id}/{$cycle->id}/activity-forms", $dataUri, 6_000_000);
    }

    /** A photo for the PDF, scaled down so a page of snapshots stays light. */
    public function photoDataUri(AlpProgramCycle $cycle, string $fileId): ?string
    {
        $key = $this->ownedKey($cycle, $fileId);
        if (! $key || ! Storage::disk('s3')->exists($key)) {
            return null;
        }
        $bytes = Storage::disk('s3')->get($key);
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            return null;
        }
        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1, 1100 / max($w, $h));
        if ($scale < 1) {
            $resized = imagescale($image, (int) round($w * $scale), (int) round($h * $scale));
            if ($resized) {
                $image = $resized;
            }
        }
        ob_start();
        imagejpeg($image, null, 82);

        return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
    }

    /**
     * Create or update the form as a draft or a submission. A returned form goes back through its chain as a new version.
     *
     * @return array{0: AlpReport, 1: bool} the report, and whether it was just submitted
     */
    public function save(AlpActivity $activity, string $type, array $input, string $status, User $actor): array
    {
        $cycle = $activity->cycle;
        $signing = app(AlpReportSigningService::class);
        $existing = $this->find($activity, $type);
        if ($existing && $signing->isLocked($existing)) {
            throw ValidationException::withMessages(['status' => 'This form is already '.($existing->status === 'approved' ? 'approved' : 'being signed').', so it can no longer be changed.']);
        }
        if ($cycle->status === 'closed') {
            throw ValidationException::withMessages(['status' => 'This ALP year is closed.']);
        }

        $submitting = $status === 'submitted';
        if ($type === self::PROPOSAL && in_array($activity->status, ['completed'], true)) {
            throw ValidationException::withMessages(['status' => 'This activity is already completed.']);
        }
        if ($type === self::REPORT) {
            if (! $this->proposalApproved($activity) && $this->requiresProposal($activity)) {
                throw ValidationException::withMessages(['status' => 'The activity proposal must be approved before the activity report can be filed.']);
            }
            if ($submitting && $activity->start_date && $activity->start_date->isFuture()) {
                throw ValidationException::withMessages(['status' => 'The activity report can be submitted once the activity has started.']);
            }
        }
        if ($submitting && ! $this->officers->officerFor($cycle, 'president')) {
            throw ValidationException::withMessages(['status' => "Set the club's President under Officers first. The proponent signs this form."]);
        }

        $data = $this->normalize($type, $input, $activity, $submitting);
        $form = self::FORMS[$type];

        return DB::transaction(function () use ($activity, $cycle, $type, $data, $status, $actor, $existing, $form, $submitting) {
            $previousPhotos = collect($existing?->data['photos'] ?? [])->pluck('file_id');
            $formNo = $existing?->form_no;
            if ($type === self::PROPOSAL) {
                $formNo = $this->proposalNumber($existing, $data['category'], $submitting);
            } else {
                $formNo = $this->reportNumber($activity);
            }

            $report = AlpReport::updateOrCreate(
                ['alp_program_cycle_id' => $cycle->id, 'report_type' => $type, 'period' => self::period($activity)],
                [
                    'alp_activity_id' => $activity->id, 'form_no' => $formNo,
                    'form_code' => $form['code'], 'version_no' => $form['version'], 'revision_no' => $form['revision'],
                    'data' => $data, 'status' => $status, 'prepared_by' => $actor->id,
                    'submitted_at' => $submitting ? now() : null, 'reviewed_by' => null, 'approved_at' => null,
                ]
            );

            // Pictures taken off the form are removed from storage; the ones that stay are untouched.
            $kept = collect($data['photos'] ?? [])->pluck('file_id');
            $previousPhotos->diff($kept)->filter(fn ($id) => $this->ownedKey($cycle, (string) $id))->each(fn ($id) => $this->files->delete($id));

            return [$report, $submitting];
        });
    }

    /** EC-2026-003-001: category, year, running number per category and year, and the version (a returned proposal that is sent again). */
    private function proposalNumber(?AlpReport $existing, string $category, bool $submitting): string
    {
        $year = $existing?->created_at?->year ?? now()->year;
        if ($existing && $existing->form_no && preg_match('/^(EC|CC)-(\d{4})-(\d{3})-(\d{3})$/', $existing->form_no, $m)) {
            $version = (int) $m[4];
            $sameCategory = $m[1] === $category;
            if ($sameCategory || $existing->status !== 'draft') {
                // A returned proposal that is sent again is a new version of the same proposal.
                return sprintf('%s-%s-%s-%03d', $m[1], $m[2], $m[3], $existing->status === 'returned' && $submitting ? $version + 1 : $version);
            }
        }

        return Cache::lock('alp-proposal-number', 10)->block(5, function () use ($category, $year) {
            $last = AlpReport::where('report_type', self::PROPOSAL)->where('form_no', 'like', "{$category}-{$year}-%")
                ->pluck('form_no')->map(fn ($n) => (int) (explode('-', $n)[2] ?? 0))->max() ?? 0;

            return sprintf('%s-%d-%03d-001', $category, $year, $last + 1);
        });
    }

    /** The report carries its proposal's number without the version: EC-2026-003. */
    private function reportNumber(AlpActivity $activity): ?string
    {
        $no = $this->find($activity, self::PROPOSAL)?->form_no;

        return $no ? implode('-', array_slice(explode('-', $no), 0, 3)) : null;
    }

    /** Everything the editor needs about one form of an activity. */
    public function payload(AlpActivity $activity, string $type, User $user): array
    {
        $signing = app(AlpReportSigningService::class);
        $report = $this->find($activity, $type);
        $locked = $report ? $signing->isLocked($report) : false;
        $proposalOk = $this->proposalApproved($activity);
        $blocked = null;
        if ($type === self::REPORT && ! $proposalOk && $this->requiresProposal($activity)) {
            $blocked = 'The activity proposal must be approved before the activity report can be filed.';
        }

        return [
            'type' => $type,
            'title' => self::FORMS[$type]['title'],
            'form_code' => self::footerCode(new AlpReport(['report_type' => $type])),
            'report_id' => $report?->id,
            'form_no' => $report?->form_no ?? ($type === self::REPORT ? $this->reportNumber($activity) : null),
            'status' => $report?->status ?? 'new',
            'locked' => $locked,
            'blocked_reason' => $blocked,
            'data' => $report?->data ?? $this->blank($activity, $type),
            'chain' => $report && $report->status !== 'draft' ? $signing->status($report) : $signing->previewChain($type),
            'can_sign' => $report ? $signing->canSign($report, $user) : false,
            'return_reason' => $report?->status === 'returned' ? $this->lastReturnReason($report) : null,
            'pdf_url' => $report ? route('alp.activity-forms.pdf', $report->id) : null,
            'limits' => ['rich' => self::RICH_LIMIT, 'photos' => self::MAX_PHOTOS],
        ];
    }

    private function lastReturnReason(AlpReport $report): ?string
    {
        return \App\Models\ALP\AlpActivityLog::where('subject_type', AlpReport::class)->where('subject_id', $report->id)
            ->where('action', 'report_returned')->latest('id')->first()?->metadata['reason'] ?? null;
    }
}
