<?php

namespace App\Services;

use App\Jobs\ProcessCoaIssue;
use App\Mail\CoaRequestDeclinedMail;
use App\Models\Administration\CoaCertificate;
use App\Models\Administration\CoaVisit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Employee-filed Certificate of Appearance requests for external visitors.
 * requested → issued (OCD approves + signs) | declined (OCD) | cancelled (requester).
 */
class CoaRequestService
{
    public function __construct(
        private DigitalSignatureService $signatures,
        private CertificateOfAppearanceService $coaSvc,
    ) {}

    public function submit(User $requester, array $data): CoaVisit
    {
        $visit = DB::transaction(function () use ($requester, $data) {
            $visit = CoaVisit::create([
                'purpose'        => $data['purpose'],
                'office_visited' => $data['office_visited'] ?? null,
                'date_from'      => $data['date_from'],
                'date_to'        => $data['date_to'] ?? null,
                'remarks'        => $data['remarks'] ?? null,
                'status'         => 'requested',
                'origin'         => 'employee',
                'created_by'     => $requester->id,
            ]);

            foreach ($data['visitors'] as $v) {
                $visit->certificates()->create([
                    'visitor_name' => $v['visitor_name'],
                    'organization' => $v['organization'] ?? null,
                    'position'     => $v['position'] ?? null,
                    'email'        => $v['email'],
                ]);
            }

            return $visit;
        });

        User::whereHas('roles', fn ($q) => $q->where('name', 'OCD'))->get()
            ->each(fn (User $ocd) => NotificationService::notifyUser(
                $ocd,
                'Certificate of Appearance',
                $this->reference($visit),
                'Ready for OCD approval and signature',
                route('approvals.inbox'),
            ));

        return $visit;
    }

    public function cancel(CoaVisit $visit, User $requester): void
    {
        abort_unless($this->isOwnedBy($visit, $requester), 403);

        DB::transaction(function () use ($visit) {
            $locked = CoaVisit::lockForUpdate()->findOrFail($visit->id);
            abort_unless($locked->status === 'requested', 409, 'This request has already been acted upon.');
            $locked->update(['status' => 'cancelled']);
        });
    }

    public function approveByOcd(CoaVisit $visit, User $ocd, ?string $pin): void
    {
        abort_unless($visit->status === 'requested', 409, 'This request has already been acted upon.');
        $this->assertCanSign($ocd, (string) $pin);

        DB::transaction(function () use ($visit, $ocd) {
            $locked = CoaVisit::with('certificates')->lockForUpdate()->findOrFail($visit->id);
            abort_unless($locked->status === 'requested', 409, 'This request has already been acted upon.');

            $locked->update([
                'status'     => 'issued',
                'issued_at'  => now(),
                'decided_by' => $ocd->id,
                'decided_at' => now(),
            ]);

            foreach ($locked->certificates as $cert) {
                $cert->update(['control_number' => $this->coaSvc->nextControlNumber()]);
                $cert->refresh()->setRelation('visit', $locked);
                $hash = $this->coaSvc->computeHash($cert);
                $cert->update(['content_hash' => $hash]);

                $this->signatures->sign(
                    signer: $ocd,
                    signableType: CoaCertificate::class,
                    signableId: $cert->id,
                    documentTitle: "Certificate of Appearance {$cert->control_number} — {$cert->visitor_name}",
                    contentToHash: $hash,
                    metadata: [
                        'stage'          => 'issuance',
                        'signature_path' => $this->coaSvc->snapshotSignature($ocd, $cert),
                    ],
                );
            }
        });

        ProcessCoaIssue::dispatch($visit->id)->afterCommit();
    }

    public function declineByOcd(CoaVisit $visit, User $ocd, string $reason): void
    {
        DB::transaction(function () use ($visit, $ocd, $reason) {
            $locked = CoaVisit::lockForUpdate()->findOrFail($visit->id);
            abort_unless($locked->status === 'requested', 409, 'This request has already been acted upon.');
            $locked->update([
                'status'           => 'declined',
                'decided_by'       => $ocd->id,
                'decided_at'       => now(),
                'decision_remarks' => $reason,
            ]);
        });

        $visit->refresh()->loadMissing('requester');
        $requester = $visit->requester;

        if ($requester) {
            NotificationService::notifyUser(
                $requester,
                'Certificate of Appearance',
                $this->reference($visit),
                'Declined',
                route('coa.requests.index'),
                $reason,
            );

            try {
                Mail::to($requester->email)->send(new CoaRequestDeclinedMail($visit));
            } catch (\Throwable $e) {
                logger()->warning('COA decline email failed', ['visit_id' => $visit->id, 'error' => $e->getMessage()]);
            }
        }
    }

    public function isOwnedBy(CoaVisit $visit, User $user): bool
    {
        return $visit->origin === 'employee' && (int) $visit->created_by === (int) $user->id;
    }

    public function reference(CoaVisit $visit): string
    {
        return sprintf('COA Request #%d', $visit->id);
    }

    private function assertCanSign(User $user, string $pin): void
    {
        if (! $user->electronic_signature) {
            throw ValidationException::withMessages(['signature' => 'Upload your electronic signature before signing.']);
        }
        if ($user->signature_pin && (! $pin || ! $this->signatures->verifyPin($user, $pin))) {
            throw ValidationException::withMessages(['pin' => 'Invalid signing PIN.']);
        }
    }
}
