<?php

namespace App\Services\DocumentTracking;

use App\Models\Document;
use App\Models\User;

/** Who may see which documents. The Document Tracking list and Dyna both use this, so they can never disagree. */
class DocumentVisibility
{
    /** Documents the user may see in the list (before scope / tab / search filters). */
    public function visibleTo(User $user)
    {
        $query = Document::query();

        if ($user->hasPermission('documents.approve')) {
            return $query;
        }

        $uid     = $user->id;
        $inRoute = fn($q) => $q->where('created_by', $uid)
            ->orWhere('personal_recipient_id', $uid)
            ->orWhereHas('coProponents', fn($c) => $c->where('users.id', $uid))
            ->orWhereHas('routings', fn($r) =>
                $r->where('sender_id', $uid)->orWhere('receiver_id', $uid)
            );

        if ($user->hasRole('Records')) {
            // Records sees all docs they are involved in (including external)
            // …and the imported legacy DTRAK archive, which belongs to the Records office as a whole
            return $query->where(fn ($q) => $q->where($inRoute)->orWhereNotNull('legacy_route_id'));
        }

        // Everyone else: only documents they are part of. That includes external documents that were
        // dispatched to them (or sent to OCD for review), never the rest of the external register.
        return $query->where($inRoute);
    }

    /** Documents with a routing step waiting on this person. */
    public function awaitingAction($query, int $uid)
    {
        return $query->whereHas('routings', fn($r) =>
            $r->where('receiver_id', $uid)->whereIn('status', ['Pending', 'Received'])
        );
    }
}
