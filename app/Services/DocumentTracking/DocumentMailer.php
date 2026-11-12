<?php

namespace App\Services\DocumentTracking;

use App\Jobs\DocumentTracking\SendDocumentEmail;
use App\Mail\DocumentDispatchedMail;
use App\Mail\DocumentReturnedMail;
use App\Mail\DocumentRoutedMail;
use App\Models\Document;
use App\Models\DocumentOfficeDispatch;
use App\Models\DocumentRouting;
use Illuminate\Mail\Mailable;

/**
 * Queues the "this document is routed / dispatched to you" emails and tracks
 * each one on its routing step / office dispatch (pending → sent | failed |
 * skipped). Failures no longer vanish into the log: they show on the document.
 */
class DocumentMailer
{
    public function toRouting(DocumentRouting $routing, Mailable $mailable): void
    {
        $email = $routing->receiver?->email ?? $routing->load('receiver')->receiver?->email;

        if (! filled($email)) {
            DocumentRouting::whereKey($routing->id)->update([
                'email_status' => 'skipped', 'email_error' => 'No email on file for this recipient.', 'emailed_at' => null,
            ]);

            return;
        }

        DocumentRouting::whereKey($routing->id)->update(['email_status' => 'pending', 'email_error' => null, 'emailed_at' => null]);

        SendDocumentEmail::dispatch($mailable, $email, DocumentRouting::class, $routing->id)->afterCommit();
    }

    public function toOffice(Document $doc, ?int $officeId, string $officeName, string $email, int $sentBy, Mailable $mailable): DocumentOfficeDispatch
    {
        $dispatch = DocumentOfficeDispatch::create([
            'document_id' => $doc->id, 'office_id' => $officeId, 'office_name' => $officeName,
            'email' => $email, 'sent_by' => $sentBy, 'sent_at' => now(),
            'email_status' => filled($email) ? 'pending' : 'skipped',
            'email_error' => filled($email) ? null : 'No email on file for this office.',
        ]);

        if (filled($email)) {
            SendDocumentEmail::dispatch($mailable, $email, DocumentOfficeDispatch::class, $dispatch->id)->afterCommit();
        }

        return $dispatch;
    }

    /** The email a routing step's receiver should have got, rebuilt for a resend. */
    public function mailableFor(DocumentRouting $routing): Mailable
    {
        $routing->loadMissing(['document.documentType', 'sender', 'receiver']);

        if ($routing->stage === 'recipient') {
            return new DocumentDispatchedMail($routing->document, $routing->receiver?->name ?? '', $routing->sender?->name ?? '', recipientId: $routing->receiver_id);
        }

        if (str_starts_with((string) $routing->instructions, 'Returned:')) {
            return new DocumentReturnedMail($routing);
        }

        return new DocumentRoutedMail($routing, 'forwarded');
    }

    /** Re-queue one routing step's email. */
    public function resendRouting(DocumentRouting $routing): void
    {
        $this->toRouting($routing, $this->mailableFor($routing));
    }

    /** Re-send one office mailbox email on the same row (so its status reflects the latest attempt). */
    public function resendOffice(DocumentOfficeDispatch $dispatch, int $sentBy): void
    {
        $email = (string) ($dispatch->office?->email ?: $dispatch->email);
        $dispatch->update([
            'email' => $email, 'sent_by' => $sentBy, 'sent_at' => now(),
            'email_status' => filled($email) ? 'pending' : 'skipped',
            'email_error' => filled($email) ? null : 'No email on file for this office.', 'emailed_at' => null,
        ]);

        if (filled($email)) {
            $dispatch->loadMissing(['document', 'sender']);
            SendDocumentEmail::dispatch(
                new DocumentDispatchedMail($dispatch->document, $dispatch->office_name, $dispatch->sender?->name ?? 'Records', $dispatch->office_name, attachPacket: true),
                $email, DocumentOfficeDispatch::class, $dispatch->id,
            )->afterCommit();
        }
    }

    /**
     * Re-queue every email on the document that never went out (pending, failed).
     *
     * @return array{routings:int, offices:int}
     */
    public function resendUnsent(Document $doc, int $sentBy): array
    {
        $routings = $doc->routings()->whereIn('email_status', ['pending', 'failed'])->where('status', '<>', 'Queued')->get();
        foreach ($routings as $routing) {
            $this->resendRouting($routing);
        }

        $offices = $doc->officeDispatches()->whereIn('email_status', ['pending', 'failed'])->get();
        foreach ($offices as $o) {
            $this->resendOffice($o, $sentBy);
        }

        return ['routings' => $routings->count(), 'offices' => $offices->count()];
    }
}
