<?php

namespace App\Http\Controllers\ALP;

use App\Http\Controllers\Controller;
use App\Jobs\NotifyAlpNoticeJob;
use App\Models\ALP\AlpNotice;
use App\Models\ALP\AlpNoticeFile;
use App\Models\ALP\AlpProgramCycle;
use App\Services\ALP\AlpAccessService;
use App\Services\ALP\AlpFileService;
use App\Services\ALP\AlpNoticeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Models\FacultyLoading\SchoolYear;
use App\Services\ALP\AlpPdfService;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Staff side of ALP Notices: the coordinator posts, corrects and archives; viewers read. JSON for the cycle's Notices tab. */
class AlpNoticeController extends Controller
{
    public function __construct(
        private readonly AlpNoticeService $notices,
        private readonly AlpAccessService $access,
        private readonly AlpFileService $files,
    ) {}

    /** The audit register page: every notice the user may see, filterable. */
    public function register(Request $request)
    {
        $filters = $this->registerFilters($request);
        $schoolYears = SchoolYear::orderByDesc('name')->get(['id', 'name', 'is_current']);
        $filters['school_year_id'] ??= $schoolYears->firstWhere('is_current', true)?->id;

        $rows = $this->notices->register($request->user(), $filters);
        $clubs = \App\Models\ALP\AlpProgramCycle::with('program:id,code,name')->where('school_year_id', $filters['school_year_id'])->get()
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->program?->name])->sortBy('name')->values();

        return Inertia::render('CID/ALP/Notices', [
            'rows' => $rows->map(fn (AlpNotice $n) => $this->present($n))->values(),
            'filters' => $filters,
            'schoolYears' => $schoolYears,
            'clubs' => $clubs,
            'canPostToAll' => $this->notices->postsToAllClubs($request->user()),
            // Posting from here: every club the user may post to this school year, so the coordinator never has to open a club.
            'postableClubs' => $this->notices->postableClubs($request->user(), $filters['school_year_id'])
                ->map(fn ($c) => ['id' => $c->id, 'code' => $c->program?->code, 'name' => $c->program?->name])->sortBy('name')->values(),
            'canPost' => $this->notices->postableClubs($request->user(), $filters['school_year_id'])->isNotEmpty(),
        ]);
    }

    public function registerPdf(Request $request, AlpPdfService $pdf)
    {
        $filters = $this->registerFilters($request);
        $schoolYear = SchoolYear::find($filters['school_year_id'] ?? null) ?? SchoolYear::where('is_current', true)->first();
        $filters['school_year_id'] = $schoolYear?->id;
        $rows = $this->notices->register($request->user(), $filters);

        $label = collect([
            ! empty($filters['status']) ? ucfirst($filters['status']) : null,
            ! empty($filters['category']) ? str_replace('_', ' ', $filters['category']) : null,
            ! empty($filters['q']) ? '"'.$filters['q'].'"' : null,
            ! empty($filters['from']) || ! empty($filters['to']) ? ($filters['from'] ?? '…').' to '.($filters['to'] ?? '…') : null,
        ])->filter()->implode(', ');

        return response($pdf->noticesRegister($rows->map(fn (AlpNotice $n) => $this->present($n))->all(), $schoolYear?->name ?? '—', $label ?: null), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="ALP-Notices-Register-'.preg_replace('/[^A-Za-z0-9._-]/', '-', $schoolYear?->name ?? 'all').'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function registerFilters(Request $request): array
    {
        $data = $request->validate([
            'school_year_id' => ['nullable', 'integer'], 'cycle_id' => ['nullable', 'integer'],
            'category' => ['nullable', Rule::in(AlpNotice::CATEGORIES)], 'status' => ['nullable', Rule::in(['published', 'archived'])],
            'q' => ['nullable', 'string', 'max:100'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        return array_filter($data, fn ($v) => $v !== null && $v !== '');
    }

    /** All notices addressed to this club (published and archived), newest first. */
    public function index(Request $request, AlpProgramCycle $cycle): JsonResponse
    {
        $this->access->authorizeView($request->user(), $cycle);

        $notices = AlpNotice::whereHas('cycles', fn ($q) => $q->where('alp_program_cycles.id', $cycle->id))
            ->where('status', '<>', 'deleted')
            ->with(['files', 'cycles.program:id,code,name', 'creator:id,name'])
            ->orderByDesc('date_issued')->orderByDesc('id')->get();

        return response()->json([
            'notices' => $notices->map(fn (AlpNotice $n) => $this->present($n))->values(),
            'canPostToAll' => $this->notices->postsToAllClubs($request->user()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules($request) + [
            'school_year_id' => ['required', 'exists:school_years,id'],
            'audience' => ['required', Rule::in(['all', 'selected'])],
            'cycle_ids' => ['required_if:audience,selected', 'array'],
            'cycle_ids.*' => ['integer', 'exists:alp_program_cycles,id'],
            'record_only' => ['sometimes', 'boolean'],
        ], $this->messages());

        $notice = $this->notices->create($request->user(), $data, $data['cycle_ids'] ?? [], $data['files'] ?? []);

        // Members are pushed and emailed once, unless this is a historical memo being recorded.
        if (! $notice->record_only) {
            NotifyAlpNoticeJob::dispatch($notice->id)->afterCommit();
        }

        return response()->json(['notice' => $this->present($notice->load(['files', 'cycles.program:id,code,name', 'creator:id,name']))], 201);
    }

    public function update(Request $request, AlpNotice $notice): JsonResponse
    {
        $this->abortIfDeleted($notice);
        $data = $request->validate($this->rules($request, updating: true) + [
            'remove_file_ids' => ['sometimes', 'array'],
            'remove_file_ids.*' => ['integer'],
        ], $this->messages());

        $notice = $this->notices->update($notice, $request->user(), $data, $data['files'] ?? []);

        return response()->json(['notice' => $this->present($notice->load(['files', 'cycles.program:id,code,name', 'creator:id,name']))]);
    }

    public function destroy(Request $request, AlpNotice $notice): JsonResponse
    {
        $this->abortIfDeleted($notice);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']], ['reason.required' => 'Say why this notice is being deleted.']);

        $this->notices->delete($notice, $request->user(), $data['reason']);

        return response()->json(['deleted' => true]);
    }

    public function archive(Request $request, AlpNotice $notice): JsonResponse
    {
        $this->abortIfDeleted($notice);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']], ['reason.required' => 'Say why this notice is being archived.']);

        $notice = $this->notices->archive($notice, $request->user(), $data['reason']);

        return response()->json(['notice' => $this->present($notice->load(['files', 'cycles.program:id,code,name', 'creator:id,name']))]);
    }

    /** An attachment, streamed from the private bucket to staff who can view one of the notice's clubs. */
    public function file(Request $request, AlpNotice $notice, AlpNoticeFile $file)
    {
        $this->abortIfDeleted($notice);
        abort_unless((int) $file->alp_notice_id === (int) $notice->id && ! $file->removed_at, 404);
        $user = $request->user();
        abort_unless($notice->cycles->contains(fn (AlpProgramCycle $cycle) => $this->access->canView($user, $cycle)), 403);

        return $this->files->stream($file->file_id);
    }

    private function abortIfDeleted(AlpNotice $notice): void
    {
        abort_if($notice->status === 'deleted', 404);
    }

    private function present(AlpNotice $n): array
    {
        return $this->notices->present($n, 'alp.notices.files.show');
    }

    private function rules(Request $request, bool $updating = false): array
    {
        $required = $updating ? 'sometimes' : 'required';
        $category = $request->input('category', $updating ? optional($request->route('notice'))->category : null);
        $suspending = in_array($category, AlpNotice::SUSPENDING, true);

        return [
            'category' => [$required, Rule::in(AlpNotice::CATEGORIES)],
            'title' => [$required, 'string', 'min:3', 'max:200'],
            'body' => ['nullable', 'string', 'max:20000'],
            'memo_no' => [in_array($category, ['memo', 'class_suspension'], true) && ! $updating ? 'required' : 'nullable', 'string', 'max:80'],
            'issued_by' => ['nullable', 'string', 'max:200'],
            'date_issued' => [$required, 'date', 'before_or_equal:today'],
            'effective_from' => [$suspending && ! $updating ? 'required' : 'nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'files' => ['sometimes', 'array', 'max:5'],
            'files.*.name' => ['required', 'string', 'max:200'],
            'files.*.data' => ['required', 'string', 'max:14000000'],
        ];
    }

    private function messages(): array
    {
        return [
            'effective_from.required' => 'Say the first date this notice takes effect.',
            'effective_to.after_or_equal' => 'The last date cannot be before the first date.',
            'memo_no.required' => 'Enter the memo number so the notice can be traced to its memo.',
            'date_issued.before_or_equal' => 'The date issued cannot be in the future.',
            'cycle_ids.required_if' => 'Choose at least one ALP club, or post to all clubs.',
            'files.max' => 'Attach at most 5 files to one notice.',
        ];
    }
}
