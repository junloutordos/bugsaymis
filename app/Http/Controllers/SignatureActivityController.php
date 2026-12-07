<?php

namespace App\Http\Controllers;

use App\Exports\SignatureActivityExport;
use App\Models\User;
use App\Services\Signature\SignatureActivityService;
use App\Services\SignatureCredentialService;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;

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

    public function pdf(Request $request)
    {
        return $this->pdfReport($request, $request->user());
    }

    public function pdfUser(Request $request, User $user)
    {
        $this->authoriseViewing($request, $user);

        return $this->pdfReport($request, $user);
    }

    public function xlsx(Request $request)
    {
        return $this->workbook($request, $request->user());
    }

    public function xlsxUser(Request $request, User $user)
    {
        $this->authoriseViewing($request, $user);

        return $this->workbook($request, $user);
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

    private function fileStem(User $subject, array $filters): string
    {
        $range = ($filters['from'] ?? null) || ($filters['to'] ?? null) ? '-'.($filters['from'] ?? 'start').'-to-'.($filters['to'] ?? now()->format('Y-m-d')) : '';

        return 'signature-activity-'.\Illuminate\Support\Str::slug($subject->name).$range.'-'.now()->format('Ymd');
    }

    /** A cell beginning = + - @ would run as a formula when the file is opened in a spreadsheet. */
    private function safe(mixed $v): string
    {
        return preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;
    }

    private function csv(Request $request, User $subject)
    {
        $filters = $this->filters($request);
        $query = $this->activity->query($subject, $filters);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads names with accents correctly
            fputcsv($out, SignatureActivityService::EXPORT_HEADINGS);
            $query->lazy(500)->each(fn ($e) => fputcsv($out, array_map($this->safe(...), $this->activity->exportRow($e))));
            fclose($out);
        }, $this->fileStem($subject, $filters).'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function workbook(Request $request, User $subject)
    {
        $filters = $this->filters($request);
        $query = $this->activity->query($subject, $filters);
        $rows = (function () use ($query) {
            foreach ($query->lazy(500) as $e) {
                yield $this->activity->exportRow($e);
            }
        })();

        return Excel::download(
            new SignatureActivityExport($rows, $subject->name, $this->summary($subject, $query), $this->activity->describeFilters($filters), $this->generatedBy($request)),
            $this->fileStem($subject, $filters).'.xlsx',
        );
    }

    /** The headline numbers for what the report covers, in the words of the page. */
    private function summary(User $subject, $query): array
    {
        $stats = $this->activity->stats($subject);

        return [
            'Uses in this report' => (clone $query)->count(),
            'Documents signed (all time)' => $stats['documents'],
            'Last used' => $stats['last_used_at'] ? Carbon::parse($stats['last_used_at'])->timezone('Asia/Manila')->format('M j, Y g:i A') : 'Never',
            'Signing status' => $stats['locked'] ? 'Locked' : 'Active',
        ];
    }

    private function generatedBy(Request $request): string
    {
        return $request->user()->name.', '.now('Asia/Manila')->format('F j, Y g:i A');
    }

    private function pdfReport(Request $request, User $subject)
    {
        $filters = $this->filters($request);
        $query = $this->activity->query($subject, $filters);
        $total = (clone $query)->count();
        $cap = SignatureActivityService::PDF_ROW_CAP;
        $rows = (clone $query)->limit($cap)->get()->map(fn ($e) => $this->activity->row($e) + ['when' => Carbon::parse($e->occurred_at)->timezone('Asia/Manila')->format('M j, Y g:i A')])->all();

        $headerPath = public_path('images/report_header_landscape.jpg');
        $footerPath = public_path('images/report_footer_landscape.jpg');
        $hInfo = @getimagesize($headerPath);
        $fInfo = @getimagesize($footerPath);
        $headerMm = $hInfo ? round(($hInfo[1] / $hInfo[0]) * 297) + 3 : 28;
        $footerMm = ($fInfo ? round(($fInfo[1] / $fInfo[0]) * 297) + 3 : 28) + 4;

        $html = view('signature.activity-report', [
            'subject' => $subject, 'rows' => $rows, 'total' => $total, 'cap' => $cap,
            'summary' => $this->summary($subject, $query), 'filters' => $this->activity->describeFilters($filters),
            'generatedBy' => $this->generatedBy($request), 'methods' => SignatureActivityService::METHOD_LABELS,
        ])->render();

        \App\Support\MemoryLimit::atLeast('256M');
        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'orientation' => 'L',
            'margin_left' => 0, 'margin_right' => 0, 'margin_top' => $headerMm, 'margin_bottom' => $footerMm,
            'margin_header' => 0, 'margin_footer' => 0, 'tempDir' => sys_get_temp_dir(),
        ]);
        $mpdf->SetTitle('Signature activity — '.$subject->name);
        $mpdf->SetHTMLHeader('<img src="'.$headerPath.'" style="width:100%; display:block;">');
        $mpdf->SetHTMLFooter(
            '<div style="width:100%;"><img src="'.$footerPath.'" style="width:100%; display:block;">'
            .'<div style="text-align:right; font-size:6.5pt; color:#94a3b8; padding:1mm 10mm 0;">Page {PAGENO} of {nbpg}</div></div>'
        );
        $mpdf->WriteHTML($html);
        $bytes = $mpdf->Output('', 'S');

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->fileStem($subject, $filters).'.pdf"',
            'Content-Length' => strlen($bytes),
        ]);
    }
}
