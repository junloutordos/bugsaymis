<?php

namespace App\Http\Controllers\Recruitment;

use App\Http\Controllers\Controller;
use App\Services\GoogleDriveService;
use App\Support\SafeFile;
use App\Http\Requests\Recruitment\StoreApplicantRequest;
use App\Models\Applicant;
use App\Models\ApplicantDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ApplicantController extends Controller
{
    private const MAX_DOCUMENT_BYTES = 5 * 1024 * 1024; // 5MB, matches prior file-upload cap

    private const ALLOWED_DOCUMENT_MIMES = [
        'application/pdf' => 'pdf',
        'image/jpeg'       => 'jpg',
        'image/png'        => 'png',
    ];

    public function index(Request $request)
    {
        $this->authorize('recruitment.view');

        $query = Applicant::withCount('applications')->latest();

        if ($search = $request->input('search')) {
            $query->where(fn ($q) =>
                $q->where('last_name', 'like', "%{$search}%")
                  ->orWhere('first_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
            );
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        $applicants = $query->paginate(\App\Support\PerPage::resolve(20))->withQueryString();

        return Inertia::render('Recruitment/Applicants/Index', [
            'applicants' => $applicants,
            'filters'    => $request->only(['search', 'status']),
        ]);
    }

    public function show(Applicant $applicant)
    {
        $this->authorize('recruitment.view');

        $applicant->load([
            'documents',
            'applications.jobVacancy.jobItem.recruitmentType',
            'applications.rankingSummary',
            'applications.selection',
            'applications.placement',
        ]);

        return Inertia::render('Recruitment/Applicants/Show', [
            'applicant' => $applicant,
        ]);
    }

    public function store(StoreApplicantRequest $request)
    {
        $applicant = Applicant::create($request->validated());

        return back()->with('success', "Applicant {$applicant->full_name} added.");
    }

    public function update(StoreApplicantRequest $request, Applicant $applicant)
    {
        $this->authorize('recruitment.manage');

        $applicant->update($request->validated());

        return back()->with('success', 'Applicant record updated.');
    }

    public function destroy(Applicant $applicant)
    {
        $this->authorize('recruitment.manage');

        if ($applicant->applications()->active()->exists()) {
            return back()->withErrors(['error' => 'Cannot delete an applicant with active applications.']);
        }

        $applicant->delete();

        return back()->with('success', 'Applicant removed.');
    }

    // ── Document Management ────────────────────────────────────────────────────

    public function uploadDocument(Request $request, Applicant $applicant)
    {
        $this->authorize('recruitment.manage');

        $validated = $request->validate([
            'document_type' => ['required', 'string', 'max:100'],
            'file_base64'   => ['required', 'string'],
        ]);

        if (! preg_match('/^data:([^;]+);base64,(.+)$/', $request->input('file_base64'), $m)) {
            throw ValidationException::withMessages(['file_base64' => 'Invalid file format.']);
        }

        $mime = strtolower(trim($m[1]));
        if (! isset(self::ALLOWED_DOCUMENT_MIMES[$mime])) {
            throw ValidationException::withMessages(['file_base64' => 'File must be a PDF, JPG, or PNG.']);
        }

        $binary = base64_decode($m[2], true);
        if ($binary === false) {
            throw ValidationException::withMessages(['file_base64' => 'Invalid file data.']);
        }

        if (strlen($binary) > self::MAX_DOCUMENT_BYTES) {
            throw ValidationException::withMessages(['file_base64' => 'File must be smaller than 5MB.']);
        }

        $path = "recruitment/applicants/{$applicant->id}/documents/" . uniqid() . '.' . self::ALLOWED_DOCUMENT_MIMES[$mime];
        Storage::disk('local')->put($path, $binary);

        ApplicantDocument::create([
            'applicant_id'  => $applicant->id,
            'document_type' => $validated['document_type'],
            'file_path'     => $path,
            'status'        => 'pending',
        ]);

        return back()->with('success', 'Document uploaded.');
    }

    /** Applicant files are private (Drive, S3 staging or local disk); staff read them through here. */
    public function documentFile(Applicant $applicant, ApplicantDocument $document, GoogleDriveService $drive)
    {
        abort_unless((int) $document->applicant_id === (int) $applicant->id, 404);

        if ($document->drive_file_id) {
            $bytes = $drive->download($document->drive_file_id)['content'];
        } elseif (str_starts_with((string) $document->file_path, 's3-pending:')) {
            $bytes = Storage::disk('s3')->get(substr($document->file_path, strlen('s3-pending:')));
        } else {
            $bytes = Storage::disk('local')->get((string) $document->file_path);
        }
        abort_if($bytes === null, 404);

        $name = $document->original_name ?: basename((string) $document->file_path);

        return response($bytes, 200, SafeFile::headers($bytes, $name));
    }

    public function verifyDocument(Request $request, Applicant $applicant, ApplicantDocument $document)
    {
        $this->authorize('recruitment.manage');

        $validated = $request->validate([
            'status'  => ['required', 'in:verified,rejected'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $document->update($validated);

        return back()->with('success', 'Document status updated.');
    }

    public function destroyDocument(Applicant $applicant, ApplicantDocument $document)
    {
        $this->authorize('recruitment.manage');

        Storage::disk('local')->delete($document->file_path);
        $document->delete();

        return back()->with('success', 'Document removed.');
    }
}
