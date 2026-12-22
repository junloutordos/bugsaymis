<?php

namespace App\Http\Controllers\IPCRV2;

use App\Http\Controllers\Controller;
use App\Services\IPCRV2\Rating\RowRatingSettings;
use App\Services\SystemSettings;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\IPCRV2\IpcrRaterRule;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkDistributionPlan;
use App\Services\AuditLogger;
use App\Services\IPCRV2\Rating\LegacyRaterText;
use App\Services\IPCRV2\Rating\RaterResolver;
use App\Services\IPCRV2\Rating\RaterRuleWriter;
use App\Services\IPCRV2\Rating\RatingChainOverview;
use App\Services\IPCRV2\Rating\RowSourceBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** HR's view of who rates whom. It changes rules only; no IPCR, score or rating right is touched. */
class RatingChainController extends Controller
{
    /** Old free-text "Rated By" values that clearly mean one thing. Anything else is left for HR to choose. */
    private const SUGGESTIONS = [
        'division chief' => ['supervisor', null],
        'immediate head' => ['supervisor', null],
        'immediate heade' => ['supervisor', null],
        'immediste head' => ['supervisor', null],
        'unit head' => ['supervisor', null],
        'academic unit head' => ['academic_unit_head', null],
        'committee head' => ['committee_chair', null],
        'committee chair' => ['committee_chair', null],
        'campus director' => ['campus_director', null],
        'ocd' => ['campus_director', null],
        'fad chief' => ['role', 'FAD Chief'],
    ];

    public function index(RatingChainOverview $overview)
    {
        $term = $this->currentTerm();

        return Inertia::render('IPCRV2/RatingChain/Index', [
            'term' => $term ? ['id' => $term->id, 'label' => trim($term->name . ' ' . ($term->schoolYear?->name ?? ''))] : null,
            'nodes' => $term ? $overview->nodes($term) : [],
            'health' => $term ? $overview->health($term) : null,
            'rules' => $this->rules(),
            'options' => $this->options(),
            'legacyRaters' => $this->legacyRaters(),
            'rowRaterSettings' => $this->rowRaterSettings(),
        ]);
    }

    private function rowRaterSettings(): array
    {
        $settings = app(RowRatingSettings::class);

        return [
            'enabled' => $settings->enabled(),
            'require_all_rows' => $settings->requireAllRows(),
            'allow_na' => $settings->allowNa(),
            'reminder_days' => $settings->reminderDays(),
        ];
    }

    public function saveSettings(Request $request, SystemSettings $store)
    {
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'require_all_rows' => 'required|boolean',
            'allow_na' => 'required|boolean',
            'reminder_days' => 'required|integer|min:0|max:30',
        ]);

        $store->setMany([
            'ipcr.row_raters_enabled' => (bool) $data['enabled'],
            'ipcr.require_all_rows_rated' => (bool) $data['require_all_rows'],
            'ipcr.allow_not_applicable' => (bool) $data['allow_na'],
            'ipcr.rating_reminder_days' => (int) $data['reminder_days'],
        ], $request->user(), RowRatingSettings::GROUP);

        return back()->with('success', 'Row rater settings saved.');
    }

    public function check(User $user, RowSourceBuilder $builder, RaterResolver $resolver)
    {
        $term = $this->currentTerm();
        $sources = $term ? $builder->forPerson($user, $term) : collect();
        $indicators = WorkDistributionPlan::whereIn('id', $sources->pluck('planId')->filter())->pluck('success_indicator', 'id');

        return response()->json([
            'rows' => $sources->map(function ($source) use ($resolver, $user, $term, $indicators) {
                $result = $resolver->resolve($user, $source, $term);

                return [
                    'label' => $source->label,
                    'kind' => $source->kind,
                    'indicator' => $source->planId ? $indicators->get($source->planId) : null,
                    'rater_name' => $result->rater?->name,
                    'reason' => $result->reason,
                    'flags' => $result->flags,
                ];
            })->values(),
        ]);
    }

    public function saveRule(Request $request)
    {
        $data = $request->validate([
            'match_type' => ['required', Rule::in(IpcrRaterRule::MATCH_TYPES)],
            'match_id' => ['nullable', 'integer', 'min:0'],
            'covers_teaching' => ['boolean'],
            'is_active' => ['boolean'],
            'is_new' => ['boolean'],
            ...IpcrRaterRule::raterValidation($request->input('rater_type')),
        ]);

        $matchId = $this->assertMatchExists($data['match_type'], (int) ($data['match_id'] ?? 0));

        if (($data['is_new'] ?? false) && IpcrRaterRule::where('match_type', $data['match_type'])->where('match_id', $matchId)->exists()) {
            throw ValidationException::withMessages(['match_type' => 'A rule for this already exists. Change it from the Rules tab.']);
        }

        app(RaterRuleWriter::class)->save(
            ['match_type' => $data['match_type'], 'match_id' => $matchId],
            [
                'rater_type' => $data['rater_type'],
                'rater_ref' => IpcrRaterRule::reference($data),
                'covers_teaching' => (bool) ($data['covers_teaching'] ?? false),
                'is_active' => (bool) ($data['is_active'] ?? true),
            ],
        );

        return back()->with('success', 'Rating rule saved.');
    }

    public function destroyRule(IpcrRaterRule $rule)
    {
        app(RaterRuleWriter::class)->remove($rule);

        return back()->with('success', 'Rating rule removed.');
    }

    public function mapLegacy(Request $request)
    {
        $data = $request->validate([
            'rated_by' => ['required', 'string', 'max:255'],
            ...IpcrRaterRule::raterValidation($request->input('rater_type')),
        ]);

        $count = DB::transaction(function () use ($data) {
            $key = LegacyRaterText::key($data['rated_by']);
            $plans = LegacyRaterText::unmapped()->filter(fn ($plan) => LegacyRaterText::key($plan->text) === $key)->pluck('id');
            foreach ($plans as $planId) {
                IpcrRaterRule::create(['match_type' => 'work_plan', 'match_id' => $planId, 'rater_type' => $data['rater_type'], 'rater_ref' => IpcrRaterRule::reference($data)]);
            }

            return $plans->count();
        });
        $this->audit('ipcr.rater_rule.mapped', 0, ['rated_by' => $data['rated_by'], 'rater_type' => $data['rater_type'], 'plans' => $count]);

        return back()->with('success', "Rater set on {$count} work plan(s).");
    }

    private function currentTerm(): ?AcademicTerm
    {
        return AcademicTerm::with('schoolYear')->where('is_current', true)->orderByDesc('id')->first();
    }

    private function assertMatchExists(string $matchType, int $matchId): int
    {
        $table = match ($matchType) {
            'designation' => 'designations',
            'designation_category' => 'designation_categories',
            'work_plan' => 'work_distribution_plans',
            default => null,
        };
        if ($table === null) {
            return 0;
        }
        validator(['match_id' => $matchId], ['match_id' => [Rule::exists($table, 'id')]])->validate();

        return $matchId;
    }

    private function rules(): array
    {
        $designations = Designation::pluck('name', 'id');
        $categories = DesignationCategory::pluck('name', 'id');
        $rules = IpcrRaterRule::all();
        $plans = WorkDistributionPlan::whereIn('id', $rules->where('match_type', 'work_plan')->pluck('match_id'))->pluck('success_indicator', 'id');
        $users = User::whereIn('id', $rules->where('rater_type', 'user')->pluck('rater_ref'))->pluck('name', 'id');

        return $rules->map(fn (IpcrRaterRule $rule) => [
            ...$rule->only(['id', 'match_type', 'match_id', 'rater_type', 'rater_ref', 'covers_teaching', 'is_active']),
            'match_label' => match ($rule->match_type) {
                'designation' => $designations->get($rule->match_id, 'Removed designation'),
                'designation_category' => $categories->get($rule->match_id, 'Removed category'),
                'work_plan' => Str::limit($plans->get($rule->match_id) ?? 'Removed work plan', 90),
                'teaching' => 'Teaching load',
                'research' => 'Research load',
                'committee_chair' => 'Committee chairs',
                default => 'Committee members',
            },
            'rater_label' => match ($rule->rater_type) {
                'supervisor' => 'Primary supervisor',
                'academic_unit_head' => "The ratee's Academic Unit Head",
                'committee_chair' => "The committee's chair",
                'campus_director' => 'Campus Director',
                'designation' => $designations->get((int) $rule->rater_ref, 'Removed designation'),
                'user' => $users->get((int) $rule->rater_ref, 'Removed user'),
                default => $rule->rater_ref,
            },
        ])->sortBy([['match_type', 'asc'], ['match_label', 'asc']])->values()->all();
    }

    private function options(): array
    {
        return [
            'designations' => Designation::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'categories' => DesignationCategory::orderBy('name')->get(['id', 'name']),
            'roles' => Role::whereNotIn('name', ['Student', 'Parent'])->orderBy('name')->pluck('name'),
            'users' => User::employees()->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name']),
        ];
    }

    private function legacyRaters(): array
    {
        return LegacyRaterText::plans()
            ->groupBy(fn ($plan) => LegacyRaterText::key($plan->text))
            ->map(function ($plans, $key) {
                $suggestion = self::SUGGESTIONS[$key] ?? null;

                return [
                    'text' => $plans->first()->text,
                    'plans' => $plans->count(),
                    'covered' => $plans->where('covered', true)->count(),
                    'unmapped' => $plans->where('covered', false)->where('mapped', false)->count(),
                    'suggestion' => $suggestion ? ['rater_type' => $suggestion[0], 'rater_ref' => $suggestion[1]] : null,
                ];
            })
            ->sortBy([['unmapped', 'desc'], ['text', 'asc']])->values()->all();
    }

    private function audit(string $action, int $id, array $values): void
    {
        AuditLogger::log(['action' => $action, 'auditable_type' => IpcrRaterRule::class, 'auditable_id' => $id, 'new_values' => $values]);
    }
}
