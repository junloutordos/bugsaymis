<?php

namespace Tests\Feature\HR;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Employee statements: publish, confirm / concern, HR resolution, window lifecycle. */
class HazardStatementServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_statement_tables_and_review_columns_exist(): void
    {
        $this->assertTrue(Schema::hasTable('hazard_employee_statements'));
        $this->assertTrue(Schema::hasTable('hazard_statement_messages'));
        $this->assertTrue(Schema::hasColumns('hazard_period_reviews', [
            'employee_review_opened_at', 'feedback_deadline', 'employee_review_closed_at',
        ]));
    }
}
