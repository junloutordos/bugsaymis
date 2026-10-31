<?php

namespace App\Http\Controllers\PerformanceManagement;

use App\Http\Controllers\Controller;
use App\Models\Committee;
use App\Models\CommitteeDocument;
use App\Services\AuditLogger;
use App\Services\Committee\CommitteeAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Committee document repository. Files are base64 JSON uploads (Cloudflare blocks multipart) on the private S3 bucket. */
class CommitteeDocumentController extends Controller
{
    private const MIME_BY_EXT = [
        'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'txt' => 'text/plain',
    ];

    public function __construct(private readonly CommitteeAccess $access) {}

    public function store(Request $request, Committee $committee): RedirectResponse
    {
        abort_unless($this->access->canUploadDocuments($request->user(), $committee), 403);

        $data = $request->validate([
            'title'        => 'required|string|max:255',
            'category'     => ['required', Rule::in(array_keys(CommitteeDocument::CATEGORIES))],
            'file_base64'  => 'required|string',
            'file_name'    => 'required|string|max:255',
            'version_note' => 'nullable|string|max:255',
        ]);

        $ext = strtolower(pathinfo($data['file_name'], PATHINFO_EXTENSION));
        if (! isset(self::MIME_BY_EXT[$ext])) {
            throw ValidationException::withMessages(['file_name' => 'Allowed files: PDF, Word, Excel, PowerPoint, images, or text.']);
        }

        $raw = base64_decode(preg_replace('/^data:[^;]+;base64,/', '', $data['file_base64']), true);
        if ($raw === false || $raw === '') {
            throw ValidationException::withMessages(['file_base64' => 'The uploaded file is not valid. Please try again.']);
        }
        if (strlen($raw) > 20 * 1024 * 1024) {
            throw ValidationException::withMessages(['file_base64' => 'Files may not exceed 20 MB.']);
        }

        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $data['file_name']);
        $key  = 'committee_documents/' . $committee->id . '/' . Str::random(30) . '_' . $safe;
        Storage::disk('s3')->put($key, $raw);

        $doc = CommitteeDocument::create([
            'committee_id' => $committee->id, 'title' => $data['title'], 'category' => $data['category'],
            'file_path' => $key, 'file_name' => $safe, 'mime' => self::MIME_BY_EXT[$ext], 'size' => strlen($raw),
            'version_note' => $data['version_note'] ?? null, 'uploaded_by' => $request->user()->id,
        ]);

        AuditLogger::log(['action' => 'committee_document_added', 'auditable_type' => Committee::class, 'auditable_id' => $committee->id,
            'new_values' => ['document_id' => $doc->id, 'title' => $doc->title]]);

        return back()->with('success', 'Document added.');
    }

    public function show(Request $request, Committee $committee, CommitteeDocument $document)
    {
        abort_unless($document->committee_id === $committee->id, 404);
        abort_unless($this->access->canView($request->user(), $committee), 403);
        abort_unless(Storage::disk('s3')->exists($document->file_path), 404, 'The file could not be found on the server.');

        $inline = in_array($document->mime, ['application/pdf', 'image/png', 'image/jpeg', 'text/plain'], true);

        return response(Storage::disk('s3')->get($document->file_path), 200, [
            'Content-Type'        => $document->mime ?: 'application/octet-stream',
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $document->file_name . '"',
            'Cache-Control'       => 'private, max-age=300',
        ]);
    }

    public function destroy(Request $request, Committee $committee, CommitteeDocument $document): RedirectResponse
    {
        abort_unless($document->committee_id === $committee->id, 404);
        $user = $request->user();
        abort_unless(
            $document->uploaded_by === $user->id || $this->access->isAdmin($user) || $this->access->isChair($user, $committee),
            403
        );

        Storage::disk('s3')->delete($document->file_path);
        $document->delete();

        return back()->with('success', 'Document removed.');
    }
}
