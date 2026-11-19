<?php

namespace App\Http\Controllers\ResidenceHall;

use App\Http\Controllers\Controller;
use App\Models\ResidenceHall\RhIntern;
use App\Models\ResidenceHall\RhRoom;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class RhRoomController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('rh.rooms.manage');

        $hall = $request->user()->rh_hall;

        $rooms = RhRoom::withCount(['activeInterns'])
            ->when($hall, fn ($q) => $q->where('residence_hall', $hall))
            ->orderBy('residence_hall')
            ->orderBy('room_number')
            ->get();

        return Inertia::render('ResidenceHall/Rooms/Index', [
            'rooms'  => $rooms,
            'myHall' => $hall,
        ]);
    }

    public function show(Request $request, RhRoom $rhRoom)
    {
        $this->authorize('rh.rooms.manage');

        $hall = $request->user()->rh_hall;
        if ($hall && $rhRoom->residence_hall !== $hall) {
            abort(403);
        }

        // Active dormers in this room with bed assignments
        $internRows = RhIntern::where('rh_room_id', $rhRoom->id)
            ->where('status', 'active')
            ->get(['id', 'student_id', 'bed_number']);

        $studentIds = $internRows->pluck('student_id')->unique()->values();
        $nameMap = $studentIds->isNotEmpty()
            ? DB::table('students')
                ->whereIn('id', $studentIds)
                ->get(['id', 'lastname', 'firstname'])
                ->keyBy('id')
                ->map(fn($s) => trim($s->lastname . ', ' . $s->firstname))
                ->toArray()
            : [];

        $dormers = $internRows->map(fn($i) => [
            'id'         => $i->id,
            'name'       => $nameMap[$i->student_id] ?? ('Dormer #' . $i->id),
            'bed_number' => $i->bed_number,
        ]);

        // Unassigned active dormers in this hall (no bed_number set in this room)
        $assignedIds = $internRows->pluck('id');
        $unassigned  = RhIntern::whereHas('room', fn($q) => $q->where('residence_hall', $rhRoom->residence_hall))
            ->where('status', 'active')
            ->whereNotIn('id', $assignedIds)
            ->whereNull('bed_number')
            ->orWhere(fn($q) => $q
                ->where('rh_room_id', '!=', $rhRoom->id)
                ->where('status', 'active')
                ->whereNull('bed_number')
                ->whereHas('room', fn($r) => $r->where('residence_hall', $rhRoom->residence_hall))
            )
            ->get(['id', 'student_id'])
            ->unique('id');

        $unStudentIds = $unassigned->pluck('student_id')->unique()->values();
        $unNameMap = $unStudentIds->isNotEmpty()
            ? DB::table('students')
                ->whereIn('id', $unStudentIds)
                ->get(['id', 'lastname', 'firstname'])
                ->keyBy('id')
                ->map(fn($s) => trim($s->lastname . ', ' . $s->firstname))
                ->toArray()
            : [];

        $unassignedList = $unassigned->map(fn($i) => [
            'id'   => $i->id,
            'name' => $unNameMap[$i->student_id] ?? ('Dormer #' . $i->id),
        ])->values();

        return Inertia::render('ResidenceHall/Rooms/Show', [
            'room'           => $rhRoom,
            'dormers'        => $dormers,
            'unassignedList' => $unassignedList,
            'myHall'         => $hall,
        ]);
    }

    public function assignBed(Request $request, RhRoom $rhRoom)
    {
        $this->authorize('rh.rooms.manage');

        $hall = $request->user()->rh_hall;
        if ($hall && $rhRoom->residence_hall !== $hall) abort(403);

        $data = $request->validate([
            'rh_intern_id' => ['required', 'exists:rh_interns,id'],
            'bed_number'   => ['required', 'string', 'max:10'],
        ]);

        // Ensure bed is not already taken in this room
        $taken = RhIntern::where('rh_room_id', $rhRoom->id)
            ->where('status', 'active')
            ->where('bed_number', $data['bed_number'])
            ->where('id', '!=', $data['rh_intern_id'])
            ->exists();

        if ($taken) {
            return back()->with('error', 'That bed is already occupied.');
        }

        RhIntern::where('id', $data['rh_intern_id'])->update([
            'rh_room_id'  => $rhRoom->id,
            'bed_number'  => $data['bed_number'],
        ]);

        return back()->with('success', 'Bed assigned.');
    }

    public function unassignBed(Request $request, RhRoom $rhRoom)
    {
        $this->authorize('rh.rooms.manage');

        $hall = $request->user()->rh_hall;
        if ($hall && $rhRoom->residence_hall !== $hall) abort(403);

        $data = $request->validate([
            'rh_intern_id' => ['required', 'exists:rh_interns,id'],
        ]);

        RhIntern::where('id', $data['rh_intern_id'])
            ->where('rh_room_id', $rhRoom->id)
            ->update(['bed_number' => null]);

        return back()->with('success', 'Bed unassigned.');
    }

    public function store(Request $request)
    {
        $this->authorize('rh.rooms.manage');

        $request->merge(['room_number' => $this->normalizeRoomNumber($request->input('room_number'))]);

        $validated = $request->validate([
            'residence_hall' => ['required', 'in:BRH,GRH'],
            'room_number'    => ['required', 'string', 'max:20', $this->uniqueInHall((string) $request->input('residence_hall'))],
            'capacity'       => ['required', 'integer', 'min:1', 'max:20'],
            'floor'          => ['nullable', 'integer', 'min:1'],
            'description'    => ['nullable', 'string', 'max:255'],
            'status'         => ['required', 'in:active,inactive'],
        ], $this->messages());

        // Enforce hall scope for dorm managers
        $hall = $request->user()->rh_hall;
        if ($hall && $validated['residence_hall'] !== $hall) {
            abort(403, 'You can only manage your assigned hall.');
        }

        RhRoom::create($validated);

        return back()->with('success', 'Room added successfully.');
    }

    public function update(Request $request, RhRoom $rhRoom)
    {
        $this->authorize('rh.rooms.manage');

        $hall = $request->user()->rh_hall;
        if ($hall && $rhRoom->residence_hall !== $hall) {
            abort(403);
        }

        $request->merge(['room_number' => $this->normalizeRoomNumber($request->input('room_number'))]);

        $validated = $request->validate([
            'room_number' => ['required', 'string', 'max:20', $this->uniqueInHall($rhRoom->residence_hall, $rhRoom->id)],
            'capacity'    => ['required', 'integer', 'min:1', 'max:20'],
            'floor'       => ['nullable', 'integer', 'min:1'],
            'description' => ['nullable', 'string', 'max:255'],
            'status'      => ['required', 'in:active,inactive'],
        ], $this->messages());

        $rhRoom->update($validated);

        return back()->with('success', 'Room updated.');
    }

    public function destroy(RhRoom $rhRoom)
    {
        $this->authorize('rh.rooms.manage');

        if ($rhRoom->activeInterns()->exists()) {
            return back()->with('error', 'Cannot delete a room with active dormers.');
        }

        $rhRoom->delete();

        return back()->with('success', 'Room deleted.');
    }

    /** "4 ", " 04" and "004" are all room 4. Non-numeric names (e.g. "A4") are only trimmed. */
    private function normalizeRoomNumber(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $value = trim($value);

        return ctype_digit($value) ? (ltrim($value, '0') === '' ? '0' : ltrim($value, '0')) : $value;
    }

    /** One room number per hall, comparing numeric names without leading zeros so a stored "04" blocks "4". */
    private function uniqueInHall(string $hall, ?int $ignoreId = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($hall, $ignoreId) {
            $taken = RhRoom::where('residence_hall', $hall)
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->where(function ($q) use ($value) {
                    $q->where('room_number', $value);
                    if (ctype_digit((string) $value)) {
                        $q->orWhereRaw("room_number REGEXP '^[[:space:]]*[0-9]+[[:space:]]*$' AND TRIM(LEADING '0' FROM TRIM(room_number)) = ?", [ltrim((string) $value, '0') === '' ? '' : ltrim((string) $value, '0')]);
                    }
                })->exists();
            if ($taken) {
                $fail("Room {$value} already exists in {$hall}.");
            }
        };
    }

    private function messages(): array
    {
        return ['floor.min' => 'Floors start at 1 (ground floor is floor 1).'];
    }
}
