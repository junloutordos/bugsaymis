<?php

namespace App\Http\Controllers\Policy;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsurePolicyAccepted;
use App\Models\Policy\PolicyAcceptance;
use App\Models\Policy\PolicyVersion;
use App\Services\Policy\PolicyActor;
use App\Services\Policy\PolicyContent;
use App\Services\Policy\PolicyService;
use App\Services\Policy\PolicySubject;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** The agreement screen and the "my choices" page, for both employees and the Student Portal. */
class PolicyReviewController extends Controller
{
    public function __construct(
        private PolicyService $policies,
        private PolicyContent $content,
        private PolicyActor $actor,
    ) {}

    public function show(Request $request)
    {
        $subject = $this->subject($request);
        $pending = $this->policies->pending($subject);

        if (! $pending) {
            return redirect()->to($this->home($subject));
        }

        $versions = PolicyVersion::findMany(array_column($pending, 'version_id'))->keyBy('document_key');
        $seenBefore = PolicyAcceptance::query()
            ->where('subject_type', $subject->type)->where('subject_key', $subject->key)
            ->with('version:id,document_key')->get()
            ->pluck('version.document_key')->all();

        $documents = collect(array_keys($pending))->map(fn ($key) => [
            'key' => $key,
            'action' => config("policies.documents.{$key}.action"),
            'title' => $versions[$key]->title,
            'version' => $versions[$key]->version,
            'version_id' => $versions[$key]->id,
            'published_at' => $versions[$key]->published_at->toDateString(),
            'html' => $this->content->html($versions[$key]->body),
            'updated' => in_array($key, $seenBefore, true),
        ])->values();

        $choices = $this->policies->choicesFor($subject);
        $answered = $this->policies->currentConsents($subject);
        // Only ask choices not answered before; the rest are changed on the choices page.
        $choices['items'] = array_values(array_filter($choices['items'], fn ($i) => ! array_key_exists($i['purpose'], $answered)));

        return Inertia::render('Policies/Review', [
            'portal' => $subject->type,
            'documents' => $documents,
            'choices' => $choices,
            'mandatory' => $this->policies->isMandatory($pending),
            'deadline' => $this->policies->deadline($pending),
            'readOnly' => $this->actor->isSomeoneElse($request),
            'minor' => $subject->isMinor(),
        ]);
    }

    public function accept(Request $request)
    {
        $subject = $this->subject($request);
        $this->refuseForSomeoneElse($request);

        $data = $request->validate([
            'version_ids' => ['required', 'array'],
            'version_ids.*' => ['integer'],
            'read' => ['boolean'],
            'agree' => ['boolean'],
            'choices' => ['array'],
        ]);

        $pending = $this->policies->pending($subject);
        $expected = collect($pending)->pluck('version_id')->sort()->values()->all();

        if (collect($data['version_ids'])->map(fn ($id) => (int) $id)->sort()->values()->all() !== $expected) {
            throw ValidationException::withMessages(['version_ids' => 'These documents were just updated. Please read them again.']);
        }

        foreach (array_keys($pending) as $key) {
            $action = config("policies.documents.{$key}.action");

            if (! ($data[$action] ?? false)) {
                throw ValidationException::withMessages([
                    $action => $action === 'agree' ? 'Please tick that you agree to the Terms of Use.' : 'Please tick that you have read the notice.',
                ]);
            }
        }

        $this->policies->accept($subject, $expected, $request->ip(), $request->userAgent());
        $this->policies->saveChoices($subject, $data['choices'] ?? [], $request->ip());

        return redirect()->to($request->session()->pull(EnsurePolicyAccepted::SESSION_INTENDED, $this->home($subject)))
            ->with('success', 'Thank you. Your response was recorded.');
    }

    public function later(Request $request)
    {
        $subject = $this->subject($request);
        $pending = $this->policies->pending($subject);
        abort_if($this->policies->isMandatory($pending), 403, 'This can no longer be postponed.');

        $this->policies->snooze($subject);

        return redirect()->to($request->session()->pull(EnsurePolicyAccepted::SESSION_INTENDED, $this->home($subject)));
    }

    public function choices(Request $request)
    {
        $subject = $this->subject($request);

        $history = PolicyAcceptance::query()
            ->where('subject_type', $subject->type)->where('subject_key', $subject->key)
            ->with('version:id,document_key,title,version')
            ->orderByDesc('accepted_at')->orderByDesc('id')->get()
            ->map(fn ($a) => [
                'title' => $a->version->title,
                'version' => $a->version->version,
                'accepted_at' => $a->accepted_at->toIso8601String(),
            ]);

        return Inertia::render($subject->isStudent() ? 'StudentPortal/PrivacyChoices' : 'Policies/Choices', [
            'choices' => $this->policies->choicesFor($subject),
            'history' => $history,
            'readOnly' => $this->actor->isSomeoneElse($request),
            'minor' => $subject->isMinor(),
        ]);
    }

    public function saveChoices(Request $request)
    {
        $subject = $this->subject($request);
        $this->refuseForSomeoneElse($request);

        $data = $request->validate(['choices' => ['present', 'array']]);
        $this->policies->saveChoices($subject, $data['choices'], $request->ip());

        return back()->with('success', 'Your choices were saved.');
    }

    private function subject(Request $request): PolicySubject
    {
        return PolicySubject::fromRequest($request) ?? abort(403);
    }

    private function refuseForSomeoneElse(Request $request): void
    {
        abort_if($this->actor->isSomeoneElse($request), 403, 'Only the account owner can answer this.');
    }

    private function home(PolicySubject $subject): string
    {
        return route($subject->isStudent() ? 'student-portal.dashboard' : 'dashboard');
    }
}
