<?php

namespace App\Services\SCM;

use App\Services\SCM\Documents\LowGradeSigners;
use App\Models\DigitalSignature;
use App\Models\SCM\ScmPacket;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DigitalSignatureService;
use App\Services\Impersonation\ImpersonationService;
use App\Services\NotificationService;
use App\Services\PersonNameFormatter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Digital signatures on an SCM packet. Every stage is PIN-gated and leaves a DigitalSignature row (cycle-stamped, so a
 * packet returned to draft starts a fresh round and the earlier signatures stay as history):
 *   adviser signs Submit · homeroom coordinator signs Check · the sign-off roles sign in any order once the packet is
 *   checked · the SSD Chief signs Lock (which needs every sign-off, or an override reason).
 */
class ScmSigningService
{
    public const STAGE_SUBMIT = 'submit';
    public const STAGE_CHECK = 'check';
    public const STAGE_SIGNOFF = 'signoff';
    public const STAGE_LOCK = 'lock';
    public const STAGE_TEACHER = 'teacher';

    /** Roles that sign a checked packet, in the order they print. */
    public const SIGNOFF_ROLES = ['registrar', 'acid_aa', 'acid_sa', 'student_conduct_officer', 'sco_chair', 'cid_chief', 'campus_director'];

    public function __construct(
        private DigitalSignatureService $signatures,
        private ScmSignatoryResolver $resolver,
        private PersonNameFormatter $names,
    ) {
    }

    /** PIN and signature image are both mandatory for SCM signing (an Administrator's view-as Rehearsal is exempt). */
    public function assertReadyToSign(User $user, ?string $pin): void
    {
        if (! app(ImpersonationService::class)->rehearsalApplies()) {
            if (empty($user->signature_pin)) {
                throw ValidationException::withMessages(['pin' => 'Set your digital signature PIN first (Profile → Digital Signature). SCM packets must be signed.']);
            }
            if ($this->signatures->getSignatureDataUri($user) === null) {
                throw ValidationException::withMessages(['pin' => 'Add your signature image first (Profile → Digital Signature). SCM packets must be signed.']);
            }
        }
        $this->signatures->assertSigningPin($user, $pin);
    }

    /**
     * Could this person hold a sign-off role? A cheap gate for the Approvals Inbox: it must never throw (a missing
     * current school year or term simply means nothing to sign), or it would break the inbox for everyone.
     */
    public function isSignatory(User $user): bool
    {
        try {
            return $user->hasRole('Registrar') || app(ScmAccess::class)->isReviewer($user);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Can this person sign at all (PIN and image on file)? For disabling buttons and explaining why. */
    public function readiness(User $user): array
    {
        return ['has_pin' => ! empty($user->signature_pin), 'signature_uri' => $this->signatures->getSignatureDataUri($user)];
    }

    /** Record the signature for a workflow stage (the caller has already verified the PIN). */
    public function sign(ScmPacket $packet, User $user, string $stage, string $roleKey): DigitalSignature
    {
        $packet = $packet->fresh();
        $section = $packet->section;
        $title = 'SCM Packet — Grade '.($section?->levelid ?? '?').' '.($section?->sectionname ?? '').' — Q'.$packet->quarter;
        $content = json_encode($packet->snapshot ?? []).'|'.$packet->id.'|'.$packet->sign_cycle.'|'.$stage.'|'.$roleKey;

        return $this->signatures->sign($user, ScmPacket::class, $packet->id, $title, $content, [
            'stage' => $stage, 'role_key' => $roleKey, 'cycle' => (int) $packet->sign_cycle, 'quarter' => $packet->quarter,
        ]);
    }

    /** Signatures of the current round, keyed by role. @return \Illuminate\Support\Collection<string,DigitalSignature> */
    public function current(ScmPacket $packet)
    {
        return DigitalSignature::with('signer')
            ->where('signable_type', ScmPacket::class)->where('signable_id', $packet->id)
            ->orderBy('signed_at')->get()
            ->filter(fn ($s) => (int) ($s->metadata['cycle'] ?? 1) === (int) $packet->sign_cycle)
            ->keyBy(fn ($s) => $s->metadata['role_key'] ?? '');
    }

    /**
     * The sign-off roster for a packet: who has to sign, who has, and whether anyone can sign the rest yet.
     *
     * @return list<array{role_key:string,title:string,name:string,user_id:?int,signed:bool,signed_at:?string,signed_by:?string}>
     */
    public function roster(ScmPacket $packet): array
    {
        $by = collect($this->resolver->resolve($packet->section_id, $packet->school_year_id))->keyBy('role_key');
        $done = $this->current($packet);

        // The Life Coach and the Dorm Manager(s) sign only when the Report on Low Grade has entries that need them.
        $roles = [...self::SIGNOFF_ROLES, ...LowGradeSigners::needed($packet->snapshot ?? [])];
        $rows = [];
        foreach ($roles as $role) {
            if (! isset($by[$role])) {
                continue;
            }
            $sig = $done->get($role);
            $rows[] = [
                'role_key' => $role, 'title' => $by[$role]['title'], 'name' => $by[$role]['name'], 'user_id' => $by[$role]['user_id'],
                'signed' => $sig !== null, 'signed_at' => $sig?->signed_at?->toISOString(),
                'signed_by' => $sig?->signer ? $this->names->formal($sig->signer) : null,
            ];
        }

        return $rows;
    }

    /** Titles of the sign-off roles still unsigned. @return list<string> */
    public function pendingTitles(ScmPacket $packet): array
    {
        $roles = array_map(fn ($r) => $r['title'].' ('.$r['name'].')', array_filter($this->roster($packet), fn ($r) => ! $r['signed']));

        return array_values([...$this->pendingTeacherTitles($packet), ...$roles]);
    }

    /** Sign-off roles this user can sign on a checked packet right now. @return list<string> */
    public function rolesFor(User $user, ScmPacket $packet): array
    {
        if ($packet->status !== 'checked') {
            return [];
        }

        return array_values(array_map(fn ($r) => $r['role_key'], array_filter(
            $this->roster($packet),
            fn ($r) => ! $r['signed'] && $r['user_id'] === $user->id,
        )));
    }

    /**
     * One PIN signs everything the user owes on this packet: the sign-off roles they hold (checked packets) and their own
     * Summary of Grading Sheet signature as a subject teacher (submitted or checked packets).
     *
     * @return list<string> the roles signed; `subject_teacher` for the grading sheet
     */
    public function signOff(ScmPacket $packet, User $user, ?string $pin): array
    {
        abort_unless(in_array($packet->status, ['submitted', 'checked'], true), 422, 'This packet is not waiting for signatures.');
        $roles = $this->rolesFor($user, $packet);
        $teacher = $this->teacherPending($user, $packet);
        abort_if($roles === [] && ! $teacher, 403, 'There is nothing for you to sign on this packet.');
        $this->assertReadyToSign($user, $pin);

        DB::transaction(function () use ($packet, $user, $roles, $teacher) {
            foreach ($roles as $role) {
                $this->sign($packet, $user, self::STAGE_SIGNOFF, $role);
            }
            $teacher && $this->sign($packet, $user, self::STAGE_TEACHER, self::teacherKey($user->id));
            AuditLogger::log([
                'user_id' => $user->id, 'action' => 'scm.packet.signoff',
                'auditable_type' => ScmPacket::class, 'auditable_id' => $packet->id,
                'new_values' => ['roles' => $teacher ? [...$roles, 'subject_teacher'] : $roles, 'cycle' => $packet->sign_cycle],
            ]);
        });

        return $teacher ? [...$roles, 'subject_teacher'] : $roles;
    }

    // ── Subject teachers (Summary of Grading Sheet) ─────────────────────────────────────────────────────────────

    /** Role key a teacher's signature is stored under. */
    public static function teacherKey(int $userId): string
    {
        return 'teacher:'.$userId;
    }

    /**
     * The frozen teacher roster. A packet submitted before this existed has none: it is derived once from the class
     * records and kept, so the same people are asked for the rest of the round.
     *
     * @return list<array{user_id:?int,subjects:list<string>}>
     */
    public function teacherEntries(ScmPacket $packet): array
    {
        if (! in_array($packet->status, ['submitted', 'checked'], true)) {
            return is_array($packet->teacher_roster) ? $packet->teacher_roster : [];
        }
        if (! is_array($packet->teacher_roster)) {
            try {
                $entries = app(ScmDataCollector::class)->gradeTeachers($packet);
            } catch (\Throwable) {
                return [];
            }
            ScmPacket::whereKey($packet->id)->whereNull('teacher_roster')->update(['teacher_roster' => json_encode($entries)]);
            $packet->setAttribute('teacher_roster', $entries);
        }

        return $packet->teacher_roster;
    }

    /**
     * Who has to sign the Summary of Grading Sheet, who has, and the subjects each teaches.
     *
     * @return list<array{user_id:?int,name:string,subjects:list<string>,signed:bool,signed_at:?string}>
     */
    public function teacherRoster(ScmPacket $packet): array
    {
        $entries = $this->teacherEntries($packet);
        if ($entries === []) {
            return [];
        }
        $done = $this->current($packet);
        $users = User::whereIn('id', array_filter(array_column($entries, 'user_id')))->get()->keyBy('id');

        return array_map(function ($e) use ($done, $users) {
            $uid = $e['user_id'] ?? null;
            $sig = $uid ? $done->get(self::teacherKey($uid)) : null;

            return [
                'user_id' => $uid,
                'name' => $uid ? ($users->get($uid) ? $this->names->formal($users->get($uid)) : 'Unknown teacher') : 'No teacher assigned',
                'subjects' => $e['subjects'],
                'signed' => $sig !== null, 'signed_at' => $sig?->signed_at?->toISOString(),
            ];
        }, $entries);
    }

    /** Teachers (and unassigned columns) still unsigned, as "Name (subjects)". @return list<string> */
    public function pendingTeacherTitles(ScmPacket $packet): array
    {
        return array_values(array_map(
            fn ($r) => $r['name'].' ('.implode(', ', $r['subjects']).')',
            array_filter($this->teacherRoster($packet), fn ($r) => ! $r['signed']),
        ));
    }

    /** Is this user a teacher on the packet who has not signed yet? Only while the packet is submitted or checked. */
    public function teacherPending(User $user, ScmPacket $packet): bool
    {
        if (! in_array($packet->status, ['submitted', 'checked'], true)) {
            return false;
        }

        return collect($this->teacherEntries($packet))->contains(fn ($e) => (int) ($e['user_id'] ?? 0) === (int) $user->id)
            && ! $this->current($packet)->has(self::teacherKey($user->id));
    }

    /** Is this user on the roster of any submitted/checked packet that is still waiting for them? (Inbox access and sidebar link.) */
    public function isTeacherSigner(User $user): bool
    {
        return ScmPacket::whereIn('status', ['submitted', 'checked'])
            ->whereJsonContains('teacher_roster', ['user_id' => $user->id])->exists();
    }

    /** On the roster at all (signed or not): may read this packet's Summary of Grading Sheet, nothing more. */
    public function isRosterTeacher(User $user, ScmPacket $packet): bool
    {
        return collect($packet->teacher_roster ?? [])->contains(fn ($e) => (int) ($e['user_id'] ?? 0) === (int) $user->id);
    }

    /** Tell each teacher (once) that a submitted packet's grading sheet is waiting for their signature. */
    public function notifyTeachers(ScmPacket $packet): void
    {
        try {
            $section = $packet->section;
            $label = 'Grade '.($section?->levelid ?? '').' '.($section?->sectionname ?? '').' Q'.$packet->quarter;
            $ids = collect($this->teacherRoster($packet))->where('signed', false)->pluck('user_id')->filter()->unique();
            foreach (User::whereIn('id', $ids)->get() as $u) {
                NotificationService::notifyUser($u, 'SCM Packet', "SCM-{$packet->id}", 'Summary of Grading Sheet waiting for your signature', route('approvals.inbox'), $label);
            }
        } catch (\Throwable) {
            // a failed notification must never undo the workflow step
        }
    }

    /** Tell each sign-off role holder (once) that a checked packet is waiting for them. */
    public function notifySigners(ScmPacket $packet): void
    {
        try {
            $section = $packet->section;
            $label = 'Grade '.($section?->levelid ?? '').' '.($section?->sectionname ?? '').' Q'.$packet->quarter;
            $ids = collect($this->roster($packet))->where('signed', false)->pluck('user_id')->filter()->unique();
            foreach (User::whereIn('id', $ids)->get() as $u) {
                NotificationService::notifyUser($u, 'SCM Packet', "SCM-{$packet->id}", 'Waiting for your signature', route('approvals.inbox'), $label);
            }
        } catch (\Throwable) {
            // a failed notification must never undo the workflow step
        }
    }

    /**
     * What the PDFs print: role → signature image + date + the signer's own formal name.
     *
     * @return array<string,array{image:?string,signed_at:string,name:string}>
     */
    public function printData(ScmPacket $packet): array
    {
        $out = [];
        $images = [];
        foreach ($this->current($packet) as $role => $sig) {
            if (! $sig->signer) {
                continue;
            }
            $images[$sig->signer_id] ??= $this->signatures->getSignatureDataUri($sig->signer);
            $out[$role] = [
                'image' => $images[$sig->signer_id], 'signed_at' => $sig->signed_at->toISOString(), 'name' => $this->names->formal($sig->signer),
            ];
        }

        return $out;
    }

    /** QR verification footer data for the packet's signatures of the current round (null when nothing is signed). */
    public function footer(ScmPacket $packet): ?array
    {
        $latest = $this->current($packet)->sortByDesc('signed_at')->first();
        if (! $latest) {
            return null;
        }
        $url = route('document.verify', $latest->verification_token);
        \App\Services\Signature\SignedPdfRegistry::tagToken($latest->verification_token);

        return [
            'qr' => base64_encode(\SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')->size(120)->margin(1)->generate($url)),
            'url' => $url, 'count' => $this->current($packet)->count(),
        ];
    }

    /** A signer sends a checked packet back to the adviser (a fresh signing round starts). */
    public function returnToAdviser(ScmPacket $packet, User $user, string $reason): void
    {
        app(ScmPacketService::class)->returnToDraft($packet, $user->id, $reason);
        try {
            $term = app(\App\Services\HomeroomAttendance\RosterService::class)->currentAcademicTerm($packet->schoolYear);
            $adviserId = app(\App\Services\FacultyLoading\AdvisoryScheduleScopeService::class)->adviserUserIdsBySection($term->id, [$packet->section_id])->get($packet->section_id);
            $adviser = $adviserId ? User::find($adviserId) : null;
            $adviser && NotificationService::notifyUser($adviser, 'SCM Packet', "SCM-{$packet->id}", 'Returned for revision', route('scm.packets.show', $packet), $reason);
        } catch (\Throwable) {
            // a failed notification must never undo the workflow step
        }
    }
}
