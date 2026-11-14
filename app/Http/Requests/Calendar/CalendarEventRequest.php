<?php

namespace App\Http\Requests\Calendar;

use App\Services\Calendar\PersonalCalendarService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CalendarEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route middleware (auth + employee) and the controller's ownership scope gate access
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'location' => ['nullable', 'string', 'max:255'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at'],
            'all_day' => ['boolean'],
            'color' => ['nullable', Rule::in(PersonalCalendarService::COLORS)],
            'reminders' => ['nullable', 'array', 'max:5'],
            'reminders.*.minutes_before' => ['required', 'integer', 'min:0', 'max:43200'],
            'reminders.*.channels' => ['required', 'array', 'min:1'],
            'reminders.*.channels.*' => ['required', Rule::in(PersonalCalendarService::CHANNELS)],
        ];
    }
}
