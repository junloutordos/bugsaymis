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
use Illuminate\Validation\Rule;

/** Staff side of ALP Notices: the coordinator posts, corrects and archives; viewers read. JSON for the cycle's Notices tab. */
class AlpNoticeController extends Controller
{
    public function __construct(
        private readonly AlpNoticeService $notices,
        private readonly AlpAccessService $access,
        private readonly AlpFileService $files,
    ) {}

    /** All notices addressed to this club (published and archived), newest first. */
    public function index(Request $request, AlpProgramCycle $cycle): JsonResponse
    {
        $this->access->authorizeView($request->user(), $cycle);

        $notices = AlpNotice::whereHas('cycles', fn ($q) => $q->where('alp_program_cycles.id', $cycle->id))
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
        $data = $request->validate($this->rules($request, updating: true), $this->messages());

        $notice = $this->notices->update($notice, $request->user(), $data, $data['files'] ?? []);

        return response()->json(['notice' => $this->present($notice->load(['files', 'cycles.program:id,code,name', 'creator:id,name']))]);
    }

    public function archive(Request $request, AlpNotice $notice): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']], ['reason.required' => 'Say why this notice is being archived.']);

        $notice = $this->notices->archive($notice, $request->user(), $data['reason']);

        return response()->json(['notice' => $this->present($notice->load(['files', 'cycles.program:id,code,name', 'creator:id,name']))]);
    }

    /** An attachment, streamed from the private bucket to staff who can view one of the notice's clubs. */
    public function file(Request $request, AlpNotice $notice, AlpNoticeFile $file)
    {
        abort_unless((int) $file->alp_notice_id === (int) $notice->id, 404);
        $user = $request->user();
        abort_unless($notice->cycles->contains(fn (AlpProgramCycle $cycle) => $this->access->canView($user, $cycle)), 403);

        return $this->files->stream($file->file_id);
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

    private function present(AlpNotice $n): array
    {
        return [
            'id' => $n->id,
            'category' => $n->category,
            'title' => $n->title,
            'body' => $n->body,
            'memo_no' => $n->memo_no,
            'issued_by' => $n->issued_by,
            'date_issued' => $n->date_issued?->toDateString(),
            'effective_from' => $n->effective_from?->toDateString(),
            'effective_to' => $n->effective_to?->toDateString(),
            'audience' => $n->audience,
            'status' => $n->status,
            'record_only' => $n->record_only,
            'published_at' => $n->published_at?->toIso8601String(),
            'notified_at' => $n->notified_at?->toIso8601String(),
            'created_by' => $n->creator?->name,
            'archived_at' => $n->archived_at?->toIso8601String(),
            'archive_reason' => $n->archive_reason,
            'clubs' => $n->cycles->map(fn ($c) => ['id' => $c->id, 'code' => $c->program?->code, 'name' => $c->program?->name])->values(),
            'files' => $n->files->map(fn (AlpNoticeFile $f) => [
                'id' => $f->id, 'name' => $f->original_name, 'mime' => $f->mime, 'size' => $f->size,
                'url' => route('alp.notices.files.show', [$n->id, $f->id]),
            ])->values(),
        ];
    }
}
