<?php

namespace App\Http\Requests\HR;

use App\Models\HR\Holiday;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class HolidayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('hr.dtr.manage');
    }

    /** Only a work suspension can target one employee category; every other type is for everyone. */
    protected function prepareForValidation(): void
    {
        if ($this->input('type') !== 'work_suspension' || ! $this->filled('applies_to')) {
            $this->merge(['applies_to' => Holiday::AUDIENCE_ALL]);
        }
    }

    public function rules(): array
    {
        $isRange = $this->input('coverage') === Holiday::COVERAGE_RANGE;
        $current = $this->route('holiday');

        return [
            'name'         => 'required|string|max:150',
            'holiday_date' => [
                'required',
                'date',
                Rule::unique('holidays', 'holiday_date')
                    ->where('type', $this->input('type'))
                    ->where('applies_to', $this->input('applies_to'))
                    ->ignore($current?->id),
            ],
            'type'         => ['required', Rule::in(Holiday::TYPES)],
            'applies_to'   => ['required', Rule::in(Holiday::AUDIENCES)],
            'coverage'     => ['required', Rule::in(Holiday::COVERAGES)],
            'start_time'   => $isRange ? 'required|date_format:H:i' : 'nullable',
            'end_time'     => $isRange ? 'required|date_format:H:i|after:start_time' : 'nullable',
            'is_recurring' => 'boolean',
            'description'  => 'nullable|string|max:500',
            'is_active'    => 'boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'holiday_date.unique' => 'A holiday of this type is already recorded on that date for the same employees.',
            'end_time.after'      => 'The end time must be later than the start time.',
        ];
    }

    /** Validated data with the time window cleared unless coverage is a custom range. */
    public function holidayData(): array
    {
        $data = $this->validated();

        if (($data['coverage'] ?? null) !== Holiday::COVERAGE_RANGE) {
            $data['start_time'] = null;
            $data['end_time']   = null;
        }

        return $data;
    }
}
