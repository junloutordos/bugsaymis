<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\SCM\ScmNarrative;
use App\Models\SCM\ScmPacket;
use App\Services\HomeroomAttendance\RosterService;
use App\Services\SCM\ScmAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NarrativeController extends Controller
{
    public function __construct(private ScmAccess $access, private RosterService $roster)
    {
    }

    public function upsert(Request $request, ScmPacket $packet)
    {
        $user = $request->user();
        abort_unless($this->access->canEditSection($user, $packet->section_id, $packet->school_year_id), 403);
        abort_if($packet->isFrozen(), 422, 'This packet is frozen and can no longer be edited.');

        $data = $request->validate([
            'student_id' => ['required', 'integer'],
            'kind' => ['required', Rule::in(array_keys(ScmNarrative::FIELDS))],
            'subject_key' => ['nullable', 'string', 'max:80'],
            'fields' => ['required', 'array'],
            'fields.*' => ['nullable', 'string', 'max:4000'],
        ]);

        $unknown = array_diff(array_keys($data['fields']), ScmNarrative::FIELDS[$data['kind']]);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['fields' => 'Unknown field(s): '.implode(', ', $unknown)]);
        }

        $onRoster = $this->roster->studentsForSection($packet->section_id, $packet->school_year_id)
            ->contains(fn ($s) => (int) $s->id === (int) $data['student_id']);
        abort_unless($onRoster, 422, "That student is not on this section's roster.");

        $narrative = ScmNarrative::updateOrCreate(
            ['packet_id' => $packet->id, 'student_id' => $data['student_id'], 'kind' => $data['kind'], 'subject_key' => $data['subject_key'] ?? ''],
            ['fields' => array_map(fn ($v) => (string) ($v ?? ''), $data['fields']), 'updated_by' => $user->id],
        );

        return response()->json(['ok' => true, 'saved_at' => $narrative->updated_at->toIso8601String()]);
    }
}
