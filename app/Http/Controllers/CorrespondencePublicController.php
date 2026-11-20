<?php

namespace App\Http\Controllers;

use App\Models\Correspondence\CorrespondenceRecipient;
use App\Services\Correspondence\CorrespondenceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/**
 * The parent/guardian's side: a personal link from the notice email, a date-of-birth
 * check, then the letter. No account or app needed. Every outcome that is not "ready"
 * looks the same from the outside, so a link cannot be probed.
 */
class CorrespondencePublicController extends Controller
{
    private const SESSION_KEY    = 'correspondence_verified';
    private const SESSION_MINUTES = 30;

    public function __construct(private CorrespondenceService $svc) {}

    private function resolve(string $token): ?CorrespondenceRecipient
    {
        $r = CorrespondenceRecipient::findByToken($token);

        return $r && $r->isUsable() ? $r->loadMissing('correspondence') : null;
    }

    private function isVerified(Request $request, CorrespondenceRecipient $r): bool
    {
        $at = $request->session()->get(self::SESSION_KEY . '.' . $r->id);

        return $at && now()->timestamp - $at < self::SESSION_MINUTES * 60;
    }

    private function invalid()
    {
        return Inertia::render('Correspondence/Public', ['state' => 'invalid']);
    }

    public function show(Request $request, string $token)
    {
        $r = $this->resolve($token);
        if (! $r) {
            return $this->invalid();
        }

        if (! $this->isVerified($request, $r)) {
            return Inertia::render('Correspondence/Public', [
                'state'    => 'verify',
                'token'    => $token,
                'attempts' => CorrespondenceRecipient::MAX_FAILED_ATTEMPTS - $r->failed_attempts,
            ]);
        }

        $c    = $r->correspondence;
        $s    = DB::table('students')->where('id', $c->student_id)->first(['lastname', 'firstname', 'middlename']);
        $name = $s ? mb_strtoupper(trim("{$s->lastname}, {$s->firstname}" . ($s->middlename ? " {$s->middlename}" : ''))) : null;

        return Inertia::render('Correspondence/Public', [
            'state'    => 'ready',
            'token'    => $token,
            'letter'   => [
                'reference_no' => $c->reference_no,
                'type'         => $c->type,
                'subject'      => $c->subject,
                'student_name' => $name,
                'released_at'  => $c->released_at,
                'acknowledged_at' => $r->acknowledged_at,
                'file_url'     => route('correspondence.public.file', $token),
            ],
        ]);
    }

    public function verify(Request $request, string $token)
    {
        $r = $this->resolve($token);
        if (! $r) {
            return $this->invalid();
        }

        $v   = $request->validate(['birthday' => ['required', 'date']]);
        $dob = $this->svc->studentBirthday($r->correspondence->student_id);

        if (! $dob) {
            return Inertia::render('Correspondence/Public', ['state' => 'unverifiable']);
        }

        if (\Carbon\Carbon::parse($v['birthday'])->toDateString() !== $dob->toDateString()) {
            $attempts = $r->failed_attempts + 1;
            $locked   = $attempts >= CorrespondenceRecipient::MAX_FAILED_ATTEMPTS;

            CorrespondenceRecipient::withoutEvents(fn () => $r->update([
                'failed_attempts' => $attempts,
                'locked_at'       => $locked ? now() : null,
            ]));
            $this->svc->log($r->correspondence_id, $locked ? 'link_locked' : 'verify_failed', null, $r->id, [], $request->ip());

            if ($locked) {
                return $this->invalid();
            }

            return back()->withErrors(['birthday' => 'That date of birth does not match our records.']);
        }

        $request->session()->put(self::SESSION_KEY . '.' . $r->id, now()->timestamp);

        CorrespondenceRecipient::withoutEvents(fn () => $r->update([
            'failed_attempts'   => 0,
            'first_accessed_at' => $r->first_accessed_at ?? now(),
            'last_accessed_at'  => now(),
            'access_count'      => $r->access_count + 1,
        ]));
        $this->svc->log($r->correspondence_id, 'opened', null, $r->id, [], $request->ip());

        return redirect()->route('correspondence.public.show', $token);
    }

    public function file(Request $request, string $token)
    {
        $r = $this->resolve($token);
        abort_unless($r && $this->isVerified($request, $r), 404);

        $c = $r->correspondence;
        abort_unless(Storage::disk('s3')->exists($c->file_path), 404);

        $this->svc->log($c->id, 'file_viewed', null, $r->id, [], $request->ip());

        return response(Storage::disk('s3')->get($c->file_path), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $c->reference_no . '.pdf"',
            'Cache-Control'       => 'private, no-store, max-age=0',
            'X-Robots-Tag'        => 'noindex, nofollow',
        ]);
    }

    public function acknowledge(Request $request, string $token)
    {
        $r = $this->resolve($token);
        if (! $r || ! $this->isVerified($request, $r)) {
            return $this->invalid();
        }

        if (! $r->acknowledged_at) {
            CorrespondenceRecipient::withoutEvents(fn () => $r->update(['acknowledged_at' => now()]));
            $this->svc->log($r->correspondence_id, 'acknowledged', null, $r->id, [], $request->ip());
        }

        return redirect()->route('correspondence.public.show', $token);
    }
}
