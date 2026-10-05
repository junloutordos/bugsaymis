<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HelpCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class HelpCenterTest extends TestCase
{
    use RefreshDatabase;

    // ── Content integrity ────────────────────────────────────────────────────

    public function test_every_article_follows_the_schema(): void
    {
        $svc = app(HelpCenterService::class);
        $groups = array_column($svc->groups(), 'id');
        $icons = $this->iconNames();
        $slugs = [];

        foreach ($svc->all() as $slug => $m) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $slug, "bad slug {$slug}");
            $this->assertNotContains($slug, $slugs, "duplicate slug {$slug}");
            $slugs[] = $slug;

            foreach (['title', 'group', 'icon', 'summary', 'overview', 'tasks', 'updated'] as $key) {
                $this->assertNotEmpty($m[$key] ?? null, "{$slug}: missing {$key}");
            }
            $this->assertContains($m['group'], $groups, "{$slug}: unknown group");
            $this->assertContains($m['icon'], $icons, "{$slug}: icon {$m['icon']} is not in helpIcons.js");
            $this->assertIsArray($m['access'] ?? null, "{$slug}: access must be an array");
            $this->assertNotEmpty($m['audience'] ?? null, "{$slug}: missing audience");

            $taskIds = [];
            foreach ($m['tasks'] as $t) {
                $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $t['id'] ?? '', "{$slug}: bad task id");
                $this->assertNotContains($t['id'], $taskIds, "{$slug}: duplicate task id {$t['id']}");
                $taskIds[] = $t['id'];
                $this->assertNotEmpty($t['title'] ?? null, "{$slug}/{$t['id']}: missing title");
                $this->assertNotEmpty($t['steps'] ?? null, "{$slug}/{$t['id']}: no steps");
                foreach ($t['steps'] as $step) {
                    $this->assertIsString($step);
                }
            }
            // anchors that the page itself uses
            $this->assertNotContains('overview', $taskIds);
            $this->assertNotContains('problems', $taskIds);
            $this->assertNotContains('related', $taskIds);
            $this->assertNotContains('flow', $taskIds);

            foreach ($m['problems'] ?? [] as $p) {
                $this->assertNotEmpty($p['q'] ?? null);
                $this->assertNotEmpty($p['a'] ?? null);
            }
        }

        foreach ($svc->all() as $slug => $m) {
            foreach ($m['related'] ?? [] as $rel) {
                $this->assertArrayHasKey($rel, $svc->all(), "{$slug}: related slug {$rel} does not exist");
            }
        }
    }

    public function test_every_article_route_name_exists(): void
    {
        foreach (app(HelpCenterService::class)->all() as $slug => $m) {
            if (! empty($m['route'])) {
                $this->assertTrue(Route::has($m['route']), "{$slug}: route {$m['route']} does not exist");
            }
        }
    }

    public function test_no_emoji_or_filler_in_content(): void
    {
        $text = json_encode(app(HelpCenterService::class)->all(), JSON_UNESCAPED_UNICODE);
        $this->assertSame(0, preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text), 'content contains emoji');
    }

    // ── Access filtering ─────────────────────────────────────────────────────

    public function test_plain_user_only_sees_open_modules(): void
    {
        $user = User::factory()->create();

        $tree = app(HelpCenterService::class)->tree($user, false);
        $slugs = collect($tree)->flatMap(fn ($g) => collect($g['modules'])->pluck('slug'))->all();

        $this->assertContains('signing-in', $slugs);
        $this->assertNotContains('users-and-roles', $slugs);
        $this->assertNotContains('payroll', $slugs);
    }

    public function test_show_all_includes_restricted_modules_flagged(): void
    {
        $user = User::factory()->create();

        $tree = app(HelpCenterService::class)->tree($user, true);
        $payroll = collect($tree)->flatMap(fn ($g) => $g['modules'])->firstWhere('slug', 'payroll');

        $this->assertNotNull($payroll);
        $this->assertTrue($payroll['restricted']);
    }

    public function test_permission_or_role_unlocks_a_module(): void
    {
        $role = Role::firstOrCreate(['name' => 'Help Tester']);
        $perm = Permission::firstOrCreate(['name' => 'hr.gatepass.view'], ['module' => 'HR', 'description' => 'x']);
        $role->permissions()->syncWithoutDetaching([$perm->id]);
        $user = User::factory()->create();
        $user->roles()->attach($role);

        $svc = app(HelpCenterService::class);
        $this->assertTrue($svc->canAccess($user->fresh(), $svc->find('gate-pass')));
        $this->assertFalse($svc->canAccess($user->fresh(), $svc->find('payroll')));
    }

    public function test_administrator_sees_everything(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        $svc = app(HelpCenterService::class);
        $count = collect($svc->tree($admin->fresh(), false))->sum(fn ($g) => count($g['modules']));

        $this->assertSame(count($svc->all()), $count);
    }

    // ── Pages and search ─────────────────────────────────────────────────────

    public function test_index_and_article_pages_render(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('docs.index'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Docs/Index')->has('tree')->where('showAll', false));

        $this->actingAs($user)->get(route('docs.show', 'signing-in'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->component('Docs/Show')
                ->where('article.slug', 'signing-in')
                ->has('article.tasks')
                ->has('tree'));
    }

    public function test_unknown_article_is_404(): void
    {
        $this->actingAs(User::factory()->create())->get('/docs/does-not-exist')->assertNotFound();
    }

    public function test_restricted_article_has_no_open_link(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('docs.show', 'payroll'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('article.restricted', true)->where('article.url', null));
    }

    public function test_guests_cannot_open_the_help_center(): void
    {
        $this->get(route('docs.index'))->assertRedirect();
    }

    public function test_search_ranks_titles_and_finds_steps(): void
    {
        $user = User::factory()->create();

        $byTitle = $this->actingAs($user)->getJson(route('docs.search', ['q' => 'notifications']))->json('results');
        $this->assertSame('notifications', $byTitle[0]['slug']);

        $bySteps = $this->actingAs($user)->getJson(route('docs.search', ['q' => 'hold to confirm']))->json('results');
        $this->assertContains('sos-emergency', array_column($bySteps, 'slug'));
        $this->assertNotNull($bySteps[0]['snippet']);
    }

    public function test_search_respects_access_and_needs_two_characters(): void
    {
        $user = User::factory()->create();

        $hidden = $this->actingAs($user)->getJson(route('docs.search', ['q' => 'payslip']))->json('results');
        $this->assertNotContains('payroll', array_column($hidden, 'slug'));

        $all = $this->actingAs($user)->getJson(route('docs.search', ['q' => 'payslip', 'all' => 1]))->json('results');
        $this->assertContains('payroll', array_column($all, 'slug'));

        $this->assertSame([], $this->actingAs($user)->getJson(route('docs.search', ['q' => 'a']))->json('results'));
    }

    private function iconNames(): array
    {
        $js = file_get_contents(resource_path('js/Components/Help/helpIcons.js'));
        preg_match('/const icons = \{(.*?)\}/s', $js, $m);
        preg_match_all('/\b([A-Za-z0-9]+Icon)\b/', $m[1], $names);

        return array_unique($names[1]);
    }
}
