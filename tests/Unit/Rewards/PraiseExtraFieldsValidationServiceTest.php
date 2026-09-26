<?php

namespace Tests\Unit\Rewards;

use App\Services\Rewards\PraiseExtraFieldsValidationService;
use Tests\TestCase;

class PraiseExtraFieldsValidationServiceTest extends TestCase
{
    public function test_returns_empty_rules_for_award_types_with_no_extra_fields(): void
    {
        $this->assertSame([], (new PraiseExtraFieldsValidationService())->rulesFor('KAGADLINGAN'));
        $this->assertSame([], (new PraiseExtraFieldsValidationService())->rulesFor('OUTSTANDING-L1'));
    }

    public function test_returns_rules_for_each_of_the_five_extra_fields_award_types(): void
    {
        $service = new PraiseExtraFieldsValidationService();

        foreach (['STI-PATENTS', 'STI-INNOVATIONS', 'PUBLICATION', 'RESEARCH-IMPACT', 'COMMUNITY-IMPACT'] as $code) {
            $this->assertNotEmpty($service->rulesFor($code), "Expected validation rules for {$code}");
        }
    }

    public function test_research_impact_requires_h_index_and_scholar_url(): void
    {
        $rules = (new PraiseExtraFieldsValidationService())->rulesFor('RESEARCH-IMPACT');

        $this->assertArrayHasKey('extra_fields.h_index', $rules);
        $this->assertArrayHasKey('extra_fields.google_scholar_url', $rules);
    }
}
