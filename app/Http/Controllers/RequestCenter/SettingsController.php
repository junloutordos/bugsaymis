<?php

namespace App\Http\Controllers\RequestCenter;

use App\Http\Controllers\Controller;
use App\Models\RequestCenter\DocumentType;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Line;
use App\Models\RequestCenter\Setting;
use App\Models\RequestCenter\Window;
use App\Models\Role;
use App\Services\Policy\PolicyService;
use App\Services\RequestCenter\CatalogueService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Requestable documents, fees, processing days, workflows and general settings. */
class SettingsController extends Controller
{
    public function __construct(private CatalogueService $catalogue) {}

    public function index()
    {
        return Inertia::render('RequestCenter/Settings/Index', [
            'types' => DocumentType::with('steps')->orderBy('id')->get(),
            'roles' => Role::orderBy('name')->pluck('name'),
            'general' => [
                'public_enabled' => Setting::get('public_enabled') === '1',
                'privacy_notice' => Setting::get('privacy_notice'),
                'claim_location' => Setting::get('claim_location'),
            ],
            'sequences' => DB::table('rc_sequences')->pluck('next_seq', 'series'),
            'lines' => Line::orderBy('id')->get(['id', 'name', 'prefix', 'description', 'is_active']),
            'windows' => Window::orderBy('id')->get(['id', 'line_id', 'name', 'role_name', 'is_active']),
            'displayUrl' => route('request-center.display', Setting::get('display_key')),
        ]);
    }

    public function store(Request $request)
    {
        $this->save($request, null);

        return back()->with('success', 'Document added.');
    }

    public function update(Request $request, DocumentType $type)
    {
        $this->save($request, $type);

        return back()->with('success', 'Saved.');
    }

    public function general(Request $request)
    {
        $data = $request->validate([
            'public_enabled' => ['required', 'boolean'],
            'privacy_notice' => ['nullable', 'string', 'max:8000'],
            'claim_location' => ['required', 'string', 'max:255'],
        ]);
        if ($data['public_enabled'] && blank($data['privacy_notice'] ?? null) && ! app(PolicyService::class)->latest('privacy_notice')) {
            throw ValidationException::withMessages(['privacy_notice' => 'Publish the Atlas Privacy Notice, or enter a notice here, before opening the public form.']);
        }
        Setting::put('public_enabled', $data['public_enabled'] ? '1' : '0');
        Setting::put('privacy_notice', $data['privacy_notice'] ?? '');
        Setting::put('claim_location', $data['claim_location']);

        return back()->with('success', 'Saved.');
    }

    public function sequences(Request $request)
    {
        $data = $request->validate(['A' => ['required', 'integer', 'min:1'], 'S' => ['required', 'integer', 'min:1'], 'I' => ['required', 'integer', 'min:1']]);

        foreach ($data as $series => $next) {
            $highest = (int) RecordRequest::where('series', $series)->pluck('number')->map(fn ($n) => (int) substr(strrchr($n, '-'), 1))->max();
            if ($next <= $highest) {
                throw ValidationException::withMessages([$series => "{$series} numbers already reach {$highest}."]);
            }
        }
        foreach ($data as $series => $next) {
            DB::table('rc_sequences')->where('series', $series)->update(['next_seq' => $next, 'updated_at' => now()]);
        }

        return back()->with('success', 'Numbering saved.');
    }

    public function window(Request $request, ?Window $window = null)
    {
        $data = $request->validate([
            'line_id' => ['required', 'exists:rc_lines,id'],
            'name' => ['required', 'string', 'max:60'],
            'role_name' => ['required', 'string', 'exists:roles,name'],
            'is_active' => ['required', 'boolean'],
        ]);
        $window ? $window->update($data) : Window::create($data);

        return back()->with('success', 'Window saved.');
    }

    public function line(Request $request, ?Line $line = null)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'prefix' => ['required', 'alpha', 'max:3', Rule::unique('rc_lines', 'prefix')->ignore($line?->id)],
            'description' => ['nullable', 'string', 'max:120'],
            'is_active' => ['required', 'boolean'],
        ]);
        $data['prefix'] = strtoupper($data['prefix']);
        $line ? $line->update($data) : Line::create($data);

        return back()->with('success', 'Line saved.');
    }

    public function newDisplayKey()
    {
        Setting::put('display_key', Str::random(32));

        return back()->with('success', 'New display address made. Open it again on the screen.');
    }

    private function save(Request $request, ?DocumentType $type): void
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('rc_document_types', 'code')->ignore($type?->id)],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'audiences' => ['required', 'array', 'min:1'],
            'audiences.*' => ['in:alumni,student,personnel'],
            'fee' => ['required', 'numeric', 'min:0', 'max:100000'],
            'fee_unit' => ['required', 'in:flat,per_page'],
            'arta_class' => ['required', 'in:simple,complex,highly_technical'],
            'processing_days' => ['required', 'integer', 'min:1'],
            'release_mode' => ['nullable', 'string'],
            'requirements' => ['present', 'array', 'max:6'],
            'requirements.*.key' => ['required', 'string', 'max:40'],
            'requirements.*.label' => ['required', 'string', 'max:120'],
            'requirements.*.required' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'steps' => ['required', 'array', 'min:1', 'max:12'],
            'steps.*.name' => ['required', 'string', 'max:120'],
            'steps.*.kind' => ['required', 'in:review,order_of_payment,payment,task,prepare,release'],
            'steps.*.role_name' => ['required', 'string', 'exists:roles,name'],
            'steps.*.target_minutes' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $this->catalogue->save($type, $data, $data['steps'], $request->user());
    }
}
