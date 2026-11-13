<?php

namespace App\Services\HR;

use App\Mail\DocumentCreatedMail;
use App\Models\Document;
use App\Models\DocumentAttachment;
use App\Models\HR\DtrSubmission;
use App\Models\User;
use App\Services\DocumentTracking\ApprovalRoutingService;
use App\Services\DocumentTracking\DocumentMailer;
use App\Services\DocumentTracking\RoutingSlipService;
use App\Services\GoogleDriveService;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Files an employee's signed, printed DTR as an internal Document Tracking document that routes through the
 * approval chain of the matching DTR document type, and links it to the period's dtr_submission.
 */
class DtrPrintedSubmissionService
{
    public const MAX_EXTRAS = 5;
    /** Base64 inflates by a third; nginx accepts 20 MB bodies, so the decoded total is capped well below that. */
    public const MAX_TOTAL_BYTES = 14 * 1024 * 1024;

    public function __construct(
        private DtrDocumentTypes $types,
        private ApprovalRoutingService $approval,
        private RoutingSlipService $files,
        private GoogleDriveService $drive,
        private DocumentMailer $mailer,
    ) {}

    /**
     * @param  array{name:string,data_uri:string}        $scan    the signed DTR (PDF/JPG/PNG)
     * @param  list<array{name:string,data_uri:string}>  $extras  supporting files
     *
     * @throws ValidationException
     */
    public function file(User $employee, DtrSubmission $sub, array $scan, array $extras = []): Document
    {
        if ((int) $sub->user_id !== (int) $employee->id) {
            $this->fail('submission', 'You can only file your own DTR.');
        }
        if (! in_array($sub->status, ['submitted', 'approved'], true)) {
            $this->fail('submission', 'Submit your penned entries for this period before filing the printed DTR.');
        }
        if ($sub->document_id && ! in_array(Document::whereKey($sub->document_id)->value('overall_status'), ['Rejected', 'Cancelled', null], true)) {
            $this->fail('submission', 'This period already has a printed DTR in Document Tracking.');
        }
        if (count($extras) > self::MAX_EXTRAS) {
            $this->fail('extras', 'You can attach at most ' . self::MAX_EXTRAS . ' supporting files.');
        }

        // Decode and validate every file before anything is created.
        [$scanBytes, $scanMime] = $this->files->decodeScan($scan['data_uri'] ?? '', 'scan');
        $decodedExtras = [];
        foreach ($extras as $extra) {
            $decodedExtras[] = [$extra['name'] ?? 'attachment', ...$this->files->decodeScan($extra['data_uri'] ?? '', 'extras')];
        }

        $total = strlen($scanBytes) + array_sum(array_map(fn ($e) => strlen($e[1]), $decodedExtras));
        if ($total > self::MAX_TOTAL_BYTES) {
            $this->fail('extras', 'Your files add up to more than 14 MB. Remove a supporting file or use smaller scans.');
        }

        $type = $this->types->typeFor($employee->emp_category);
        $this->approval->assertFileable($type, $employee);

        $previous = [null, null];
        $label = $sub->date_from->format('M j') . ' to ' . $sub->date_to->format('M j, Y');

        $document = DB::transaction(function () use ($employee, $sub, $type, $label, &$previous) {
            // Re-read under a row lock: a second tab or a retry must not file a second document for the same period.
            $locked = DtrSubmission::lockForUpdate()->findOrFail($sub->id);
            if ($locked->document_id && ! in_array(Document::whereKey($locked->document_id)->value('overall_status'), ['Rejected', 'Cancelled', null], true)) {
                $this->fail('submission', 'This period already has a printed DTR in Document Tracking.');
            }
            $previous = [$locked->document_id, $locked->printed_filed_at];

            $doc = Document::create([
                'tracking_no'      => 'TEMP',
                'document_type_id' => $type->id,
                'subject'          => "DTR – {$employee->name}, {$label}",
                'description'      => "Printed DTR for {$label}.",
                'priority'         => 'Normal',
                'urgency'          => 'Normal',
                'is_confidential'  => false,
                'origin_type'      => 'internal',
                'date_received'    => now()->toDateString(),
                'created_by'       => $employee->id,
                'overall_status'   => 'In-Transit',
            ]);
            $this->approval->createRoutings($doc, $type, $employee);

            $sub->update([
                'document_id' => $doc->id, 'printed_filed_at' => now(),
                'printed_received_at' => null, 'printed_received_by' => null,
                'printed_attachments_complete' => null, 'printed_receipt_note' => null,
            ]);

            return $doc;
        });

        try {
            $folder = $this->drive->ensureDatedFolder(config('services.google_drive.dts_folder_id'));
            $this->attach($document, $employee, 'scan', $scan['name'] ?? 'dtr', $scanBytes, $scanMime, $folder);
        } catch (\Throwable $e) {
            logger()->error('DTR printed scan upload failed', ['error' => $e->getMessage()]);
            DB::transaction(function () use ($document, $sub, $previous) {
                $document->routings()->delete();
                $sub->update(['document_id' => $previous[0], 'printed_filed_at' => $previous[1]]);
                $document->delete();
            });
            $this->fail('scan', 'The signed DTR could not be uploaded. Please try again.');
        }

        foreach ($decodedExtras as [$name, $bytes, $mime]) {
            try {
                $this->attach($document, $employee, 'document', $name, $bytes, $mime, $folder);
            } catch (\Throwable $e) {
                logger()->warning('DTR supporting file upload failed', ['document' => $document->id, 'error' => $e->getMessage()]);
            }
        }

        $this->notifyFirstReceivers($document->fresh());

        return $document->fresh();
    }

    /** HR notes when the physical printed DTR (with its attachments) arrived. Independent of the Document Tracking chain. */
    public function recordReceipt(DtrSubmission $s, User $hr, \Carbon\Carbon $receivedAt, bool $attachmentsComplete, ?string $note): void
    {
        if (! $s->document_id) {
            $this->fail('document', 'The employee has not filed the printed DTR for this period yet.');
        }
        if ($receivedAt->gt(now())) {
            $this->fail('received_at', 'The date and time received cannot be in the future.');
        }

        $s->update([
            'printed_received_at' => $receivedAt, 'printed_received_by' => $hr->id,
            'printed_attachments_complete' => $attachmentsComplete, 'printed_receipt_note' => $note ? trim($note) : null,
        ]);
    }

    public function clearReceipt(DtrSubmission $s): void
    {
        $s->update(['printed_received_at' => null, 'printed_received_by' => null, 'printed_attachments_complete' => null, 'printed_receipt_note' => null]);
    }

    private function attach(Document $doc, User $by, string $kind, string $name, string $bytes, string $mime, ?string $folder): void
    {
        $result = $this->drive->uploadRaw($bytes, $doc->tracking_no . '_' . $name, $mime, $folder, public: false);

        DocumentAttachment::create([
            'document_id' => $doc->id, 'file_name' => $name, 'mime_type' => $mime, 'kind' => $kind, 'file_size' => strlen($bytes),
            'gdrive_file_id' => $result['file_id'], 'gdrive_link' => $result['link'], 'uploaded_by' => $by->id,
        ]);
    }

    private function notifyFirstReceivers(Document $doc): void
    {
        $url = route('document-tracking.show', $doc->id);
        foreach ($doc->routings()->with(['receiver', 'document.documentType'])->where('status', 'Pending')->get() as $routing) {
            $recv = $routing->receiver;
            if (! $recv) {
                continue;
            }
            try {
                $this->mailer->toRouting($routing, new DocumentCreatedMail($doc, $recv->name));
            } catch (\Throwable $e) {
                logger()->warning('DTR printed filing: email dispatch failed', ['document' => $doc->id, 'error' => $e->getMessage()]);
            }
            try {
                NotificationService::notifyUser($recv, 'Document Tracking', $doc->tracking_no, 'DTR for approval', $url);
            } catch (\Throwable) {
            }
        }
    }

    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
