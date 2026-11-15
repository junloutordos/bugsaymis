<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\SearchHelpTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Found by running real models: they pass whole questions to search_help, and the strict every-word match found nothing. */
class HelpSearchNaturalQuestionsTest extends TestCase
{
    use RefreshDatabase;

    private function filer(): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'Staff']);
        foreach (['hr.leave.file', 'hr.leave.view'] as $p) {
            $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $p], ['module' => 'HR', 'description' => $p])->id]);
        }
        $user->roles()->attach($role);

        return $user->fresh();
    }

    /** @dataProvider questions */
    public function test_whole_questions_still_find_the_leave_article(string $question): void
    {
        $out = app(SearchHelpTool::class)->execute($this->filer(), ['query' => $question]);

        $this->assertArrayHasKey('articles', $out, "no article for: {$question}");
        $this->assertSame('leave-applications', $out['articles'][0]['slug'], $question);
    }

    public static function questions(): array
    {
        return [
            ['How do I file a vacation leave application?'],
            ['paano mag-file ng sick leave'],
            ['where can I apply for leave and how does the approval work'],
            ['steps to file leave'],
        ];
    }

    public function test_a_question_with_nothing_relevant_still_says_so(): void
    {
        $out = app(SearchHelpTool::class)->execute($this->filer(), ['query' => 'how do I bake a chocolate cake']);

        $this->assertSame(['note' => 'No help article covers this yet for your account.'], $out);
    }

    public function test_the_filtering_by_role_still_applies_to_natural_questions(): void
    {
        $plain = User::factory()->create();

        $out = app(SearchHelpTool::class)->execute($plain, ['query' => 'how do I grant or block someone from using dyna']);

        $this->assertNotContains('dyna-access', array_column($out['articles'] ?? [], 'slug'), 'the Administrator-only article leaked');
    }
}
