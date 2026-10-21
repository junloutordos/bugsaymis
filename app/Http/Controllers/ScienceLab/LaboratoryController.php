<?php

namespace App\Http\Controllers\ScienceLab;

use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\ScienceLab\ScienceLabProfile;
use App\Models\User;
use App\Traits\HandlesLabUploads;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LaboratoryController extends Controller
{
    use HandlesLabUploads;

    private const SAFETY_FOLDER = 'lab/safety-procedures';

    /** Position-title prefixes of the people who can be in charge of a laboratory. */
    private const SRS_POSITION = 'Science Research Specialist';
    private const SRA_POSITION = 'Science Research Assistant';

    public function index()
    {
        $profiles = ScienceLabProfile::with([
            'room:id,name,code,building_id,floor,capacity',
            'room.building:id,name',
            'inCharge:id,name,position',
        ])->get()->sortBy(fn ($p) => $p->room?->name)->values()->map(fn ($p) => [
            'id'                => $p->id,
            'room_id'           => $p->room_id,
            'room'              => $p->room?->name,
            'code'              => $p->room?->code,
            'building'          => $p->room?->building?->name,
            'floor'             => $p->room?->floor,
            'capacity'          => $p->room?->capacity,
            'in_charge'         => $p->inCharge?->name,
            'in_charge_user_id' => $p->in_charge_user_id,
            'in_charge_type'    => $p->inCharge ? $this->inChargeType($p->inCharge->position) : null,
            'has_safety_doc'    => (bool) $p->safety_procedure_path,
            'safety_doc_url'    => $p->safety_procedure_path ? route('science-lab.laboratories.safety-document', $p->id) : null,
            'status'            => $p->status,
            'remarks'           => $p->remarks,
        ]);

        // Rooms not yet added as a laboratory; building/floor come from Room Data Management.
        $availableRooms = Room::with('building:id,name')
            ->whereNotIn('id', ScienceLabProfile::pluck('room_id'))
            ->orderBy('name')->get(['id', 'name', 'code', 'capacity', 'building_id', 'floor'])
            ->map(fn ($r) => [
                'id'       => $r->id,
                'label'    => trim($r->name.($r->code ? " ({$r->code})" : '')),
                'building' => $r->building?->name,
                'floor'    => $r->floor,
            ]);

        return Inertia::render('ScienceLab/Laboratories', [
            'profiles'       => $profiles,
            'availableRooms' => $availableRooms,
            'staff'          => $this->inChargePool()->get(['id', 'name', 'position'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'type' => $this->inChargeType($u->position)])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validatePayload($request, true);
        $path = $this->storeLabPdf($request->input('safety_procedure_base64'), self::SAFETY_FOLDER, 'safety_procedure_base64');

        ScienceLabProfile::create([
            'room_id'               => $data['room_id'],
            'in_charge_user_id'     => $data['in_charge_user_id'] ?? null,
            'safety_procedure_path' => $path,
            'status'                => $data['status'] ?? 'active',
            'remarks'               => $data['remarks'] ?? null,
        ]);

        // Tag the room so it is recognisable as a science laboratory.
        Room::where('id', $data['room_id'])->update(['room_type' => 'Science Laboratory']);

        return back()->with('success', 'Laboratory added.');
    }

    public function update(Request $request, ScienceLabProfile $profile)
    {
        $data = $this->validatePayload($request, false);
        $newPath = $this->storeLabPdf($request->input('safety_procedure_base64'), self::SAFETY_FOLDER, 'safety_procedure_base64');

        $profile->fill([
            'in_charge_user_id' => $data['in_charge_user_id'] ?? null,
            'status'            => $data['status'] ?? $profile->status,
            'remarks'           => $data['remarks'] ?? null,
        ]);

        // Only one Safety Documents PDF per laboratory: a new upload replaces (and deletes) the old file.
        $oldPath = $profile->safety_procedure_path;
        if ($newPath) {
            $profile->safety_procedure_path = $newPath;
        }
        $profile->save();

        if ($newPath) {
            $this->deleteLabUpload($oldPath);
        }

        return back()->with('success', 'Laboratory updated.');
    }

    public function destroy(ScienceLabProfile $profile)
    {
        $path = $profile->safety_procedure_path;
        $profile->delete();
        $this->deleteLabUpload($path);

        return back()->with('success', 'Laboratory removed.');
    }

    /** Streams the laboratory's Safety Documents PDF inline (private S3 — never linked directly). */
    public function safetyDocument(ScienceLabProfile $profile): StreamedResponse
    {
        $path = $profile->safety_procedure_path;
        abort_unless($path && Storage::disk('s3')->exists($path), 404);

        $room = $profile->room?->name ?? 'Laboratory';

        return response()->stream(function () use ($path) {
            $stream = Storage::disk('s3')->readStream($path);
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type'           => 'application/pdf',
            'Content-Disposition'    => 'inline; filename="Safety Documents - '.addslashes(preg_replace('/[^\w\s.-]/u', '', $room)).'.pdf"',
            'Cache-Control'          => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function validatePayload(Request $request, bool $creating): array
    {
        return $request->validate([
            'room_id' => [
                Rule::requiredIf($creating), 'integer', 'exists:rooms,id',
                Rule::unique('science_lab_profiles', 'room_id'),
            ],
            'in_charge_user_id' => ['nullable', 'integer', function ($attribute, $value, $fail) {
                if ($value && ! $this->inChargePool()->whereKey($value)->exists()) {
                    $fail('The in-charge must be a Science Research Specialist or Science Research Assistant.');
                }
            }],
            'status'            => ['nullable', Rule::in(['active', 'inactive'])],
            'remarks'           => ['nullable', 'string', 'max:1000'],
            'safety_procedure_base64' => ['nullable', 'string'],
        ]);
    }

    /** Active employees whose position is Science Research Specialist (SRS) or Assistant (SRA). */
    private function inChargePool()
    {
        return User::employees()->where('status', '<>', 'inactive')
            ->where(fn ($q) => $q
                ->where('position', 'like', self::SRS_POSITION.'%')
                ->orWhere('position', 'like', self::SRA_POSITION.'%'))
            ->orderBy('name');
    }

    private function inChargeType(?string $position): ?string
    {
        return match (true) {
            str_starts_with((string) $position, self::SRS_POSITION) => 'SRS',
            str_starts_with((string) $position, self::SRA_POSITION) => 'SRA',
            default => null,
        };
    }
}
