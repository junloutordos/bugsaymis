<?php

namespace App\Http\Requests\ResidenceHall;

use App\Services\ResidenceHall\ClinicReferralService;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;

class StoreClinicReferralRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission('rh.clinic-referrals.submit') ?? false;
    }

    public function rules(): array
    {
        return [
            'referred_at'                => ['required', 'date_format:Y-m-d\TH:i', $this->windowRule()],
            'referred_by_type'           => ['required', 'in:self,referrer'],
            'referrer_id'                => ['required_if:referred_by_type,referrer', 'nullable', 'integer'],
            'referred_to_user_id'        => ['required', 'integer'],
            'entries'                    => ['required', 'array', 'min:1', 'max:15'],
            'entries.*.rh_intern_id'     => ['required', 'integer', 'distinct'],
            'entries.*.complaints'       => ['required', 'string', 'max:2000'],
            'entries.*.intervention'     => ['required', 'string', 'max:2000'],
            'entries.*.remarks'          => ['nullable', 'string', 'max:2000'],
            'entries.*.photos'           => ['nullable', 'array', 'max:' . ClinicReferralService::MAX_PHOTOS],
            'entries.*.photos.*'         => ['string'],
        ];
    }

    public function messages(): array
    {
        return [
            'entries.*.rh_intern_id.required' => 'Choose a dormer.',
            'entries.*.rh_intern_id.distinct' => 'This dormer is already on the form.',
            'entries.*.complaints.required'   => 'Describe the complaint or symptoms.',
            'entries.*.intervention.required' => 'Enter the medication or intervention given, or write None.',
        ];
    }

    public function referredAt(): Carbon
    {
        return Carbon::createFromFormat('Y-m-d\TH:i', $this->input('referred_at'), config('app.timezone'));
    }

    /** Not in the future (5 minutes of clock drift allowed) and not older than the back-dating limit. */
    private function windowRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            try {
                $at = Carbon::createFromFormat('Y-m-d\TH:i', (string) $value, config('app.timezone'));
            } catch (\Throwable) {
                return;
            }
            if ($at->gt(now()->addMinutes(5))) {
                $fail('The date and time cannot be in the future.');
            } elseif ($at->lt(now()->subDays(ClinicReferralService::BACKDATE_LIMIT_DAYS))) {
                $fail('Referrals can be back-dated by at most ' . ClinicReferralService::BACKDATE_LIMIT_DAYS . ' days.');
            }
        };
    }
}
