<?php

namespace App\Services\Rewards;

class PraiseExtraFieldsValidationService
{
    public function rulesFor(string $awardTypeCode): array
    {
        return match ($awardTypeCode) {
            'STI-PATENTS' => [
                'extra_fields.invention_type' => 'required|in:patent,utility_model,industrial_design',
                'extra_fields.title' => 'required|string|max:255',
                'extra_fields.registration_no' => 'required|string|max:100',
                'extra_fields.date_issued' => 'required|date',
                'extra_fields.description' => 'required|string',
            ],
            'STI-INNOVATIONS' => [
                'extra_fields.title' => 'required|string|max:255',
                'extra_fields.description' => 'required|string',
                'extra_fields.units_using' => 'required|integer|min:1',
                'extra_fields.months_in_use' => 'required|integer|min:1',
                'extra_fields.internal_development_certified' => 'required|boolean',
            ],
            'PUBLICATION' => [
                'extra_fields.journal_title' => 'required|string|max:255',
                'extra_fields.issn' => 'nullable|string|max:20',
                'extra_fields.publisher' => 'required|string|max:255',
                'extra_fields.journal_website' => 'nullable|url',
                'extra_fields.year' => 'required|integer|min:1900|max:' . (date('Y') + 1),
                'extra_fields.volume' => 'nullable|string|max:50',
                'extra_fields.number' => 'nullable|string|max:50',
                'extra_fields.pagination' => 'nullable|string|max:50',
                'extra_fields.doi' => 'nullable|string|max:255',
                'extra_fields.authorship_role' => 'required|in:lead,co-author,senior',
                'extra_fields.abstract' => 'required|string',
                'extra_fields.impact_factor' => 'nullable|numeric|min:0',
                'extra_fields.quartile' => 'nullable|string|max:10',
                'extra_fields.indexed_in' => 'nullable|string|max:255',
            ],
            'RESEARCH-IMPACT' => [
                'extra_fields.h_index' => 'required|integer|min:0',
                'extra_fields.google_scholar_url' => 'required|url',
            ],
            'COMMUNITY-IMPACT' => [
                'extra_fields.project_title' => 'required|string|max:255',
                'extra_fields.rationale' => 'required|string',
                'extra_fields.major_outputs' => 'required|string',
                'extra_fields.beneficiaries_description' => 'required|string',
                'extra_fields.alignment_to_mission' => 'required|string',
                'extra_fields.duration_start' => 'required|date',
                'extra_fields.duration_end' => 'nullable|date|after_or_equal:extra_fields.duration_start',
                'extra_fields.is_ongoing' => 'required|boolean',
                'extra_fields.funding_institutions' => 'nullable|array',
                'extra_fields.funding_institutions.*.name' => 'required_with:extra_fields.funding_institutions|string|max:255',
                'extra_fields.funding_institutions.*.amount' => 'required_with:extra_fields.funding_institutions|numeric|min:0',
                'extra_fields.expenses_incurred' => 'nullable|string',
                'extra_fields.collaborators' => 'nullable|array',
                'extra_fields.collaborators.*.name' => 'required_with:extra_fields.collaborators|string|max:255',
                'extra_fields.collaborators.*.role' => 'required_with:extra_fields.collaborators|string|max:255',
                'extra_fields.project_leader' => 'required|array',
                'extra_fields.project_leader.name' => 'required|string|max:255',
                'extra_fields.project_leader.role' => 'required|string|max:255',
                'extra_fields.project_members' => 'nullable|array',
                'extra_fields.project_members.*.name' => 'required_with:extra_fields.project_members|string|max:255',
                'extra_fields.project_members.*.role' => 'required_with:extra_fields.project_members|string|max:255',
                'extra_fields.ethical_considerations' => 'required|string',
                'extra_fields.risk_mitigation' => 'required|string',
            ],
            default => [],
        };
    }
}
