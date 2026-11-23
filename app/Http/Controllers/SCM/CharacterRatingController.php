<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\SCM\ScmCharacterRating;
use App\Models\SCM\ScmPacket;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\SCM\Documents\BehaviorDocuments;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\SCM\ScmAccess;
use App\Services\SCM\ScmCharacterRatingSource;
use App\Services\SCM\ScmOverrideService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CharacterRatingController extends Controller
{
    public function __construct(
        private ScmAccess $access,
        private RosterService $roster,
        private BehaviorDocuments $behavior,
        private ScmCharacterRatingSource $source,
        private ScmOverrideService $overrides,
    ) {
    }

    public function upsert(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'ratings' => ['required', 'array'],
            'ratings.*' => ['array', 'max:7'],
            'ratings.*.*' => ['nullable', Rule::in(['E', 'VG', 'NI'])],
        ]);
        $this->assertOnRoster($packet, [$data['student_id']]);

        $codes = array_column(BehaviorDocuments::TRAITS, 'code');
        foreach (array_keys($data['ratings']) as $trait) {
            abort_unless(in_array($trait, $codes, true), 422, "Unknown trait {$trait}.");
        }

        DB::transaction(function () use ($packet, $data) {
            foreach ($data['ratings'] as $trait => $cells) {
                foreach (array_pad(array_values($cells), 7, null) as $i => $rating) {
                    $key = ['packet_id' => $packet->id, 'student_id' => $data['student_id'], 'trait' => $trait, 'indicator' => $i + 1];
                    $rating === null
                        ? ScmCharacterRating::where($key)->delete()
                        : ScmCharacterRating::updateOrCreate($key, ['rating' => $rating]);
                }
            }
        });

        $map = [];
        foreach (ScmCharacterRating::where('packet_id', $packet->id)->where('student_id', $data['student_id'])->get() as $r) {
            $map[$r->student_id][$r->trait] ??= array_fill(0, 7, null);
            $map[$r->student_id][$r->trait][$r->indicator - 1] = $r->rating;
        }
        // Include the teachers' ratings (and the adviser's cell overrides) so teacher-sourced traits keep their mode.
        $teacher = $this->source->forSection($packet->section_id, $packet->school_year_id, $packet->quarter, [(int) $data['student_id']]);
        $row = $this->behavior->characterRating([
            'students' => [['id' => $data['student_id'], 'sex' => 'M', 'name' => '']],
            'character_overrides' => $this->overrides->characterOverrides($packet->school_year_id, $packet->quarter, [(int) $data['student_id']]),
            'character_trait_overrides' => $this->overrides->characterTraitOverrides($packet->school_year_id, $packet->quarter, [(int) $data['student_id']]),
        ], $map, $teacher)['males'][0];

        return response()->json(['ok' => true, 'traits' => $row['traits'], 'summary' => $row['summary'], 'complete' => $row['complete']]);
    }

    /**
     * The adviser sets (or resets) a scholar's OVERALL rating for this quarter when it must differ from the computed
     * mode — e.g. a Discipline Office memo for a behavioral case. A memo number and a reason are required.
     */
    public function overall(Request $request, ScmPacket $packet)
    {
        abort_unless($this->access->canOverrideSection($request->user(), $packet->section_id, $packet->school_year_id), 403);
        abort_if($packet->isFrozen(), 422, 'This packet is frozen and can no longer be adjusted.');
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'rating' => ['present', 'nullable', Rule::in(ScmOverrideService::CHARACTER_RATINGS)],
            'memo_ref' => ['nullable', 'string', 'max:150'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->overrides->saveCharacterOverall($packet, (int) $data['student_id'], $data['rating'], $data['memo_ref'] ?? null, $data['reason'] ?? null, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    /**
     * The adviser changes — or, where the teacher has not rated, fills — one teacher's cell in a trait. The teacher's own
     * rating is untouched. A reason is required; a null rating removes the override.
     */
    public function cell(Request $request, ScmPacket $packet)
    {
        abort_unless($this->access->canOverrideSection($request->user(), $packet->section_id, $packet->school_year_id), 403);
        abort_if($packet->isFrozen(), 422, 'This packet is frozen and can no longer be adjusted.');
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'trait' => ['required', 'string', 'size:1'],
            'slot' => ['required', 'string', 'regex:/^\d+:\d+$/'],
            'rating' => ['present', 'nullable', Rule::in(ScmOverrideService::CHARACTER_RATINGS)],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->overrides->saveCharacterCell($packet, (int) $data['student_id'], $data['trait'], $data['slot'], $data['rating'], $data['reason'] ?? null, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    /**
     * The adviser sets (or, with a null rating, removes) the Mode of one trait A–G for a scholar. The teachers' cells
     * stay as they are; the Overall and its counts follow the effective trait modes. A reason is required.
     */
    public function trait(Request $request, ScmPacket $packet)
    {
        abort_unless($this->access->canOverrideSection($request->user(), $packet->section_id, $packet->school_year_id), 403);
        abort_if($packet->isFrozen(), 422, 'This packet is frozen and can no longer be adjusted.');
        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'trait' => ['required', 'string', 'size:1'],
            'rating' => ['present', 'nullable', Rule::in(ScmOverrideService::CHARACTER_RATINGS)],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->overrides->saveCharacterTrait($packet, (int) $data['student_id'], $data['trait'], $data['rating'], $data['reason'] ?? null, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    public function fill(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $data = $request->validate([
            'rating' => ['required', Rule::in(['E', 'VG', 'NI'])],
            'student_ids' => ['present', 'array'],
            'student_ids.*' => ['integer'],
            'only_blank' => ['sometimes', 'boolean'],       // true: never overwrite a rating that is already set
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $ids = array_values(array_unique($data['student_ids']));
        $this->assertOnRoster($packet, $ids);

        if ($request->boolean('only_blank')) {
            $reason = trim((string) ($data['reason'] ?? '')) ?: "Empty cell filled with {$data['rating']} by the adviser";
            $filled = $this->overrides->fillBlankCharacterCells($packet, array_map('intval', $ids), $data['rating'], $reason, $request->user()->id,
                $this->access->canOverrideSection($request->user(), $packet->section_id, $packet->school_year_id));

            return response()->json(['ok' => true, 'count' => $filled['teacher'] + $filled['manual'], 'waiting' => $filled['waiting'], 'provisional' => $filled['provisional']]);
        }

        $now = now();
        $rows = [];
        foreach ($ids as $sid) {
            foreach (BehaviorDocuments::TRAITS as $t) {
                for ($i = 1; $i <= 7; $i++) {
                    $rows[] = ['packet_id' => $packet->id, 'student_id' => $sid, 'trait' => $t['code'], 'indicator' => $i,
                        'rating' => $data['rating'], 'created_at' => $now, 'updated_at' => $now];
                }
            }
        }
        $onlyBlank = $request->boolean('only_blank');
        DB::transaction(function () use ($rows, $onlyBlank) {
            foreach (array_chunk($rows, 500) as $chunk) {
                $onlyBlank
                    ? ScmCharacterRating::insertOrIgnore($chunk)
                    : ScmCharacterRating::upsert($chunk, ['packet_id', 'student_id', 'trait', 'indicator'], ['rating', 'updated_at']);
            }
        });

        return response()->json(['ok' => true, 'count' => count($rows)]);
    }

    /** The adviser nudges subject teachers who have not marked their Character Rating complete (once a day each). */
    public function remind(Request $request, ScmPacket $packet)
    {
        $this->guard($request, $packet);
        $ids = $this->roster->studentsForSection($packet->section_id, $packet->school_year_id)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $board = $this->source->forSection($packet->section_id, $packet->school_year_id, $packet->quarter, $ids)['board'];

        $pending = [];
        foreach ($board as $b) {
            if ($b['status'] !== 'complete') {
                $pending[$b['rater_id']][] = $b['subject'];
            }
        }

        $sent = 0;
        foreach ($pending as $raterId => $subjects) {
            $key = "scm.character.remind.{$packet->id}.{$raterId}";
            if (Cache::has($key) || ! ($user = User::find($raterId)) || $user->status === 'inactive') {
                continue;
            }
            NotificationService::notifyUser(
                $user, 'Class Record', "Quarter {$packet->quarter} character rating", 'Character Rating reminder',
                route('class-records.page.index'),
                'Your class adviser is waiting for your Quarter '.$packet->quarter.' Character Rating ('.implode(', ', array_unique($subjects)).').',
            );
            Cache::put($key, true, now()->addDay());
            $sent++;
        }

        return response()->json(['ok' => true, 'sent' => $sent, 'pending' => count($pending)]);
    }

    private function guard(Request $request, ScmPacket $packet): void
    {
        abort_unless($this->access->canEditSection($request->user(), $packet->section_id, $packet->school_year_id), 403);
        abort_if($packet->isFrozen(), 422, 'This packet is frozen and can no longer be edited.');
    }

    /** @param list<int> $studentIds */
    private function assertOnRoster(ScmPacket $packet, array $studentIds): void
    {
        $roster = $this->roster->studentsForSection($packet->section_id, $packet->school_year_id)->pluck('id')->map(fn ($i) => (int) $i)->all();
        abort_unless(array_diff(array_map('intval', $studentIds), $roster) === [], 422, "A student is not on this section's roster.");
    }
}
