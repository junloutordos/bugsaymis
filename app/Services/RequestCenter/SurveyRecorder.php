<?php

namespace App\Services\RequestCenter;

use App\Models\CsmResponse;
use App\Models\RequestCenter\RecordRequest;
use Illuminate\Support\Facades\DB;

/** Client Satisfaction Measurement for a released request, stored with the other CSM answers. */
class SurveyRecorder
{
    public static function rules(): array
    {
        $rules = [
            'client_type' => ['required', 'in:citizen,business,government'],
            'sex' => ['nullable', 'in:male,female'],
            'age' => ['nullable', 'integer', 'min:1', 'max:120'],
            'region_of_residence' => ['required', 'string', 'max:100'],
            'cc1' => ['required', 'integer', 'between:1,4'],
            'cc2' => ['nullable', 'integer', 'between:1,5'],
            'cc3' => ['nullable', 'integer', 'between:1,4'],
            'suggestions' => ['nullable', 'string', 'max:2000'],
        ];
        foreach (range(0, 8) as $i) {
            $rules["sqd{$i}"] = ['required', 'integer', 'between:1,6'];
        }

        return $rules;
    }

    public function answered(RecordRequest $request): bool
    {
        return CsmResponse::where('respondable_type', RecordRequest::class)->where('respondable_id', $request->id)->exists();
    }

    /** One answer per request; a second submission is ignored. */
    public function record(RecordRequest $request, array $data): void
    {
        DB::transaction(function () use ($request, $data) {
            $request = RecordRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            abort_unless($request->status === 'released', 409, 'The survey opens once your document is released.');
            if ($this->answered($request)) {
                return;
            }
            $aware = $data['cc1'] <= 3;

            CsmResponse::create(array_merge($data, [
                'cc2' => $aware ? ($data['cc2'] ?? null) : null,
                'cc3' => $aware ? ($data['cc3'] ?? null) : null,
                'respondable_type' => RecordRequest::class,
                'respondable_id' => $request->id,
                'user_id' => $request->user_id,
                'date_of_transaction' => $request->released_at->toDateString(),
                'office_availed' => $request->items()->with('steps')->first()->steps->first()->role_name,
                'service_availed' => [$request->series === 'I' ? 'personnel_documents' : 'school_credentials'],
            ]));
        });
    }
}
