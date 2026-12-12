<?php

namespace Tests\Feature;

use App\Services\HelpCenterService;
use Tests\TestCase;

/** The ALP guide and its spotlight tours must keep up with the ALP sidebar and pages. */
class AlpHelpTest extends TestCase
{
    private function article(string $slug): array
    {
        return app(HelpCenterService::class)->find($slug) ?? $this->fail("Missing help article {$slug}");
    }

    private function text(array $article): string
    {
        return json_encode($article, JSON_UNESCAPED_UNICODE);
    }

    public function test_the_alp_guide_names_every_sidebar_page(): void
    {
        $nav = file_get_contents(resource_path('js/Layouts/navigation.js'));
        $start = strpos($nav, 'label: "Alternative Learning Program"');
        $block = substr($nav, $start, strpos($nav, 'label: "Laboratory Management"', $start) - $start);
        preg_match_all('/label: "([^"]+)"/', $block, $labels);
        $labels = array_slice($labels[1], 1); // the group's own label comes first

        $this->assertGreaterThanOrEqual(7, count($labels));
        $task = collect($this->article('alternative-learning-program')['tasks'])->firstWhere('id', 'find-your-way');
        foreach ($labels as $label) {
            $this->assertStringContainsString($label, implode(' ', $task['steps']), "The ALP guide does not mention the sidebar page \"{$label}\"");
        }
    }

    public function test_every_alp_page_has_a_spotlight_tour(): void
    {
        $tours = collect($this->article('alternative-learning-program')['tours'])
            ->merge($this->article('alp-adviser-evaluation')['tours'])
            ->merge($this->article('student-alp-evaluation')['tours']);
        $covered = $tours->pluck('routes')->flatten()->all();

        foreach (['alp.index', 'alp.cycles.show', 'alp.members.index', 'alp.unassigned.index', 'alp.calendar.index', 'alp.notices.index',
            'alp.reports.hub', 'alp.seaap.index', 'alp.seaap.show', 'student-portal.alp-evaluation.index'] as $route) {
            $this->assertContains($route, $covered, "No spotlight tour for {$route}");
        }
    }

    public function test_each_alp_page_opens_the_right_article(): void
    {
        $svc = app(HelpCenterService::class);

        $this->assertSame('alternative-learning-program', $svc->forRoute('alp.cycles.show')['slug']);
        $this->assertSame('alternative-learning-program', $svc->forRoute('alp.reports.hub')['slug']);
        $this->assertSame('alp-adviser-evaluation', $svc->forRoute('alp.seaap.show')['slug']);
        $this->assertSame('student-alp-evaluation', $svc->forRoute('student-portal.alp-evaluation.index')['slug']);
        $this->assertSame('monitor-evaluation', $svc->forRoute('alp.seaap.show')['task']);
    }

    public function test_the_student_guide_is_public_and_the_staff_guides_are_not(): void
    {
        $this->assertTrue($this->article('student-alp-evaluation')['public']);
        $this->assertEmpty($this->article('alternative-learning-program')['public'] ?? null);
        $this->assertEmpty($this->article('alp-adviser-evaluation')['public'] ?? null);
        $this->assertStringNotContainsString('Campus Director', $this->text($this->article('student-alp-evaluation')), 'The student guide should not talk about staff roles');
    }

    public function test_the_guides_were_refreshed_after_the_reorganisation(): void
    {
        foreach (['alternative-learning-program', 'alp-adviser-evaluation', 'student-alp-evaluation'] as $slug) {
            $this->assertGreaterThanOrEqual('2026-12-12', $this->article($slug)['updated'], "{$slug} still shows the old date, so readers get no new-guide dot");
        }
    }
}
