<?php

namespace App\Services\RequestCenter;

use App\Models\CsmResponse;
use App\Models\RequestCenter\RecordRequest;
use App\Models\RequestCenter\Ticket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Client Satisfaction Measurement for a released request or a queue visit, stored with the other CSM answers. */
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

    private const SERVICES = ['A' => 'alumni_credentials', 'S' => 'school_credentials', 'I' => 'personnel_documents'];

    public function answered(Model $subject): bool
    {
        return CsmResponse::where('respondable_type', $subject::class)->where('respondable_id', $subject->getKey())->exists();
    }

    /** A visit that claimed a released document is rated as that request, so it is asked once. */
    public function subjectOfVisit(Ticket $ticket): Model
    {
        return $ticket->request?->status === 'released' ? $ticket->request : $ticket;
    }

    public function canRateVisit(Ticket $ticket): bool
    {
        return $ticket->status === 'done' && ! $this->answered($this->subjectOfVisit($ticket));
    }

    /** One answer per request; a second submission is ignored. */
    public function record(RecordRequest $request, array $data): void
    {
        DB::transaction(function () use ($request, $data) {
            $request = RecordRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            abort_unless($request->status === 'released', 409, 'The survey opens once your document is released.');
            $this->store($request, $data, [
                'user_id' => $request->user_id,
                'date_of_transaction' => $request->released_at->toDateString(),
                'office_availed' => $request->items()->with('steps')->first()->steps->first()->role_name,
                'service_availed' => [self::SERVICES[$request->series]],
            ]);
        });
    }

    public function recordVisit(Ticket $ticket, array $data): void
    {
        abort_unless($ticket->status === 'done', 409, 'The survey opens once your visit is finished.');
        $subject = $this->subjectOfVisit($ticket);
        if ($subject instanceof RecordRequest) {
            $this->record($subject, $data);

            return;
        }
        DB::transaction(function () use ($ticket, $data) {
            $ticket = Ticket::with('line')->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $this->store($ticket, $data, [
                'user_id' => null,
                'date_of_transaction' => $ticket->day->toDateString(),
                'office_availed' => $ticket->line->name,
                'service_availed' => ['office_transaction'],
            ]);
        });
    }

    /** Call inside a transaction that holds a lock on the subject. */
    private function store(Model $subject, array $data, array $about): void
    {
        if ($this->answered($subject)) {
            return;
        }
        $aware = $data['cc1'] <= 3;

        CsmResponse::create(array_merge($data, $about, [
            'cc2' => $aware ? ($data['cc2'] ?? null) : null,
            'cc3' => $aware ? ($data['cc3'] ?? null) : null,
            'respondable_type' => $subject::class,
            'respondable_id' => $subject->getKey(),
        ]));
    }
}
