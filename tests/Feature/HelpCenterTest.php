<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\HelpCenterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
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

    // ── In-page guide: route mapping ─────────────────────────────────────────

    public function test_route_patterns_page_tasks_and_tours_follow_the_schema(): void
    {
        $svc = app(HelpCenterService::class);
        $names = $this->routeNames();

        foreach ($svc->all() as $slug => $m) {
            foreach ($m['routes'] ?? [] as $pattern) {
                $this->assertTrue($this->anyMatch($pattern, $names), "{$slug}: routes pattern {$pattern} matches no route");
            }

            $taskIds = array_column($m['tasks'], 'id');
            foreach ($m['page_tasks'] ?? [] as $pattern => $taskId) {
                $this->assertContains($taskId, $taskIds, "{$slug}: page_tasks {$pattern} points to unknown task {$taskId}");
                $this->assertTrue($this->anyMatch($pattern, $names), "{$slug}: page_tasks pattern {$pattern} matches no route");
            }

            $tourIds = [];
            foreach ($m['tours'] ?? [] as $tour) {
                $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $tour['id'] ?? '', "{$slug}: bad tour id");
                $this->assertNotContains($tour['id'], $tourIds, "{$slug}: duplicate tour id");
                $tourIds[] = $tour['id'];
                $this->assertNotEmpty($tour['title'] ?? null, "{$slug}/{$tour['id']}: tour title");
                $this->assertNotEmpty($tour['routes'] ?? null, "{$slug}/{$tour['id']}: tour needs routes");
                foreach ($tour['routes'] as $pattern) {
                    $this->assertTrue($this->anyMatch($pattern, $names), "{$slug}/{$tour['id']}: tour route {$pattern} matches no route");
                }
                $this->assertGreaterThanOrEqual(3, count($tour['steps'] ?? []), "{$slug}/{$tour['id']}: too few steps");
                foreach ($tour['steps'] as $i => $step) {
                    $this->assertNotEmpty($step['title'] ?? null, "{$slug}/{$tour['id']} step {$i}: title");
                    $this->assertNotEmpty($step['body'] ?? null, "{$slug}/{$tour['id']} step {$i}: body");
                    if (($step['target'] ?? null) !== null) {
                        $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', $step['target']);
                    }
                }
            }
        }
    }

    public function test_every_tour_anchor_exists_in_its_page_source(): void
    {
        // A tour step whose data-help anchor was removed from the page would silently vanish.
        $source = '';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('js/Pages')));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'vue') {
                $source .= file_get_contents($file->getPathname());
            }
        }

        // The sidebar is data, not a page: an item's `helpAnchor: "x"` renders as data-help="x".
        $source .= preg_replace('/helpAnchor: "([^"]+)"/', 'data-help="$1"', file_get_contents(resource_path('js/Layouts/navigation.js')));

        foreach (app(HelpCenterService::class)->all() as $slug => $m) {
            foreach ($m['tours'] ?? [] as $tour) {
                foreach ($tour['steps'] as $step) {
                    if (! empty($step['target'])) {
                        $this->assertStringContainsString(
                            'data-help="'.$step['target'].'"',
                            $source,
                            "{$slug}/{$tour['id']}: no page has data-help=\"{$step['target']}\"",
                        );
                    }
                }
            }
        }
    }

    public function test_public_articles_only_reveal_public_content(): void
    {
        $svc = app(HelpCenterService::class);
        $public = array_filter($svc->all(), fn ($m) => ! empty($m['public']));
        $this->assertNotEmpty($public, 'expected at least one public article');

        foreach ($public as $slug => $m) {
            $this->assertSame([], array_merge($m['access']['permissions'] ?? [], $m['access']['roles'] ?? []), "{$slug}: public articles must be open to everyone");
            foreach ($m['related'] ?? [] as $rel) {
                $this->assertNotEmpty($svc->find($rel)['public'] ?? null, "{$slug}: public article relates to non-public {$rel}");
            }
            $payload = $svc->article(null, $m);
            $this->assertNull($payload['url'], "{$slug}: public payload must not link into the app");
            $this->assertFalse($payload['restricted']);
        }
    }

    public function test_every_sidebar_page_has_a_guide(): void
    {
        preg_match_all('/routeName:\s*["\']([^"\']+)["\']/', file_get_contents(resource_path('js/Layouts/navigation.js')), $m);
        $svc = app(HelpCenterService::class);

        $missing = [];
        foreach (array_unique($m[1]) as $name) {
            if (! $svc->forRoute($name)) {
                $missing[] = $name;
            }
        }

        $this->assertSame([], $missing, 'Sidebar pages without a Help Center article: '.implode(', ', $missing));
    }

    public function test_most_specific_route_pattern_wins(): void
    {
        $svc = app(HelpCenterService::class);

        $this->assertSame('leave-applications', $svc->forRoute('hr.leave.index')['slug']);
        $this->assertSame('lates-and-undertime', $svc->forRoute('hr.leave-credits.tardiness')['slug']);
        $this->assertSame('leave-credits', $svc->forRoute('hr.leave-credits.my')['slug']);
        $this->assertNull($svc->forRoute('no.such.route'));
        $this->assertNull($svc->forRoute(null));
    }

    public function test_page_task_is_resolved_for_the_page(): void
    {
        $hit = app(HelpCenterService::class)->forRoute('hr.leave.create');

        $this->assertSame('leave-applications', $hit['slug']);
        $this->assertSame('file-leave', $hit['task']);
    }

    public function test_context_for_hides_staff_guides_from_guests(): void
    {
        $svc = app(HelpCenterService::class);

        $this->assertNull($svc->contextFor('hr.leave.index', null));
        $this->assertSame('leave-applications', $svc->contextFor('hr.leave.index', User::factory()->create())['slug']);

        $guest = $svc->contextFor('student-portal.dashboard', null);
        $this->assertSame('student-portal', $guest['slug']);
        $this->assertSame(route('help.public', 'student-portal'), $guest['panelUrl']);
        $this->assertNull($guest['fullUrl']);
    }

    public function test_pages_share_the_help_context(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p->where('help.slug', 'personal-dashboard')
                ->where('help.panelUrl', route('docs.panel', 'personal-dashboard')));
    }

    // ── In-page guide: panel endpoints ───────────────────────────────────────

    public function test_panel_returns_the_article_with_tours_for_the_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson(route('docs.panel', ['slug' => 'leave-applications', 'page' => 'hr.leave.index']))
            ->assertOk()
            ->assertJsonPath('slug', 'leave-applications')
            ->assertJsonStructure(['tasks', 'overview', 'problems', 'flow', 'tours', 'task', 'updated'])
            ->assertJson(fn ($json) => $json->has('tours', 1)->etc());

        // The tour belongs to hr.leave.index only.
        $this->actingAs($user)->getJson(route('docs.panel', ['slug' => 'leave-applications', 'page' => 'hr.leave.create']))
            ->assertOk()
            ->assertJsonPath('task', 'file-leave')
            ->assertJsonCount(0, 'tours');
    }

    public function test_panel_requires_sign_in_and_404s_unknown_slugs(): void
    {
        $this->getJson(route('docs.panel', 'leave-applications'))->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/docs/does-not-exist/panel')->assertNotFound();
    }

    public function test_public_panel_serves_only_public_articles(): void
    {
        $this->getJson(route('help.public', 'student-portal'))
            ->assertOk()
            ->assertJsonPath('slug', 'student-portal')
            ->assertJsonPath('url', null);

        // A staff-only guide must not leak to signed-out visitors.
        $this->getJson(route('help.public', 'payroll'))->assertNotFound();
        $this->getJson(route('help.public', 'leave-applications'))->assertNotFound();
        $this->getJson('/help/public/does-not-exist')->assertNotFound();
    }

    public function test_page_hint_is_sanitised(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson(route('docs.panel', ['slug' => 'leave-applications', 'page' => '../../etc/passwd']))
            ->assertOk()
            ->assertJsonPath('task', null)
            ->assertJsonCount(0, 'tours');
    }

    // ── In-page guide: feedback ──────────────────────────────────────────────

    public function test_signed_in_user_can_leave_feedback(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('help.feedback'), [
            'slug' => 'leave-applications', 'rating' => 'not_helpful',
            'comment' => '  Missing the cancel step  ', 'route_name' => 'hr.leave.index',
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertDatabaseHas('help_feedback', [
            'article_slug' => 'leave-applications', 'rating' => 'not_helpful',
            'comment' => 'Missing the cancel step', 'user_id' => $user->id, 'context' => 'staff',
        ]);
    }

    public function test_guest_can_rate_public_guides_only(): void
    {
        $this->postJson(route('help.feedback'), ['slug' => 'student-portal', 'rating' => 'helpful'])->assertOk();
        $this->assertDatabaseHas('help_feedback', ['article_slug' => 'student-portal', 'user_id' => null, 'context' => 'public']);

        $this->postJson(route('help.feedback'), ['slug' => 'payroll', 'rating' => 'helpful'])->assertNotFound();
        $this->assertDatabaseMissing('help_feedback', ['article_slug' => 'payroll']);
    }

    public function test_feedback_is_validated(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('help.feedback'), ['slug' => 'leave-applications', 'rating' => 'meh'])->assertStatus(422);
        $this->actingAs($user)->postJson(route('help.feedback'), ['slug' => 'nope', 'rating' => 'helpful'])->assertStatus(422);
        $this->actingAs($user)->postJson(route('help.feedback'), [
            'slug' => 'leave-applications', 'rating' => 'not_helpful', 'comment' => str_repeat('x', 501),
        ])->assertStatus(422);
    }

    private function routeNames(): array
    {
        return collect(Route::getRoutes()->getRoutes())->map(fn ($r) => $r->getName())->filter()->values()->all();
    }

    private function anyMatch(string $pattern, array $names): bool
    {
        foreach ($names as $name) {
            if (Str::is($pattern, $name)) {
                return true;
            }
        }

        return false;
    }

    public function test_every_tour_target_exists_as_a_page_anchor(): void
    {
        $vue = '';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('js')));
        foreach ($it as $f) {
            if ($f->isFile() && $f->getExtension() === 'vue') {
                $vue .= file_get_contents($f->getPathname());
            }
        }

        $vue .= preg_replace('/helpAnchor: "([^"]+)"/', 'data-help="$1"', file_get_contents(resource_path('js/Layouts/navigation.js')));

        foreach (app(HelpCenterService::class)->all() as $slug => $m) {
            foreach ($m['tours'] ?? [] as $tour) {
                foreach ($tour['steps'] as $i => $step) {
                    if (! empty($step['target'])) {
                        $this->assertStringContainsString(
                            'data-help="'.$step['target'].'"',
                            $vue,
                            "{$slug}/{$tour['id']} step ".($i + 1).": no data-help=\"{$step['target']}\" anchor in any Vue page"
                        );
                    }
                }
            }
        }
    }

    private function iconNames(): array
    {
        $js = file_get_contents(resource_path('js/Components/Help/helpIcons.js'));
        preg_match('/const icons = \{(.*?)\}/s', $js, $m);
        preg_match_all('/\b([A-Za-z0-9]+Icon)\b/', $m[1], $names);

        return array_unique($names[1]);
    }
}
