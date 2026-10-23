<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\SCM\ScmFormIntervention;
use App\Models\SCM\ScmPacket;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\SCM\ScmAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FormInterventionController extends Controller
{
    public function __construct(private ScmAccess $access, private RosterService $roster)
    {
    }

    /** Replace the dated interventions (section B of the Academic Performance Form) for one student and subject. */
    public function upsert(Request $request, ScmPacket $packet)
    {
        $user = $request->user();
        abort_unless($this->access->canEditSection($user, $packet->section_id, $packet->school_year_id), 403);
        abort_if($packet->isFrozen(), 422, 'This packet is frozen and can no longer be edited.');

        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'subject_key' => ['required', 'string', 'max:80'],
            'rows' => ['present', 'array', 'max:'.ScmFormIntervention::MAX_ROWS],
            'rows.*.date' => ['nullable', 'date'],
            'rows.*.intervention' => ['nullable', 'string', 'max:1000'],
            'rows.*.remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $onRoster = $this->roster->studentsForSection($packet->section_id, $packet->school_year_id)
            ->contains(fn ($s) => (int) $s->id === (int) $data['student_id']);
        abort_unless($onRoster, 422, "That student is not on this section's roster.");

        $rows = collect($data['rows'])
            ->filter(fn ($r) => trim((string) ($r['intervention'] ?? '')) !== '')
            ->values();

        DB::transaction(function () use ($packet, $data, $rows, $user) {
            ScmFormIntervention::where(['packet_id' => $packet->id, 'student_id' => $data['student_id'], 'subject_key' => $data['subject_key']])->delete();
            foreach ($rows as $i => $r) {
                ScmFormIntervention::create([
                    'packet_id' => $packet->id, 'student_id' => $data['student_id'], 'subject_key' => $data['subject_key'], 'sort' => $i,
                    'intervention_date' => $r['date'] ?? null, 'intervention' => trim($r['intervention']),
                    'remarks' => isset($r['remarks']) ? trim($r['remarks']) : null, 'updated_by' => $user->id,
                ]);
            }
        });

        return response()->json(['ok' => true, 'saved' => $rows->count()]);
    }
}
