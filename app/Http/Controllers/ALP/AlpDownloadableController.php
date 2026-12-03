<?php

namespace App\Http\Controllers\ALP;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpDownloadable;
use App\Models\ALP\AlpProgramCycle;
use App\Models\User;
use App\Services\ALP\AlpFileService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Files the ALP Coordinator publishes for advisers (SWR-2026-0063). Removing one hides it; the record stays. */
class AlpDownloadableController extends Controller
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    /** extension => [mime, leading bytes] */
    private const TYPES = [
        'pdf' => ['application/pdf', '%PDF-'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', "PK\x03\x04"],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', "PK\x03\x04"],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', "PK\x03\x04"],
        'jpg' => ['image/jpeg', "\xFF\xD8\xFF"],
        'png' => ['image/png', "\x89PNG"],
    ];

    public function __construct(private readonly AlpFileService $files) {}

    public function index(Request $request)
    {
        $this->authorizeReading($request->user());

        return Inertia::render('CID/ALP/Downloadables', [
            'files' => AlpDownloadable::with('uploader:id,name')->whereNull('removed_at')->latest('id')->get(),
            'canUpload' => $this->canUpload($request->user()),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($this->canUpload($request->user()), 403);
        $data = $request->validate([
            'title' => 'required|string|max:150', 'description' => 'nullable|string|max:500',
            'file_name' => 'required|string|max:200', 'file_base64' => 'required|string',
        ]);

        $name = trim(preg_replace('/[^\pL\pN ._()-]+/u', '_', basename($data['file_name'])));
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $extension = $extension === 'jpeg' ? 'jpg' : $extension;
        [$mime, $magic] = self::TYPES[$extension] ?? [null, null];
        $contents = base64_decode((string) preg_replace('/^data:[^,]*,/', '', $data['file_base64']), true);

        if (! $mime || $contents === false || ! str_starts_with($contents, $magic)) {
            throw ValidationException::withMessages(['file_base64' => 'Upload a PDF, Word, Excel, PowerPoint, JPEG or PNG file.']);
        }
        if (strlen($contents) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['file_base64' => 'The file must be 10 MB or smaller.']);
        }

        $key = 'ALP/downloadables/'.uniqid('', true).'.'.$extension;
        Storage::disk('s3')->put($key, $contents, ['ContentType' => $mime]);
        AlpDownloadable::create([
            'title' => $data['title'], 'description' => $data['description'] ?? null, 'file_name' => $name,
            'file_id' => $this->files->encode($key), 'size_bytes' => strlen($contents), 'uploaded_by' => $request->user()->id,
        ]);

        return back()->with('success', 'File uploaded.');
    }

    public function download(Request $request, AlpDownloadable $downloadable)
    {
        $this->authorizeReading($request->user());
        $key = $this->files->decode($downloadable->file_id);
        abort_unless(! $downloadable->removed_at && $key && Storage::disk('s3')->exists($key), 404);

        return Storage::disk('s3')->download($key, $downloadable->file_name);
    }

    public function destroy(Request $request, AlpDownloadable $downloadable)
    {
        abort_unless($this->canUpload($request->user()), 403);
        $downloadable->update(['removed_at' => now(), 'removed_by' => $request->user()->id]);

        return back()->with('success', 'File removed.');
    }

    private function canUpload(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyPermission(['alp.manage', 'alp.coordinate']);
    }

    private function authorizeReading(User $user): void
    {
        abort_unless($this->canUpload($user) || AlpProgramCycle::where('adviser_id', $user->id)->orWhere('coordinator_id', $user->id)->exists(), 403);
    }
}
