<?php

namespace App\Http\Requests\ResidenceHall;

use App\Services\ResidenceHall\NightlyMonitoringService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** SWR-2026-0016 — shape validation for filing or correcting a nightly form; the rules live in the service. */
class NightlyRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasAnyPermission(['rh.nightly.submit', 'rh.nightly.correct']) ?? false;
    }

    public function rules(): array
    {
        return [
            'hall'                  => ['nullable', Rule::in(NightlyMonitoringService::HALLS)],
            'checked_by_type'       => ['required', Rule::in(['self', 'referrer', 'keep'])],
            'referrer_id'           => ['nullable', 'required_if:checked_by_type,referrer', 'integer'],
            'remarks'               => ['nullable', 'string', 'max:2000'],
            'photos'                => ['nullable', 'array', 'max:' . NightlyMonitoringService::MAX_PHOTOS],
            'photos.*'              => ['string'],
            'keep_photos'           => ['nullable', 'array', 'max:' . NightlyMonitoringService::MAX_PHOTOS],
            'keep_photos.*'         => ['integer', 'min:0'],
            'lines'                 => ['nullable', 'array', 'max:400'],
            'lines.*.rh_intern_id'  => ['required', 'integer'],
            'lines.*.present'       => ['nullable', 'boolean'],
            'lines.*.remarks'       => ['nullable', 'string', 'max:500'],
            'lines.*.leave_pass_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return ['referrer_id.required_if' => 'Choose a name from the Checked / Monitored by list.'];
    }

    public function payload(): array
    {
        $data = $this->validated();
        $data['referrer_id'] = ($data['checked_by_type'] ?? 'self') === 'referrer' ? ($data['referrer_id'] ?? null) : null;

        return $data;
    }
}
