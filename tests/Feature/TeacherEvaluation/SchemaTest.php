<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Form;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_cid17_form_is_seeded_with_21_items_in_6_sections(): void
    {
        $form = Form::where('code', 'PSHS-00-F-CID-17')->firstOrFail();
        $sections = $form->sections()->with('items')->get();

        $this->assertSame('published', $form->status);
        $this->assertSame([3, 3, 5, 4, 4, 2], $sections->pluck('weight')->all());
        $this->assertSame([3, 3, 5, 4, 4, 2], $sections->map(fn ($s) => $s->items->count())->all());
        $this->assertSame(21, $sections->sum(fn ($s) => $s->items->count()));
    }

    public function test_response_tables_carry_no_student_link_or_timestamps(): void
    {
        foreach (['teacher_eval_responses', 'teacher_eval_response_items'] as $table) {
            $cols = Schema::getColumnListing($table);
            $this->assertNotEmpty($cols, "$table must exist");
            foreach (['student_id', 'user_id', 'task_id', 'created_at', 'updated_at'] as $forbidden) {
                $this->assertNotContains($forbidden, $cols, "$table must not have $forbidden");
            }
        }
        $this->assertNotContains('updated_at', Schema::getColumnListing('teacher_eval_tasks'));
        $this->assertNotContains('response_id', Schema::getColumnListing('teacher_eval_tasks'));
    }
}
