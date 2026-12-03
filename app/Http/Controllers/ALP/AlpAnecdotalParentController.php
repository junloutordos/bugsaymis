<?php

namespace App\Http\Controllers\ALP;

use App\Http\Controllers\Controller;
use App\Models\ALP\AlpAnecdotalReport;
use App\Services\ALP\AlpAnecdotalService;
use App\Services\Correspondence\CorrespondenceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The parent/guardian's side of an anecdotal report: personal link, date-of-birth check, read, sign by typed name.
 * No account needed. Every unusable link looks the same from outside.
 */
class AlpAnecdotalParentController extends Controller
{
    private const SESSION_KEY = 'alp_anecdotal_verified';

    public function __construct(private readonly AlpAnecdotalService $reports) {}

    public function show(Request $request, string $token)
    {
        $report = $this->reports->findByToken($token);
        if (! $report) {
            return $this->page('invalid');
        }
        if (! $this->verified($request, $report)) {
            return $this->page('verify', ['token' => $token]);
        }

        return $this->page('ready', ['token' => $token, 'report' => [
            'student_name' => $report->membership->student?->full_name,
            'program' => $report->cycle->program->name,
            'school_year' => $report->cycle->schoolYear->name,
            'quarter' => $report->quarter,
            'adviser' => $report->cycle->adviser?->name,
            'narrative' => $report->narrative,
            'signed_by' => $report->parent_name,
        ]]);
    }

    public function verify(Request $request, string $token, CorrespondenceService $parents)
    {
        $report = $this->reports->findByToken($token);
        if (! $report) {
            return $this->page('invalid');
        }
        $data = $request->validate(['birthday' => 'required|date']);
        $birthday = $parents->studentBirthday((int) $report->membership->student_id);

        if (! $birthday || Carbon::parse($data['birthday'])->toDateString() !== $birthday->toDateString()) {
            $report->increment('failed_attempts');

            return back()->withErrors(['birthday' => 'That date of birth does not match our records.']);
        }
        $report->update(['failed_attempts' => 0]);
        // Keyed by the token too, so a re-sent link asks again.
        $request->session()->put(self::SESSION_KEY.'.'.$report->id, $report->token_hash);

        return redirect()->route('alp.anecdotal.parent.show', $token);
    }

    public function sign(Request $request, string $token)
    {
        $report = $this->reports->findByToken($token);
        if (! $report || ! $this->verified($request, $report)) {
            return $this->page('invalid');
        }
        $data = $request->validate([
            'name' => 'required|string|min:3|max:150', 'relationship' => 'required|in:Mother,Father,Guardian', 'confirm' => 'accepted',
        ]);
        $this->reports->parentSign($report, trim($data['name']), $data['relationship'], $request->ip());

        return redirect()->route('alp.anecdotal.parent.show', $token);
    }

    private function verified(Request $request, AlpAnecdotalReport $report): bool
    {
        return $request->session()->get(self::SESSION_KEY.'.'.$report->id) === $report->token_hash;
    }

    private function page(string $state, array $props = [])
    {
        return Inertia::render('ALP/AnecdotalParent', ['state' => $state] + $props);
    }
}
