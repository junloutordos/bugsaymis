<?php

namespace App\Http\Controllers\RequestCenter;

use App\Models\RequestCenter\DocumentType;

trait FilingRules
{
    protected function filingRules(): array
    {
        return [
            'purpose' => ['required', 'string', 'max:500'],
            'documents' => ['required', 'array', 'min:1', 'max:12'],
            'documents.*' => ['integer'],
            'pages' => ['nullable', 'array'],
            'pages.*' => ['integer', 'min:1', 'max:200'],
            'attachments' => ['nullable', 'array', 'max:6'],
            'attachments.*.key' => ['required', 'string', 'max:40'],
            'attachments.*.name' => ['required', 'string', 'max:255'],
            'attachments.*.data_uri' => ['required', 'string'],
        ];
    }

    /** Documents offered to one audience, as the filing screens need them. */
    protected function catalogue(string ...$audiences): array
    {
        return DocumentType::where('is_active', true)->orderBy('id')->get()
            ->filter(fn (DocumentType $t) => array_intersect($audiences, $t->audiences))
            ->map(fn (DocumentType $t) => $t->only(['id', 'name', 'description', 'audiences', 'fee', 'fee_unit', 'arta_class', 'processing_days', 'requirements']))
            ->values()->all();
    }
}
