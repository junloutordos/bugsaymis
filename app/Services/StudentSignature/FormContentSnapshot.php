<?php

namespace App\Services\StudentSignature;

use App\Models\ALP\AlpDocument;
use App\Models\ALP\AlpReport;

/**
 * What an officer is actually signing: a canonical (sorted-key) JSON of the form's printed content. The signature's
 * hash is taken over this, and a form whose current snapshot no longer matches the signed hash is "stale".
 * Workflow fields (status, timestamps, signatures) are deliberately NOT part of it.
 */
class FormContentSnapshot
{
    public function canonical(AlpDocument|AlpReport $form): string
    {
        $form->loadMissing(['cycle.program', 'cycle.schoolYear']);
        $cycle = $form->cycle;

        $snapshot = [
            'form' => $form instanceof AlpDocument ? 'document:'.$form->document_type : 'report:'.$form->report_type,
            'form_id' => $form->id,
            'form_code' => $form->form_code,
            'version' => $form->version_no,
            'revision' => $form->revision_no,
            'cycle_id' => $form->alp_program_cycle_id,
            'program' => $cycle?->program?->name,
            'school_year' => $cycle?->schoolYear?->name,
        ];

        if ($form instanceof AlpReport) {
            $snapshot['period'] = $form->period;
            $snapshot['data'] = $form->data ?? []; // the figures the report prints (server-computed)
        } elseif ($form->document_type === 'calendar') {
            // The calendar prints the cycle's activities live (alp.forms.document-30).
            $snapshot['activities'] = $cycle->activities()->orderBy('id')->get()->map(fn ($a) => [
                'id' => $a->id,
                'title' => $a->title,
                'semester' => $a->semester,
                'start_date' => $a->start_date?->toDateString(),
                'end_date' => $a->end_date?->toDateString(),
                'venue' => $a->venue,
                'learning_outcomes' => $a->learning_outcomes,
                'target_participants' => $a->target_participants,
                'budget_amount' => (string) $a->budget_amount,
                'resources_needed' => $a->resources_needed,
            ])->all();
        } else {
            $snapshot['content'] = $form->content ?? [];
        }

        return json_encode($this->sorted($snapshot), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function hash(AlpDocument|AlpReport $form): string
    {
        return hash('sha256', $this->canonical($form));
    }

    /** Sort object keys recursively; list order is meaningful and kept. */
    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(fn ($v) => $this->sorted($v), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
