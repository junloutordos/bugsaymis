<?php

namespace App\Services\TeacherEvaluation;

use App\Mail\TeacherEvaluationFilingHrMail;
use App\Models\TeacherEvaluation\Conference;
use App\Models\TeacherEvaluation\Filing;
use App\Models\TeacherEvaluation\ImprovementPlan;
use App\Models\TeacherEvaluation\Period;
use App\Models\TeacherEvaluation\Result;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FilingService
{
    public const FILE_CODE = 'R-13-CID-206';
    private const MAX_SCAN_BYTES = 10 * 1024 * 1024;
    private const SCAN_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public function __construct(private ReportService $reports, private FollowUpService $followUp) {}

    /** @return array{teachers:int, unreleased:int, conference_missing:string[], plan_missing:string[], incomplete:int} */
    public function checklist(Period $period): array
    {
        $results = Result::where('period_id', $period->id)->get(['teacher_id', 'released_at']);
        $teacherIds = $results->pluck('teacher_id')->unique()->values();
        $names = User::whereIn('id', $teacherIds)->pluck('name', 'id');
        $conferences = Conference::where('period_id', $period->id)->get()->keyBy('teacher_id');
        $plans = ImprovementPlan::where('period_id', $period->id)->get()->keyBy('teacher_id');

        $conferenceMissing = [];
        $planMissing = [];
        $incomplete = [];
        foreach ($teacherIds as $id) {
            $name = $names[$id] ?? "#{$id}";
            if (($conferences[$id]->status ?? null) !== 'held') {
                $conferenceMissing[] = $name;
                $incomplete[$id] = true;
            }
            if (! in_array($plans[$id]->status ?? null, ['approved', 'completed'], true)) {
                $planMissing[] = $name;
                $incomplete[$id] = true;
            }
        }
        sort($conferenceMissing);
        sort($planMissing);

        return [
            'teachers' => $teacherIds->count(),
            'unreleased' => $results->whereNull('released_at')->count(),
            'conference_missing' => $conferenceMissing,
            'plan_missing' => $planMissing,
            'incomplete' => count($incomplete),
        ];
    }

    public function file(Period $period, User $by, bool $force = false): Filing
    {
        if ($period->status !== 'finalized') {
            throw new \DomainException('Finalize the results before filing.');
        }
        $check = $this->checklist($period);
        if ($check['teachers'] === 0) {
            throw new \DomainException('There are no evaluation results to file.');
        }
        if (($check['incomplete'] > 0 || $check['unreleased'] > 0) && ! $force) {
            throw new IncompleteFilingException($check['incomplete'], $check['unreleased']);
        }

        $existing = Filing::where('period_id', $period->id)->first();
        $version = $existing ? $existing->version + 1 : 1;
        $pdf = \App\Services\Signature\SignedPdfRegistry::capture(fn () => $this->reports->filingPacketPdf($period));
        $key = "teacher-evaluations/{$period->id}/filing/".self::FILE_CODE."-v{$version}.pdf";
        Storage::disk('s3')->put($key, $pdf);

        $filing = $existing ?? new Filing(['period_id' => $period->id]);
        $filing->fill([
            'file_code' => self::FILE_CODE, 'filed_at' => now(), 'filed_by' => $by->id,
            'incomplete_count' => $check['incomplete'], 'version' => $version, 'packet_s3_key' => $key,
            'hr_notified_at' => null, 'hr_recipient_count' => 0,
        ])->save();

        $this->notifyHr($filing, $period, $pdf);
        AuditLogger::log([
            'action' => 'teacher_eval.filing.file', 'auditable_type' => Period::class, 'auditable_id' => $period->id,
            'new_values' => ['version' => $version, 'incomplete' => $check['incomplete'], 'forced' => $force],
        ]);

        return $filing->fresh();
    }

    public function uploadScan(Filing $filing, string $dataUri, User $by): Filing
    {
        // Parsed by hand: a regex over a ~13 MB base64 string can hit PCRE backtrack/JIT limits.
        $sep = strpos($dataUri, ';base64,');
        $mime = ($sep !== false && str_starts_with($dataUri, 'data:')) ? substr($dataUri, 5, $sep - 5) : '';
        if (! isset(self::SCAN_TYPES[$mime])) {
            throw new \DomainException('Upload the signed copy as a PDF, JPEG or PNG.');
        }
        $bytes = base64_decode(substr($dataUri, $sep + 8), true);
        if ($bytes === false || $bytes === '') {
            throw new \DomainException('The file could not be read.');
        }
        if (strlen($bytes) > self::MAX_SCAN_BYTES) {
            throw new \DomainException('The file is larger than 10 MB.');
        }

        $key = "teacher-evaluations/{$filing->period_id}/filing/scan-v{$filing->version}-".Str::random(10).'.'.self::SCAN_TYPES[$mime];
        Storage::disk('s3')->put($key, $bytes);
        if ($filing->scan_s3_key) {
            Storage::disk('s3')->delete($filing->scan_s3_key);
        }
        $filing->update(['scan_s3_key' => $key]);
        AuditLogger::log(['action' => 'teacher_eval.filing.scan', 'auditable_type' => Filing::class, 'auditable_id' => $filing->id]);

        return $filing->fresh();
    }

    public function packetBytes(Filing $filing): string
    {
        return Storage::disk('s3')->get($filing->packet_s3_key);
    }

    public function scanBytes(Filing $filing): ?string
    {
        return $filing->scan_s3_key ? Storage::disk('s3')->get($filing->scan_s3_key) : null;
    }

    private function notifyHr(Filing $filing, Period $period, string $pdf): void
    {
        $recipients = $this->followUp->hrRecipients();
        foreach ($recipients as $user) {
            NotificationService::notifyUser(
                $user, 'Records Filing', $period->name, 'Evaluation records filed under '.self::FILE_CODE.' (v'.$filing->version.')',
                url("/cid/teacher-evaluations/{$period->id}/filing/packet"),
            );
            if ($user->email) {
                try {
                    Mail::to($user->email)->send(new TeacherEvaluationFilingHrMail($filing, $period, $pdf));
                } catch (\Throwable $e) {
                    logger()->error('Filing HR email failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                }
            }
        }
        if ($recipients->isNotEmpty()) {
            $filing->update(['hr_notified_at' => now(), 'hr_recipient_count' => $recipients->count()]);
        }
    }
}
