<?php

namespace App\Observers;

/**
 * Approvals that carry no PIN (Disbursement Voucher, ORS, SALN review, ...) are recorded as ApprovalSnapshots.
 *
 * @see RehearsalGateObserver
 */
class ApprovalSnapshotObserver extends RehearsalGateObserver {}
