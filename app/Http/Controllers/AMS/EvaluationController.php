<?php

namespace App\Http\Controllers\AMS;

use App\Http\Controllers\Controller;
use App\Models\AMS\Activity;
use App\Models\AMS\ActivityEvaluation;
use App\Models\AMS\ActivityParticipant;
use App\Models\AMS\ActivitySpeakerEvaluation;
use App\Models\AMS\ActivityStudentAttendance;
use App\Models\AMS\ActivityTwsEvaluation;
use App\Models\Student;
use App\Models\User;
use App\Support\EvaluationLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class EvaluationController extends Controller
{
    // ── Resolve participant from hash ─────────────────────────────────────────

    /**
     * Returns ['type' => 'employee'|'student', 'id' => int, 'name' => string]
     * or null if the hash doesn't match any participant of this activity.
     */
    private function resolveParticipant(Activity $activity, string $hash): ?array
    {
        // Check employee participants
        $participant = ActivityParticipant::where('activity_id', $activity->id)
            ->where('participant_type', 'employee')
            ->get()
            ->first(fn ($p) => EvaluationLink::matches($hash, $activity->id, 'employee', $p->participant_id));

        if ($participant) {
            $user = User::find($participant->participant_id);
            return [
                'type' => 'employee',
                'id'   => $participant->participant_id,
                'name' => $user?->name ?? "Participant #{$participant->participant_id}",
            ];
        }

        // Check student participants
        $studentRow = ActivityStudentAttendance::where('activity_id', $activity->id)
            ->get()
            ->first(fn ($r) => EvaluationLink::matches($hash, $activity->id, 'student', $r->participant_id));

        if ($studentRow) {
            $student = Student::find($studentRow->participant_id);
            return [
                'type' => 'student',
                'id'   => $studentRow->participant_id,
                'name' => $student?->full_name ?? "Student #{$studentRow->participant_id}",
            ];
        }

        return null;
    }

    // ── Walk-in (QR, no pre-registered participant) ───────────────────────────

    public function showWalkin(Activity $activity, string $qrToken)
    {
        abort_if($activity->qr_token !== $qrToken, 404);

        $resolved = ['type' => 'walkin', 'id' => null, 'name' => 'Walk-in Guest'];

        if ($activity->isTrainingWorkshopSeminar()) {
            $speakers = $activity->speakers()->orderBy('sort_order')->get(['id', 'name', 'designation', 'topic']);

            return Inertia::render('AMS/EvaluateTWS', [
                'activity'         => $this->activityPayload($activity),
                'speakers'         => $speakers,
                'participant'      => $resolved,
                'qrToken'          => $qrToken,
                'walkin'           => true,
                'alreadyEvaluated' => false,
                'evaluationClosed' => ! $activity->evaluation_open,
            ]);
        }

        return Inertia::render('AMS/Evaluate', [
            'activity'         => $this->activityPayload($activity),
            'speakers'         => $this->inHouseSpeakers($activity),
            'participant'      => $resolved,
            'qrToken'          => $qrToken,
            'walkin'           => true,
            'alreadyEvaluated' => false,
            'evaluationClosed' => ! $activity->evaluation_open,
        ]);
    }

    public function storeWalkin(Request $request, Activity $activity, string $qrToken)
    {
        abort_if($activity->qr_token !== $qrToken, 404);

        if (! $activity->evaluation_open) {
            return back()->with('error', 'This evaluation period has closed.');
        }

        // No duplicate check for walk-ins — there's no stable identity to key
        // it on, and each QR scan is meant to behave like a paper form (any
        // number of walk-in attendees can submit their own evaluation).
        if ($activity->isTrainingWorkshopSeminar()) {
            return $this->storeWalkinTws($request, $activity, $qrToken);
        }

        $speakerIds = $activity->has_speakers ? $activity->speakers()->pluck('id')->all() : [];
        $data = $request->validate($this->inHouseRules(walkin: true) + ($activity->has_speakers ? $this->speakerRules($speakerIds) : []));
        $speakerRows = $data['speakers'] ?? [];
        unset($data['speakers']);

        DB::transaction(function () use ($data, $speakerRows, $activity) {
            ActivityEvaluation::create(array_merge($data, [
                'activity_id'      => $activity->id,
                'participant_type' => 'walkin',
                'participant_id'   => null,
            ]));

            $this->storeSpeakerRows($speakerRows, $activity, 'walkin', null, $data['evaluator_name'] ?? null);
        });

        return redirect()->route('ams.activities.evaluate.walkin.show', [$activity->id, $qrToken])
            ->with('success', 'Thank you! Your evaluation has been submitted.');
    }

    private function storeWalkinTws(Request $request, Activity $activity, string $qrToken)
    {
        $speakerIds = $activity->speakers()->pluck('id')->all();
        $data = $request->validate($this->twsRules($speakerIds, walkin: true));

        DB::transaction(function () use ($data, $activity) {
            $speakerRows = $data['speakers'];
            unset($data['speakers']);

            ActivityTwsEvaluation::create(array_merge($data, [
                'activity_id'      => $activity->id,
                'participant_type' => 'walkin',
                'participant_id'   => null,
            ]));

            $this->storeSpeakerRows($speakerRows, $activity, 'walkin', null, $data['evaluator_name'] ?? null);
        });

        return redirect()->route('ams.activities.evaluate.walkin.show', [$activity->id, $qrToken])
            ->with('success', 'Thank you! Your evaluation has been submitted.');
    }

    /** Speakers an in-house evaluator also rates; empty unless the activity was flagged has_speakers. */
    private function inHouseSpeakers(Activity $activity)
    {
        return $activity->has_speakers
            ? $activity->speakers()->orderBy('sort_order')->get(['id', 'name', 'designation', 'topic'])
            : [];
    }

    private function activityPayload(Activity $activity): array
    {
        return [
            'id'         => $activity->id,
            'title'      => $activity->title,
            'start_date' => $activity->start_date?->toDateString(),
            'end_date'   => $activity->end_date?->toDateString(),
            'venue'      => $activity->venue,
        ];
    }

    /** Shared by store() (hash flow) and storeWalkin() (QR flow). */
    private function inHouseRules(bool $walkin = false): array
    {
        $likertFull = ['strongly_agree', 'agree', 'neutral', 'disagree', 'strongly_disagree', 'not_applicable'];
        $likertBase = ['strongly_agree', 'agree', 'neutral', 'disagree', 'strongly_disagree'];

        return [
            'evaluator_name' => 'nullable|string|max:255',
            // Sex at birth — only captured for walk-ins (no linked User/Student record)
            'sex' => ($walkin ? 'required' : 'nullable') . '|in:male,female',
            // Section A
            'obj_1'  => 'required|in:' . implode(',', $likertFull),
            'obj_2'  => 'required|in:' . implode(',', $likertFull),
            'obj_3'  => 'required|in:' . implode(',', $likertFull),
            'obj_4'  => 'required|in:' . implode(',', $likertFull),
            // Section B
            'mgmt_1' => 'required|in:' . implode(',', $likertFull),
            'mgmt_2' => 'required|in:' . implode(',', $likertFull),
            'mgmt_3' => 'required|in:' . implode(',', $likertFull),
            'mgmt_4' => 'required|in:' . implode(',', $likertFull),
            'mgmt_5' => 'required|in:' . implode(',', $likertFull),
            'mgmt_6' => 'required|in:' . implode(',', $likertFull),
            // Section C
            'phys_1' => 'required|in:' . implode(',', $likertBase),
            'phys_2' => 'required|in:' . implode(',', $likertBase),
            'phys_3' => 'required|in:' . implode(',', $likertBase),
            // Open-ended
            'suggestions'    => 'nullable|string|max:2000',
            'other_comments' => 'nullable|string|max:2000',
        ];
    }

    /**
     * HRU-31 Speaker/Topic rules — shared by the Training/Workshop/Seminar
     * survey and in-house activities flagged has_speakers.
     */
    private function speakerRules(array $speakerIds): array
    {
        $topicScale   = ['low', 'satisfactory', 'excellent'];
        $speakerScale = ['strongly_agree', 'agree', 'neutral', 'disagree', 'strongly_disagree', 'not_applicable'];

        return [
            'speakers'                                          => 'required|array',
            'speakers.*.speaker_id'                              => 'required|integer|in:' . implode(',', $speakerIds ?: [0]),
            'speakers.*.topic_depth_of_content'                  => 'required|in:' . implode(',', $topicScale),
            'speakers.*.topic_scope_coverage'                    => 'required|in:' . implode(',', $topicScale),
            'speakers.*.topic_relevance_appropriateness'         => 'required|in:' . implode(',', $topicScale),
            'speakers.*.attainment_of_objectives'                => 'required|in:' . implode(',', $speakerScale),
            'speakers.*.mastery_1_command_of_subject'            => 'required|in:' . implode(',', $speakerScale),
            'speakers.*.mastery_2_pace_timing'                   => 'required|in:' . implode(',', $speakerScale),
            'speakers.*.mastery_3_theory_application_balance'    => 'required|in:' . implode(',', $speakerScale),
            'speakers.*.mastery_4_current_trends'                => 'required|in:' . implode(',', $speakerScale),
            'speakers.*.presentation_1_listened'                 => 'required|in:' . implode(',', $speakerScale),
            'speakers.*.presentation_2_answered_questions'       => 'required|in:' . implode(',', $speakerScale),
            'speakers.*.presentation_3_inspired_participation'   => 'required|in:' . implode(',', $speakerScale),
            'speakers.*.presentation_4_held_interest'             => 'required|in:' . implode(',', $speakerScale),
            'speakers.*.acceptability_as_speaker'                 => 'required|in:' . implode(',', $speakerScale),
            'speakers.*.effectiveness_reason'                     => 'nullable|string|max:2000',
            'speakers.*.improvement_suggestions'                  => 'nullable|string|max:2000',
            'speakers.*.other_topics_wanted'                       => 'nullable|string|max:2000',
        ];
    }

    /** Persists one HRU-31 row per speaker for a submitted evaluation. */
    private function storeSpeakerRows(array $speakerRows, Activity $activity, string $participantType, ?int $participantId, ?string $evaluatorName): void
    {
        foreach ($speakerRows as $row) {
            $speakerId = $row['speaker_id'];
            unset($row['speaker_id']);

            ActivitySpeakerEvaluation::create(array_merge($row, [
                'activity_id'      => $activity->id,
                'speaker_id'       => $speakerId,
                'participant_type' => $participantType,
                'participant_id'   => $participantId,
                'evaluator_name'   => $evaluatorName,
            ]));
        }
    }

    /** Shared by storeTws() (hash flow) and storeWalkinTws() (QR flow). */
    private function twsRules(array $speakerIds, bool $walkin = false): array
    {
        $agree        = ['strongly_agree', 'agree', 'neutral', 'disagree', 'strongly_disagree', 'not_applicable'];
        $satisfaction = ['very_satisfied', 'satisfied', 'neutral', 'dissatisfied', 'very_dissatisfied', 'not_applicable'];
        $overall      = ['strongly_agree', 'agree', 'neutral', 'disagree', 'strongly_disagree'];

        return [
            'evaluator_name'     => 'nullable|string|max:255',
            // Sex at birth — only captured for walk-ins (no linked User/Student record)
            'sex'                => ($walkin ? 'required' : 'nullable') . '|in:male,female',
            'position_function'  => 'nullable|string|max:255',
            'content_1'          => 'required|in:' . implode(',', $agree),
            'content_2'          => 'required|in:' . implode(',', $agree),
            'content_3'          => 'required|in:' . implode(',', $agree),
            'content_4'          => 'required|in:' . implode(',', $agree),
            'content_5'          => 'required|in:' . implode(',', $agree),
            'mgmt_length_of_program'   => 'required|in:' . implode(',', $satisfaction),
            'mgmt_schedule'            => 'required|in:' . implode(',', $satisfaction),
            'mgmt_secretariat_support' => 'required|in:' . implode(',', $satisfaction),
            'mgmt_venue'               => 'required|in:' . implode(',', $satisfaction),
            'mgmt_accommodation'       => 'required|in:' . implode(',', $satisfaction),
            'mgmt_food_meals'          => 'required|in:' . implode(',', $satisfaction),
            'overall_1_objectives_accomplished' => 'required|in:' . implode(',', $overall),
            'overall_2_knowledge_increased'     => 'required|in:' . implode(',', $overall),
            'suggestions'    => 'nullable|string|max:2000',
            'other_comments' => 'nullable|string|max:2000',

            ...$this->speakerRules($speakerIds),
        ];
    }

    // ── Show evaluation form ──────────────────────────────────────────────────

    public function show(Activity $activity, string $hash)
    {
        $resolved = $this->resolveParticipant($activity, $hash);
        if (!$resolved) abort(404, 'Evaluation link is invalid or has expired.');

        if ($activity->isTrainingWorkshopSeminar()) {
            return $this->showTws($activity, $hash, $resolved);
        }

        $alreadyEvaluated = ActivityEvaluation::where('activity_id', $activity->id)
            ->where('participant_type', $resolved['type'])
            ->where('participant_id', $resolved['id'])
            ->exists();

        return Inertia::render('AMS/Evaluate', [
            'activity'         => $this->activityPayload($activity),
            'speakers'         => $this->inHouseSpeakers($activity),
            'participant'      => $resolved,
            'hash'             => $hash,
            'alreadyEvaluated' => $alreadyEvaluated,
            'evaluationClosed' => ! $activity->evaluation_open,
        ]);
    }

    private function showTws(Activity $activity, string $hash, array $resolved)
    {
        $alreadyEvaluated = ActivityTwsEvaluation::where('activity_id', $activity->id)
            ->where('participant_type', $resolved['type'])
            ->where('participant_id', $resolved['id'])
            ->exists();

        $speakers = $activity->speakers()->orderBy('sort_order')->get(['id', 'name', 'designation', 'topic']);

        return Inertia::render('AMS/EvaluateTWS', [
            'activity'         => $this->activityPayload($activity),
            'speakers'         => $speakers,
            'participant'      => $resolved,
            'hash'             => $hash,
            'alreadyEvaluated' => $alreadyEvaluated,
            'evaluationClosed' => ! $activity->evaluation_open,
        ]);
    }

    // ── Store evaluation ──────────────────────────────────────────────────────

    public function store(Request $request, Activity $activity, string $hash)
    {
        $resolved = $this->resolveParticipant($activity, $hash);
        if (!$resolved) abort(404, 'Evaluation link is invalid or has expired.');

        if (! $activity->evaluation_open) {
            return back()->with('error', 'This evaluation period has closed.');
        }

        if ($activity->isTrainingWorkshopSeminar()) {
            return $this->storeTws($request, $activity, $hash, $resolved);
        }

        // Prevent duplicate submissions
        $exists = ActivityEvaluation::where('activity_id', $activity->id)
            ->where('participant_type', $resolved['type'])
            ->where('participant_id', $resolved['id'])
            ->exists();

        if ($exists) {
            return back()->with('info', 'You have already submitted an evaluation for this activity.');
        }

        $speakerIds = $activity->has_speakers ? $activity->speakers()->pluck('id')->all() : [];
        $data = $request->validate($this->inHouseRules() + ($activity->has_speakers ? $this->speakerRules($speakerIds) : []));
        $speakerRows = $data['speakers'] ?? [];
        unset($data['speakers']);

        DB::transaction(function () use ($data, $speakerRows, $activity, $resolved) {
            ActivityEvaluation::create(array_merge($data, [
                'activity_id'      => $activity->id,
                'participant_type' => $resolved['type'],
                'participant_id'   => $resolved['id'],
            ]));

            $this->storeSpeakerRows($speakerRows, $activity, $resolved['type'], $resolved['id'], $data['evaluator_name'] ?? null);
        });

        return redirect()->route('ams.activities.evaluate.show', [$activity->id, $hash])
            ->with('success', 'Thank you! Your evaluation has been submitted.');
    }

    private function storeTws(Request $request, Activity $activity, string $hash, array $resolved)
    {
        $exists = ActivityTwsEvaluation::where('activity_id', $activity->id)
            ->where('participant_type', $resolved['type'])
            ->where('participant_id', $resolved['id'])
            ->exists();

        if ($exists) {
            return back()->with('info', 'You have already submitted an evaluation for this activity.');
        }

        $speakerIds = $activity->speakers()->pluck('id')->all();
        $data = $request->validate($this->twsRules($speakerIds));

        DB::transaction(function () use ($data, $activity, $resolved) {
            $speakerRows = $data['speakers'];
            unset($data['speakers']);

            ActivityTwsEvaluation::create(array_merge($data, [
                'activity_id'      => $activity->id,
                'participant_type' => $resolved['type'],
                'participant_id'   => $resolved['id'],
            ]));

            $this->storeSpeakerRows($speakerRows, $activity, $resolved['type'], $resolved['id'], $data['evaluator_name'] ?? null);
        });

        return redirect()->route('ams.activities.evaluate.show', [$activity->id, $hash])
            ->with('success', 'Thank you! Your evaluation has been submitted.');
    }
}
