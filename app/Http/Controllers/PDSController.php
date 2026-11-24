<?php

namespace App\Http\Controllers;

use App\Http\Requests\SavePdsRequest;
use App\Models\Pds;
use App\Models\PDSTraining;
use App\Models\User;
use App\Services\DigitalSignatureService;
use App\Services\Pds\PdsExcelExporter;
use App\Services\Pds\PdsFormMapper;
use App\Services\Pds\PdsPdfService;
use App\Services\Pds\PdsSigningService;
use App\Services\AuditLogger;
use App\Services\PdsTrainingContinuationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Pdf\Mpdf as PdfWriter;

class PDSController extends Controller
{
    public function __construct(
        private readonly PdsTrainingContinuationService $trainingContinuation,
    ) {
    }

    /* =====================================================
     | USER: Redirect to own PDS
     ===================================================== */
    public function myPds()
    {
        $pds = Pds::where('user_id', auth()->id())->first();

        return $pds
            ? redirect()->route('pds.edit', $pds)
            : redirect()->route('pds.create');
    }

    /* =====================================================
     | HR/ADMIN: List all employees with PDS status
     ===================================================== */
    public function index(Request $request)
    {
        abort_unless(auth()->user()->isSuperAdmin() || auth()->user()->hasPermission('pds.view_all'), 403);

        $search = trim((string) $request->input('search', ''));
        $status = $request->input('status', '');

        $query = User::employees()->where('status', '!=', 'inactive')
            ->with(['pds:id,user_id,submitted_at,created_at'])
            ->select('id', 'name', 'email');

        if ($search !== '') {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%"));
        }

        match ($status) {
            'not_started' => $query->whereDoesntHave('pds'),
            'in_progress' => $query->whereHas('pds', fn ($q) => $q->whereNull('submitted_at')),
            'submitted'   => $query->whereHas('pds', fn ($q) => $q->whereNotNull('submitted_at')->where('submitted_at', '>=', now()->subYear())),
            'overdue'     => $query->whereHas('pds', fn ($q) => $q->whereNotNull('submitted_at')->where('submitted_at', '<', now()->subYear())),
            default       => null,
        };

        $employees = $query->orderBy('name')->paginate(\App\Support\PerPage::resolve(20))->withQueryString();

        $counts = [
            'total'       => User::employees()->where('status', '!=', 'inactive')->count(),
            'not_started' => User::employees()->where('status', '!=', 'inactive')->whereDoesntHave('pds')->count(),
            'in_progress' => User::employees()->where('status', '!=', 'inactive')->whereHas('pds', fn ($q) => $q->whereNull('submitted_at'))->count(),
            'submitted'   => User::employees()->where('status', '!=', 'inactive')->whereHas('pds', fn ($q) => $q->whereNotNull('submitted_at')->where('submitted_at', '>=', now()->subYear()))->count(),
            'overdue'     => User::employees()->where('status', '!=', 'inactive')->whereHas('pds', fn ($q) => $q->whereNotNull('submitted_at')->where('submitted_at', '<', now()->subYear()))->count(),
        ];

        return Inertia::render('PDS/Index', [
            'employees' => $employees,
            'counts'    => $counts,
            'filters'   => ['search' => $search, 'status' => $status],
        ]);
    }

    /* =====================================================
     | CREATE
     ===================================================== */
    public function create()
    {
        $existing = Pds::where('user_id', auth()->id())->first();

        if ($existing) {
            return redirect()->route('pds.edit', $existing->id);
        }

        return Inertia::render('PDS/NewPDS');
    }

    public function store()
    {
        $existing = Pds::where('user_id', auth()->id())->first();

        if ($existing) {
            return redirect()->route('pds.edit', $existing->id);
        }

        $pds = Pds::create([
            'user_id' => auth()->id(),
        ]);

        return redirect()->route('pds.edit', $pds->id);
    }

    /* =====================================================
     | EDIT
     ===================================================== */
    public function edit(Pds $pds)
    {
        $this->authorizeAccess($pds);

        return Inertia::render('PDS/Form', [
            'pds'       => $this->loadFullPds($pds),
            'canEdit'   => $pds->canBeEditedBy(auth()->user()),
            'isOwner'   => auth()->id() === $pds->user_id,
            'isOverdue' => $pds->isOverdue(),
            'signature' => $this->signatureSummary($pds),
            'hasPin' => ! empty(auth()->user()->signature_pin),
            'signatureUri' => auth()->id() === $pds->user_id ? app(DigitalSignatureService::class)->getSignatureDataUri(auth()->user()) : null,
        ]);
    }

    /** What the sign panel shows: unsigned | valid | changed, with the signing time and the public verify link. */
    private function signatureSummary(Pds $pds): array
    {
        $status = app(PdsSigningService::class)->status($pds);
        $sig = $status['signature'];

        return [
            'state' => $status['state'],
            'signed_at' => $sig?->signed_at?->timezone('Asia/Manila')->format('M j, Y · g:i A'),
            'verify_url' => $sig ? route('document.verify', $sig->verification_token) : null,
        ];
    }

    /* =====================================================
     | UPDATE
     ===================================================== */
    public function update(SavePdsRequest $request, Pds $pds)
    {
        $this->authorizeEdit($pds);
        $validated = $request->validated();

        try {
            DB::transaction(function () use ($validated, $pds) {
                $this->saveRelations($pds, $validated, true);
                $pds->update(['submitted_at' => now()]);
            });

            return back()->with('success', 'Personal Data Sheet updated successfully!');
        } catch (\Throwable $e) {
            $reference = (string) Str::uuid();

            logger()->error('PDS update failed', [
                'reference' => $reference,
                'pds_id' => $pds->id,
                'user_id' => $request->user()->id,
                'exception_class' => $e::class,
                'exception_code' => (string) $e->getCode(),
            ]);

            return back()->withErrors([
                'pds' => "The PDS could not be updated. Please contact ICT and provide reference {$reference}.",
            ]);
        }
    }

    /* =====================================================
     | SHOW (API-style)
     ===================================================== */
    public function show(Pds $pds)
    {
        $this->authorizeAccess($pds);
        return $this->loadFullPds($pds);
    }

    /* =====================================================
     | CENTRALIZED SAVE LOGIC
     ===================================================== */
    private function saveRelations(Pds $pds, array $data, bool $updating = false): void
    {
        /* ---------- PERSONAL INFO (handle citizenship) ---------- */
        $personalInfo = $data['personal_info'];
        $isFilipino = $personalInfo['citizenship_type'] === 'Filipino';

        if ($isFilipino) {
            $personalInfo['citizenship_filipino'] = 'Yes';
            $personalInfo['citizenship_dual'] = 'No';
            $personalInfo['citizenship_dual_type'] = null;
            $personalInfo['citizenship_dual_country'] = null;
        } else {
            $personalInfo['citizenship_filipino'] = 'No';
            $personalInfo['citizenship_dual'] = 'Yes';
            $personalInfo['citizenship_dual_type'] = $personalInfo['citizenship_dual_type'] ?? null;
            $personalInfo['citizenship_dual_country'] = $personalInfo['citizenship_dual_country'] ?? null;
        }

        unset($personalInfo['citizenship_type']);

        $pds->personalInfo()->updateOrCreate(
            ['pds_id' => $pds->id],
            $personalInfo
        );

        /* ---------- ONE TO ONE RELATIONS ---------- */
        $this->syncOne($pds, 'familyBackground', $data['family_background'] ?? []);
        $this->syncOne($pds, 'questions', $data['questions'] ?? []);
        $this->syncOne($pds, 'otherInfo', $data['other_info'] ?? []);

        /* ---------- ONE TO MANY RELATIONS ---------- */
        $this->syncMany($pds, 'children', $data['children'] ?? [], $updating);
        $this->syncMany($pds, 'education', $data['education'] ?? [], $updating);
        $this->syncMany($pds, 'eligibility', $data['eligibility'] ?? [], $updating);
        $this->syncMany($pds, 'workExperience', $data['work_experience'] ?? [], $updating);
        $this->syncMany($pds, 'voluntaryWork', $data['voluntary_work'] ?? [], $updating);
        $this->syncMany($pds, 'trainings', $data['trainings'] ?? [], $updating);
        $this->syncMany($pds, 'skillsHobbies', $data['skills_hobbies'] ?? [], $updating);
        $this->syncMany($pds, 'nonAcademicRecognition', $data['non_academic_recognition'] ?? [], $updating);
        $this->syncMany($pds, 'membershipOrganizations', $data['membership_organizations'] ?? [], $updating);
        $this->syncMany($pds, 'references', $data['references'] ?? [], $updating);
        $this->syncMany($pds, 'workExperienceSheets', $data['work_experience_sheets'] ?? [], $updating);
    }

    /* =====================================================
     | RELATION HELPERS
     ===================================================== */
    private function syncOne(Pds $pds, string $relation, array $data): void
    {
        $pds->{$relation}()->updateOrCreate(
            ['pds_id' => $pds->id],
            $data
        );
    }

    private function syncMany(Pds $pds, string $relation, array $data, bool $updating): void
    {
        if ($updating) {
            $pds->{$relation}()->delete();
        }

        $data = array_filter($data, function ($row) {
            if (!is_array($row)) {
                return (bool) $row;
            }
            foreach ($row as $value) {
                if (is_array($value)) {
                    if (array_filter($value, fn ($v) => $v !== null && $v !== '')) {
                        return true;
                    }
                    continue;
                }
                // `false` (an unticked Present box) is not content — an otherwise blank row must still be dropped.
                if ($value !== null && $value !== '' && $value !== false) {
                    return true;
                }
            }
            return false;
        });

        if (!empty($data)) {
            $pds->{$relation}()->createMany($data);
        }
    }

    /* =====================================================
     | PASSPORT PHOTO UPLOAD
     ===================================================== */
    public function updatePassportPhoto(Request $request, Pds $pds)
    {
        $this->authorizeEdit($pds);

        $request->validate(['photo_base64' => 'required|string']);

        $dataUri = $request->input('photo_base64');
        if (! preg_match('/^data:(image\/[\w+\-]+);base64,(.+)$/s', $dataUri, $m)) {
            return response()->json(['error' => 'Invalid image data'], 422);
        }

        $mime   = $m[1];
        $ext    = str_contains($mime, 'png') ? 'png' : (str_contains($mime, 'webp') ? 'webp' : 'jpg');
        $binary = base64_decode($m[2]);

        $existing = $pds->otherInfo?->path_passport_photo;
        if ($existing && str_starts_with($existing, 'pds/') && Storage::disk('s3')->exists($existing)) {
            Storage::disk('s3')->delete($existing);
        }

        $s3Key = 'pds/passport_photos/' . $pds->user_id . '_' . $pds->id . '_' . time() . '.' . $ext;
        Storage::disk('s3')->put($s3Key, $binary, ['ContentType' => $mime]);

        $pds->otherInfo()->updateOrCreate(
            ['pds_id' => $pds->id],
            ['path_passport_photo' => $s3Key]
        );

        return response()->json(['path' => $s3Key]);
    }

    /* =====================================================
     | ACCESS CONTROL
     ===================================================== */
    /** View-only access — owner, SuperAdmin, or HR (pds.view_all). */
    private function authorizeAccess(Pds $pds): void
    {
        abort_unless($pds->canBeViewedBy(auth()->user()), 403);
    }

    /** Edit access — owner or SuperAdmin only. HR's pds.view_all does not grant edit rights. */
    private function authorizeEdit(Pds $pds): void
    {
        abort_unless($pds->canBeEditedBy(auth()->user()), 403);
    }

    /* =====================================================
     | LOAD FULL PDS
     ===================================================== */
    private function loadFullPds(Pds $pds): Pds
    {
        return $pds->load([
            'personalInfo',
            'familyBackground',
            'children',
            'education',
            'eligibility',
            'workExperience',
            'voluntaryWork',
            'trainings',
            'skillsHobbies',
            'nonAcademicRecognition',
            'membershipOrganizations',
            'questions',
            'references',
            'otherInfo',
            'workExperienceSheets',
        ]);
    }

    /* =====================================================
     | EXPORT TO EXCEL
     ===================================================== */
    public function exportPDS(Pds $pds)
    {
        $this->authorizeAccess($pds);

        [$form, $photo] = $this->formFor($pds);
        $path = app(PdsExcelExporter::class)->build($form, $photo);

        return response()
            ->download($path, "PDS_CSForm212_2026_{$pds->id}.xlsx")
            ->deleteFileAfterSend(true);
    }

    /** Signature payload for the printed/exported form (null = unsigned or changed since signing). */
    private function signatureFor(Pds $pds): ?array
    {
        return app(PdsSigningService::class)->signaturePayload($pds);
    }

    /** Owner signs their PDS with the digital-signature PIN (or a passkey tap). */
    public function sign(Request $request, Pds $pds)
    {
        $this->authorizeEdit($pds);
        $request->validate(['pin' => ['nullable', 'string', 'max:64']]);

        app(PdsSigningService::class)->sign($request->user(), $pds, $request->input('pin'));
        AuditLogger::log([
            'action' => 'pds.signed',
            'model_type' => Pds::class,
            'model_id' => $pds->id,
            'description' => 'Digitally signed the Personal Data Sheet (CS Form 212 Rev. 2026)',
        ]);

        return $request->expectsJson() ? response()->json(['status' => 'signed']) : back()->with('success', 'Your PDS is digitally signed.');
    }

    private function photoBinary(?string $key): ?string
    {
        if (! $key) {
            return null;
        }
        try {
            return Storage::disk('s3')->get($key);
        } catch (\Throwable) {
            return null; // a missing photo must not block the export
        }
    }

private function formatDate($value): string
{
    if (empty($value)) {
        return '';
    }

    try {
        return Carbon::parse($value)->format('m-d-Y');
    } catch (\Exception $e) {
        return '';
    }
}

private function setCheck(Worksheet $sheet, string $cell, bool $checked, string $label): void
{
    $sheet->setCellValue($cell, $checked ? "☑ {$label}" : "☐ {$label}");
}

private function markYesNo(Worksheet $sheet, string $yesCell, string $noCell, $value): void
{
    $isYes = in_array($value, [1, '1', 'yes', 'Yes', true], true);
    $sheet->setCellValue($yesCell, $isYes ? '☑ Yes' : '☐ Yes');
    $sheet->setCellValue($noCell,  $isYes ? '☐ No'  : '☑ No');
}

/**
 * Draw image bytes into a sheet, scaled to fit (preserving aspect ratio)
 * and centered inside a maxWidth x maxHeight box anchored at $coordinate.
 */
private function embedImage(Worksheet $sheet, ?string $imageData, string $coordinate, int $maxWidth, int $maxHeight): void
{
    if (empty($imageData)) {
        return;
    }

    $gd = @imagecreatefromstring($imageData);
    if (!$gd) {
        return;
    }

    $padding = 4;
    $scale = min(($maxWidth - $padding * 2) / imagesx($gd), ($maxHeight - $padding * 2) / imagesy($gd));
    $width = (int) round(imagesx($gd) * $scale);
    $height = (int) round(imagesy($gd) * $scale);

    $drawing = new MemoryDrawing();
    $drawing->setImageResource($gd);
    $drawing->setRenderingFunction(MemoryDrawing::RENDERING_PNG);
    $drawing->setMimeType(MemoryDrawing::MIMETYPE_DEFAULT);
    $drawing->setCoordinates($coordinate);
    $drawing->setOffsetX((int) round(($maxWidth - $width) / 2));
    $drawing->setOffsetY((int) round(($maxHeight - $height) / 2));
    $drawing->setWidth($width);
    $drawing->setHeight($height);
    $drawing->setWorksheet($sheet);
}


    /** The filled form + photo shared by the Excel export, the print view and the PDF. */
    private function formFor(Pds $pds): array
    {
        $form = app(PdsFormMapper::class)->map($pds, $this->signatureFor($pds));

        return [$form, $this->photoBinary($form->declaration['photo_key'] ?? null)];
    }

    public function exportPDSPdf(Pds $pds)
    {
        $this->authorizeAccess($pds);
        [$form, $photo] = $this->formFor($pds);

        return response(app(PdsPdfService::class)->pdf($form, $photo), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="PDS_CSForm212_2026_'.$pds->id.'.pdf"',
        ]);
    }

    /** In-app print page: the form in an iframe with Print / Download buttons. */
    public function printPDS(Pds $pds)
    {
        $this->authorizeAccess($pds);

        return Inertia::render('PDS/Print', [
            'pdsId' => $pds->id,
            'htmlUrl' => route('pds.print.html', $pds),
            'pdfUrl' => route('pds.export.pdf', $pds),
            'excelUrl' => route('pds.export', $pds),
            'backUrl' => route('pds.edit', $pds),
        ]);
    }

    /** The printable document itself (same HTML the PDF is made from). */
    public function printHtml(Pds $pds)
    {
        $this->authorizeAccess($pds);
        [$form, $photo] = $this->formFor($pds);

        return response(app(PdsPdfService::class)->html($form, $photo))->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /* =====================================================
     | EXPORT WES PDF (CS Form 212 Attachment)
     ===================================================== */
    public function exportWesPdf(Pds $pds)
    {
        $this->authorizeAccess($pds);
        $pds->load([
            'personalInfo',
            'workExperienceSheets' => fn ($q) => $q->orderByDesc('id'),
        ]);

        $html = view('pds.wes_pdf', compact('pds'))->render();

        $tmpDir = sys_get_temp_dir();
        $mpdf   = new \Mpdf\Mpdf([
            'mode'          => 'utf-8',
            'format'        => 'A4',
            'margin_left'   => 5,
            'margin_right'  => 5,
            'margin_top'    => 5,
            'margin_bottom' => 5,
            'tempDir'       => $tmpDir,
        ]);

        $mpdf->SetTitle('Work Experience Sheet — ' . ($pds->personalInfo?->surname ?? ''));
        $mpdf->WriteHTML($html);

        $tempFile = tempnam($tmpDir, 'wes_') . '.pdf';
        $mpdf->Output($tempFile, 'F');

        $name = ($pds->personalInfo?->surname ?? 'WES') . '_WorkExperienceSheet.pdf';

        return response()->download($tempFile, $name)->deleteFileAfterSend(true);
    }

public function uploadCsv(Request $request, Pds $pds)
    {
        $validator = Validator::make($request->all(), [
            'file' => 'required|file|mimes:csv,txt',
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator);
        }

        $rows = array_map('str_getcsv', file($request->file('file')->getRealPath()));

        $header = array_map('trim', array_shift($rows));

        foreach ($rows as $row) {
            $data = array_combine($header, $row);

            PDSTraining::create([
                'pds_id' => $pds->id,
                'training_title' => $data['training_title'] ?? '',
                'date_from' => $data['date_from'] ?? null,
                'date_to' => $data['date_to'] ?? null,
                'hours' => $data['hours'] ?? null,
                'training_type' => $data['training_type'] ?? '',
                'conducted_by' => $data['conducted_by'] ?? '',
            ]);
        }

        // 🔥 Return updated trainings to Vue
        return back()->with([
            'trainings' => $pds->trainings()->orderBy('date_from')->get(),
        ]);
    }
}
