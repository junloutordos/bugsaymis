<?php

namespace App\Services\IPCRV2\Rating;

use App\Models\Division;
use App\Models\FacultyLoading\AcademicUnit;
use App\Models\FacultyLoading\AcademicTerm;
use App\Models\FacultyLoading\Committee;
use App\Models\FacultyLoading\Designation;
use App\Models\FacultyLoading\DesignationCategory;
use App\Models\FacultyLoading\FacultyCommitteeAssignment;
use App\Models\FacultyLoading\LoadAssignment;
use App\Models\IPCRV2\IpcrRaterRule;
use App\Models\User;
use App\Services\PerformanceManagement\IPCRWorkflowService;
use Illuminate\Support\Collection;

/**
 * Decides who rates one row. Most specific wins: work plan rule, the ratee's own position (for teaching load),
 * designation or committee rule, category rule, primary supervisor. A rater who is the ratee, or a vacant
 * position, passes to whoever rates that position, ending at the Campus Director.
 */
class RaterResolver
{
    private const UNIT_HEAD_CATEGORY = 'Academic Unit Head';

    private ?Collection $rules = null;

    /** @var array<string, mixed> */
    private array $memo = [];

    public function __construct(private readonly IPCRWorkflowService $supervisors)
    {
    }

    public function resolve(User $ratee, RowSource $source, AcademicTerm $term): RaterResolution
    {
        [$rule, $reason, $flags] = $this->match($ratee, $source, $term);

        if ($rule === 'supervisor') {
            return $this->apply($ratee, 'supervisor', null, $term, $reason, $flags, $source);
        }

        if ($rule instanceof User) {
            return new RaterResolution($rule, $reason, $flags);
        }

        return $this->apply($ratee, $rule->rater_type, $rule->rater_ref, $term, $reason, $flags, $source);
    }

    /** @return array{0: IpcrRaterRule|User|string, 1: string, 2: list<string>} */
    private function match(User $ratee, RowSource $source, AcademicTerm $term): array
    {
        $isLoad = in_array($source->kind, [RowSource::TEACHING, RowSource::RESEARCH], true);
        $planRule = $source->planId ? $this->rule('work_plan', $source->planId) : null;

        // A teaching plan is shared by every teacher, so its rule must not take a chief's or unit head's load away
        // from the person the chain names for them. A named person is a deliberate choice and still wins.
        if ($isLoad && $planRule?->rater_type !== 'user' && ($override = $this->ownPositionRule($ratee, $term))) {
            return $override;
        }

        if ($planRule) {
            return [$planRule, 'Work plan rule', []];
        }

        if ($isLoad) {
            if ($rule = $this->rule($source->kind)) {
                return [$rule, ucfirst($source->kind) . ' load rule', []];
            }
        }

        if ($source->designationId) {
            $designation = $this->designation($source->designationId);
            if ($rule = $this->rule('designation', $source->designationId)) {
                return [$rule, "{$designation?->name} rule", []];
            }
            if ($designation && ($rule = $this->rule('designation_category', $designation->designation_category_id))) {
                return [$rule, "{$designation->category?->name} rule", []];
            }

            return ['supervisor', 'No rule: primary supervisor', ['no_rule']];
        }

        if ($source->kind === RowSource::COMMITTEE_CHAIR) {
            // A sub-committee chair is rated by the parent committee's chair, as committee rating already works.
            $parentChair = $this->parentCommitteeChair($source, $term);
            if ($parentChair && $parentChair->id !== $ratee->id) {
                return [$parentChair, 'Parent committee chair', []];
            }
        }

        if (in_array($source->kind, [RowSource::COMMITTEE_CHAIR, RowSource::COMMITTEE_MEMBER], true)
            && ($rule = $this->rule($source->kind))) {
            return [$rule, $source->kind === RowSource::COMMITTEE_CHAIR ? 'Committee chair rule' : 'Committee member rule', []];
        }

        return ['supervisor', 'Primary supervisor', []];
    }

    /** Teaching and research load of a Division Chief, or of a position whose rule covers teaching. */
    private function ownPositionRule(User $ratee, AcademicTerm $term): ?array
    {
        if (Division::where('division_chief_id', $ratee->id)->exists()) {
            $director = new IpcrRaterRule(['rater_type' => 'campus_director']);

            return [$director, 'Ratee is a Division Chief', []];
        }

        $held = LoadAssignment::where('user_id', $ratee->id)->where('academic_term_id', $term->id)
            ->whereNotNull('designation_id')->orderBy('id')->pluck('designation_id');

        // A rule on the designation itself outranks a category rule, whichever position was assigned first.
        foreach (['designation', 'designation_category'] as $matchType) {
            foreach ($held as $designationId) {
                $designation = $this->designation((int) $designationId);
                $own = $this->rule('designation', (int) $designationId);
                $rule = $matchType === 'designation'
                    ? $own
                    : ($own || ! $designation ? null : $this->rule('designation_category', $designation->designation_category_id));
                if ($rule?->covers_teaching) {
                    return [$rule, "Teaching load of the {$designation->name}", []];
                }
            }
        }

        // A unit head recorded on the academic unit alone, without the designation.
        $isUnitHead = AcademicUnit::active()->where('school_year_id', $term->school_year_id)
            ->where('head_user_id', $ratee->id)->exists();
        if ($isUnitHead && ($rule = $this->unitHeadRule())) {
            return [$rule, 'Ratee is the Unit Head', []];
        }

        return null;
    }

    private function apply(User $ratee, string $type, ?string $ref, AcademicTerm $term, string $reason, array $flags, RowSource $source): RaterResolution
    {
        $visited = [];

        while (true) {
            $visited["{$type}:{$ref}"] = true;
            [$rater, $position, $twoHolders] = $this->holder($ratee, $type, $ref, $term, $source);
            if ($twoHolders) {
                $flags[] = 'two_holders';
            }

            if ($rater && $rater->id !== $ratee->id) {
                return new RaterResolution($rater, $reason, array_values(array_unique($flags)));
            }

            $self = $rater !== null;
            $flags[] = $self ? 'self_escalated' : 'vacant_escalated';
            $reason = $self ? "Ratee is the {$position}" : "{$position} is vacant";

            // A sub-committee tries its parent committee's chair before the general rule for chairs.
            if ($type === 'committee_chair' && ($parentChair = $this->parentCommitteeChair($source, $term)) && $parentChair->id !== $ratee->id) {
                return new RaterResolution($parentChair, 'Parent committee chair', array_values(array_unique($flags)));
            }

            if ($type === 'campus_director') {
                return new RaterResolution(null, $reason, array_values(array_unique([...$flags, 'no_rater'])));
            }

            $next = match ($type) {
                'designation' => $this->rule('designation', (int) $ref)
                    ?? (($d = $this->designation((int) $ref)) ? $this->rule('designation_category', $d->designation_category_id) : null),
                'academic_unit_head' => $this->unitHeadRule(),
                'committee_chair' => $this->rule('committee_chair'),
                default => null,
            };

            if (! $next || isset($visited["{$next->rater_type}:{$next->rater_ref}"])) {
                [$type, $ref] = ['campus_director', null];
                continue;
            }

            [$type, $ref] = [$next->rater_type, $next->rater_ref];
        }
    }

    /** @return array{0: ?User, 1: string, 2: bool} the holder, the position's name, and whether it has several */
    private function holder(User $ratee, string $type, ?string $ref, AcademicTerm $term, RowSource $source): array
    {
        switch ($type) {
            case 'supervisor':
                return [$this->active($this->supervisors->immediateSupervisorFor($ratee)), 'primary supervisor', false];

            case 'academic_unit_head':
                return [$this->active($this->supervisors->academicUnitHeadFor($ratee)), 'Unit Head', false];

            case 'committee_chair':
                $chair = $source->committeeId ? $this->committeeChair($source->committeeId, $term) : null;

                return [$chair, 'committee chair', false];

            case 'campus_director':
                $directors = $this->memo['directors'] ??= User::havingRole('OCD')->where('status', '<>', 'inactive')->orderBy('users.id')->limit(2)->get();

                return [$directors->first(), 'Campus Director', $directors->count() > 1];

            case 'role':
                $holders = User::havingRole($ref)->where('status', '<>', 'inactive')->orderBy('users.id')->limit(2)->get();

                return [$holders->first(), (string) $ref, $holders->count() > 1];

            case 'user':
                return [$this->active(User::find($ref)), 'assigned rater', false];

            case 'designation':
                $holders = LoadAssignment::where('designation_id', $ref)->where('academic_term_id', $term->id)
                    ->whereIn('user_id', User::where('status', '<>', 'inactive')->select('id'))
                    ->orderByDesc('id')->pluck('user_id')->unique()->values();

                return [
                    $holders->isEmpty() ? null : User::find($holders->first()),
                    $this->designation((int) $ref)?->name ?? 'position',
                    $holders->count() > 1,
                ];
        }

        return [null, 'rater', false];
    }

    private function parentCommitteeChair(RowSource $source, AcademicTerm $term): ?User
    {
        $parentId = $source->committeeId ? Committee::whereKey($source->committeeId)->value('parent_committee_id') : null;

        return $parentId ? $this->committeeChair((int) $parentId, $term) : null;
    }

    private function committeeChair(int $committeeId, AcademicTerm $term): ?User
    {
        $seat = FacultyCommitteeAssignment::where('committee_id', $committeeId)->where('academic_term_id', $term->id)
            ->where('status', 'active')->whereIn('role', ['chairperson', 'co_chair'])
            ->whereIn('user_id', User::where('status', '<>', 'inactive')->select('id'))
            ->orderByRaw("role = 'chairperson' desc")->orderBy('id')->first();
        $userId = $seat?->user_id ?? Committee::whereKey($committeeId)->value('head_id');

        return $userId ? $this->active(User::find($userId)) : null;
    }

    private function active(?User $user): ?User
    {
        return $user && $user->status !== 'inactive' ? $user : null;
    }

    private function rule(string $matchType, int $matchId = 0): ?IpcrRaterRule
    {
        $this->rules ??= IpcrRaterRule::where('is_active', true)->get()->keyBy(fn ($r) => "{$r->match_type}:{$r->match_id}");

        return $this->rules->get("{$matchType}:{$matchId}");
    }

    private function unitHeadRule(): ?IpcrRaterRule
    {
        $id = $this->memo['unitHeadCategory'] ??= DesignationCategory::where('name', self::UNIT_HEAD_CATEGORY)->value('id') ?? 0;

        return $id ? $this->rule('designation_category', $id) : null;
    }

    private function designation(int $id): ?Designation
    {
        return $this->memo["designation:{$id}"] ??= Designation::with('category')->find($id);
    }
}
