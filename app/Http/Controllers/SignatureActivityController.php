<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Signature\SignatureActivityService;
use App\Services\SignatureCredentialService;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SignatureActivityController extends Controller
{
    public function __construct(private SignatureActivityService $activity) {}

    public function index(Request $request)
    {
        return $this->page($request, $request->user());
    }

    public function user(Request $request, User $user)
    {
        $this->authoriseViewing($request, $user);

        return $this->page($request, $user);
    }

    public function export(Request $request)
    {
        return $this->csv($request, $request->user());
    }

    public function exportUser(Request $request, User $user)
    {
        $this->authoriseViewing($request, $user);

        return $this->csv($request, $user);
    }

    /** "This wasn't me": locks the signed-in person's own signing, never anyone else's. */
    public function lock(Request $request, SignatureCredentialService $credentials)
    {
        $credentials->lock($request->user());

        return back()->with('success', 'Your digital signing is locked. Unlock it from Profile → Digital Signature after verifying it is you.');
    }

    /** Administrators only, and every look at someone else's activity is written to the audit log. */
    private function authoriseViewing(Request $request, User $user): void
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        if ($user->id !== $request->user()->id) {
            AuditLogger::log(['action' => 'signature.activity.viewed', 'auditable_type' => User::class, 'auditable_id' => $user->id]);
        }
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'q' => 'nullable|string|max:100',
            'module' => 'nullable|string|max:80',
            'method' => 'nullable|in:pin,passkey,none,automatic,not_recorded',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
    }

    private function page(Request $request, User $subject)
    {
        $filters = $this->filters($request);
        $isAdmin = $request->user()->isSuperAdmin();

        return Inertia::render('Signature/Activity', [
            'events' => $this->activity->query($subject, $filters)->paginate(25)->withQueryString()->through(fn ($e) => $this->activity->row($e)),
            'stats' => $this->activity->stats($subject),
            'filters' => (object) $filters,
            'modules' => $this->activity->modules($subject),
            'subject' => ['id' => $subject->id, 'name' => $subject->name],
            'isOwn' => $subject->id === $request->user()->id,
            // While "viewing as" someone, their signing cannot be locked.
            'canLock' => $subject->id === $request->user()->id && ! app(\App\Services\Impersonation\ImpersonationService::class)->isActive($request),
            'people' => $isAdmin ? User::employees()->orderBy('name')->get(['id', 'name']) : [],
        ]);
    }

    private function csv(Request $request, User $subject)
    {
        $query = $this->activity->query($subject, $this->filters($request));
        // A cell beginning = + - @ would run as a formula when the file is opened in a spreadsheet.
        $safe = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;

        return response()->streamDownload(function () use ($query, $safe) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date and time (Manila)', 'Document', 'Module', 'Method', 'Device', 'IP address', 'Verification link']);
            $query->lazy(500)->each(function ($e) use ($out, $safe) {
                $r = $this->activity->row($e);
                fputcsv($out, array_map($safe, [
                    Carbon::parse($r['occurred_at'])->timezone('Asia/Manila')->format('Y-m-d H:i'),
                    $r['document_title'] ?? '', $r['module'], str_replace('_', ' ', $r['method']), $r['device'], $r['ip_address'] ?? '', $r['verify_url'] ?? '',
                ]));
            });
            fclose($out);
        }, 'signature-activity-'.$subject->id.'-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv']);
    }
}
