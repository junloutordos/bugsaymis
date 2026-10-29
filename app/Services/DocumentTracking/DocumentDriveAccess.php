<?php

namespace App\Services\DocumentTracking;

use App\Models\Document;
use App\Models\DocumentAttachment;
use App\Models\User;
use App\Services\GoogleDriveService;
use Illuminate\Support\Collection;

/**
 * Which Drive files of a document a user may see, and Drive sharing for them.
 * DTS files live in a private shared drive, so a routed recipient can only open the
 * "Google Drive" link once their own Google account has been given reader access.
 */
class DocumentDriveAccess
{
    public function __construct(private GoogleDriveService $drive) {}

    /** The filer (main proponent) or one of the document's co-proponents. */
    public function isFilerOrCo(Document $doc, int $uid): bool
    {
        return $doc->created_by === $uid || $doc->coProponents()->where('users.id', $uid)->exists();
    }

    /**
     * A person who only holds a "recipient" step (and is not the creator / admin / OCD / Records)
     * receives the merged Routing Packet instead of the individual source scans.
     */
    public function restrictedToPacket(Document $doc, ?User $user): bool
    {
        if (! $user || $this->isFilerOrCo($doc, $user->id)
            || $user->hasPermission('documents.approve')
            || $user->hasAnyRole(['OCD', 'Records', 'Administrator'])) {
            return false;
        }
        $mine = $doc->routings()->where('receiver_id', $user->id)->pluck('stage');
        if ($mine->isEmpty() || $mine->contains(fn($st) => $st !== 'recipient')) {
            return false;
        }
        return $doc->attachments()->where('kind', 'packet')->exists();
    }

    public function visibleAttachments(Document $doc, ?User $user): Collection
    {
        $all = $doc->attachments;
        return $this->restrictedToPacket($doc, $user)
            ? $all->where('kind', 'packet')->values()
            : $all->values();
    }

    /** Drive files this user is entitled to open. */
    public function shareableFor(Document $doc, User $user): Collection
    {
        return $this->visibleAttachments($doc, $user)->filter(fn(DocumentAttachment $a) => (bool) $a->gdrive_file_id)->values();
    }

    /**
     * Gives the user reader (view + download) access to their files, via their official email.
     * Legacy DTRAK imports are skipped: those are public links owned by other people.
     * Inactive users and non-@crc.pshs.edu.ph addresses are skipped too.
     *
     * @return int number of files shared
     */
    public function grant(Document $doc, User $user): int
    {
        if ($doc->legacy_route_id || $user->status === 'inactive') {
            return 0;
        }

        // Only official Google accounts; never an externally typed address or a "pending-…" placeholder.
        $email = strtolower((string) $user->email);
        if (! str_ends_with($email, '@crc.pshs.edu.ph') || str_starts_with($email, 'pending-')) {
            return 0;
        }

        $shared = 0;
        foreach ($this->shareableFor($doc, $user) as $att) {
            $this->drive->shareWithUser($att->gdrive_file_id, $email);
            $shared++;
        }
        return $shared;
    }
}
