<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\ExplainModuleTool;
use App\Services\Atlas\Dyna\Tools\SearchHelpTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Atlas\Dyna\Concerns\AssertsJsonSafeToolResult;
use Tests\TestCase;

class HelpKnowledgeToolsTest extends TestCase
{
    use AssertsJsonSafeToolResult;
    use RefreshDatabase;

    private function userWith(array $roles = [], array $permissions = []): User
    {
        $user = User::factory()->create();
        foreach ($roles as $name) {
            $role = Role::firstOrCreate(['name' => $name]);
            foreach ($permissions as $p) {
                $perm = Permission::firstOrCreate(['name' => $p], ['module' => 'T', 'description' => $p]);
                $role->permissions()->syncWithoutDetaching([$perm->id]);
            }
            $user->roles()->attach($role);
        }

        return $user->fresh();
    }

    public function test_search_help_returns_the_leave_steps_and_a_link_for_someone_who_can_file(): void
    {
        $user = $this->userWith(['Staff'], ['hr.leave.file', 'hr.leave.view']);

        $result = app(SearchHelpTool::class)->execute($user, ['query' => 'how do I file a leave']);

        $this->assertNoNonScalarLeaves($result);
        $this->assertSame('leave-applications', $result['articles'][0]['slug']);
        $this->assertNotEmpty($result['articles'][0]['tasks'][0]['steps']);
        $this->assertStringContainsString('/', $result['articles'][0]['url']);
        $this->assertLessThanOrEqual(3, count($result['articles']));
    }

    public function test_search_help_hides_an_article_the_user_cannot_access(): void
    {
        $plain = $this->userWith(['Staff']);

        $result = app(SearchHelpTool::class)->execute($plain, ['query' => 'dyna access grant block limit']);

        // Relevant public articles may still come back; the Administrator-only one must not.
        $slugs = array_column($result['articles'] ?? [], 'slug');
        $this->assertNotContains('dyna-access', $slugs);
    }

    public function test_search_help_shows_the_admin_article_to_an_administrator(): void
    {
        $admin = $this->userWith(['Administrator']);

        $result = app(SearchHelpTool::class)->execute($admin, ['query' => 'dyna access grant block limit']);

        $this->assertSame('dyna-access', $result['articles'][0]['slug']);
    }

    public function test_search_help_requires_a_query(): void
    {
        $result = app(SearchHelpTool::class)->execute($this->userWith(['Staff']), ['query' => '  ']);

        $this->assertArrayHasKey('error', $result);
    }

    public function test_explain_module_describes_an_accessible_module(): void
    {
        $user = $this->userWith(['Staff'], ['hr.leave.file', 'hr.leave.view']);

        $result = app(ExplainModuleTool::class)->execute($user, ['module' => 'leave applications']);

        $this->assertNoNonScalarLeaves($result);
        $this->assertSame('Leave applications', $result['name']);
        $this->assertNotEmpty($result['overview']);
        $this->assertNotEmpty($result['who_can_use']);
    }

    public function test_explain_module_for_an_inaccessible_module_leaks_nothing(): void
    {
        $plain = $this->userWith(['Staff']);

        $result = app(ExplainModuleTool::class)->execute($plain, ['module' => 'kill switch']);

        $this->assertSame(['note' => "That module isn't available for your account, or isn't documented yet."], $result);
    }

    public function test_search_help_returns_every_task_of_the_article_and_a_guide_card_for_the_best_one(): void
    {
        $user = $this->userWith(['Staff'], ['hr.leave.file', 'hr.leave.view']);

        $out = app(SearchHelpTool::class)->execute($user, ['query' => 'how do I file a leave application']);

        $article = $out['articles'][0];
        $this->assertGreaterThan(2, count($article['tasks']), 'the whole guide, not a trimmed slice');
        $this->assertNotEmpty($article['flow']);

        $cards = collect($out['ui']);
        $guide = $cards->firstWhere('type', 'guide');
        $this->assertSame('File a leave application', $guide['title']);
        $this->assertGreaterThanOrEqual(4, count($guide['steps']));
        $this->assertStringStartsWith('Open Human Resource', $guide['steps'][0]);
        $this->assertNotEmpty($guide['url']);
        $this->assertNotEmpty($guide['others'], 'other guides in the same article are offered');

        $flow = $cards->firstWhere('type', 'flow');
        $this->assertSame(['You file', 'HR certifies credits', 'Division Chief forwards', 'Campus Director approves'], $flow['stages']);
    }

    public function test_explain_module_shows_the_approval_flow_as_a_card(): void
    {
        $user = $this->userWith(['Staff'], ['hr.leave.file', 'hr.leave.view']);

        $out = app(ExplainModuleTool::class)->execute($user, ['module' => 'leave applications']);

        $this->assertSame('flow', $out['ui'][0]['type']);
    }
}
