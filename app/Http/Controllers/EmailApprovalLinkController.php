<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;

/**
 * Where the "Approve" links in notification emails now land. A link alone approves and signs nothing: the approver
 * is taken to the Approvals Inbox (signing in first if needed) and approves there with their PIN or passkey.
 */
class EmailApprovalLinkController extends Controller
{
    public function open(): RedirectResponse
    {
        return redirect()->route('approvals.inbox')->with('success', 'Review the request, then approve it with your signature PIN or passkey.');
    }

    /** Facility FAD approvals are acted on in their own screen. */
    public function facilityFad(): RedirectResponse
    {
        return redirect()->route('facility-requests.fad-approval')->with('success', 'Review the request, then approve it with your signature PIN or passkey.');
    }
}
