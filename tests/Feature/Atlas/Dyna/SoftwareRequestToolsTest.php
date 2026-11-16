<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Permission;
use App\Models\Role;
use App\Models\SoftwareRequest;
use App\Models\User;
use App\Services\Atlas\Dyna\Actions\DynaActionService;
use App\Services\Atlas\Dyna\DynaToolRegistry;
use App\Services\Atlas\Dyna\Tools\CommentOnSoftwareRequestTool;
use App\Services\Atlas\Dyna\Tools\FileSoftwareRequestTool;
use App\Services\Atlas\Dyna\Tools\GetSoftwareRequestsTool;
use App\Services\Atlas\Dyna\Tools\UpdateSoftwareRequestStatusTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SoftwareRequestToolsTest extends TestCase
{
    use RefreshDatabase;

    private function person(array $permissions = []): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => $permissions ? 'Reviewer' : 'Staff']);
        foreach ($permissions as $p) {
            $perm = Permission::firstOrCreate(['name' => $p], ['module' => 'T', 'description' => $p]);
            $role->permissions()->syncWithoutDetaching([$perm->id]);
        }
        $user->roles()->syncWithoutDetaching([$role->id]);

        return $user->fresh();
    }

    private function swr(User $owner, array $over = []): SoftwareRequest
    {
        static $n = 0;
        $n++;

        return SoftwareRequest::create($over + [
            'request_no' => sprintf('SWR-2026-%04d', 900 + $n), 'user_id' => $owner->id, 'type' => 'enhancement',
            'title' => "Request {$n}", 'description' => 'A long enough description of the request.', 'urgency' => 'normal', 'status' => 'submitted',
        ]);
    }

    private function table(array $out): array
    {
        return collect($out['ui'] ?? [])->firstWhere('type', 'table') ?? [];
    }

    public function test_my_requests_lists_only_my_own_with_counts_by_status(): void
    {
        $me = $this->person();
        $other = $this->person();
        $this->swr($me, ['status' => 'submitted']);
        $this->swr($me, ['status' => 'approved']);
        $theirs = $this->swr($other);

        $out = app(GetSoftwareRequestsTool::class)->execute($me, []);

        $this->assertSame(2, $out['total']);
        $this->assertSame(['submitted' => 1, 'approved' => 1], $out['count_by_status']);
        $this->assertCount(2, $this->table($out)['rows']);
        $this->assertStringNotContainsString($theirs->request_no, json_encode($out));
    }

    public function test_one_request_by_number_shows_its_timeline_to_the_owner_but_not_to_a_stranger(): void
    {
        $me = $this->person();
        $stranger = $this->person();
        $r = $this->swr($me);
        $r->events()->create(['type' => 'submitted', 'user_id' => $me->id]);

        $own = app(GetSoftwareRequestsTool::class)->execute($me, ['request_no' => $r->request_no]);
        $this->assertSame($r->request_no, $own['request']['request_no']);
        $this->assertNotEmpty($own['request']['timeline']);

        $this->assertSame(['error' => "I couldn't find that software request among the ones you can see."], app(GetSoftwareRequestsTool::class)->execute($stranger, ['request_no' => $r->request_no]));
    }

    public function test_the_review_queue_is_only_for_people_who_can_manage_software_requests(): void
    {
        $staff = $this->person();
        $manager = $this->person(['software-requests.manage']);
        $r = $this->swr($staff);

        $this->assertSame(['error' => 'The review queue is only for software request reviewers.'], app(GetSoftwareRequestsTool::class)->execute($staff, ['scope' => 'queue']));

        $out = app(GetSoftwareRequestsTool::class)->execute($manager, ['scope' => 'queue']);
        $this->assertSame(1, $out['total']);
        $this->assertStringContainsString($r->request_no, json_encode($out));
    }

    public function test_status_and_search_filter_the_list(): void
    {
        $me = $this->person();
        $this->swr($me, ['title' => 'Faculty loading export', 'status' => 'approved']);
        $this->swr($me, ['title' => 'Library kiosk', 'status' => 'submitted']);

        $byStatus = app(GetSoftwareRequestsTool::class)->execute($me, ['status' => 'approved']);
        $bySearch = app(GetSoftwareRequestsTool::class)->execute($me, ['search' => 'kiosk']);

        $this->assertCount(1, $this->table($byStatus)['rows']);
        $this->assertCount(1, $this->table($bySearch)['rows']);
        $this->assertStringContainsString('Library kiosk', json_encode($bySearch));
    }

    public function test_filing_is_proposed_first_and_created_only_on_confirm(): void
    {
        Queue::fake();
        $me = $this->person();
        $input = ['type' => 'enhancement', 'title' => 'Export class lists to Excel', 'description' => 'Teachers want to export every class list to Excel from the class record page.', 'urgency' => 'high'];

        $out = app(FileSoftwareRequestTool::class)->execute($me, $input);

        $this->assertTrue($out['needs_confirmation']);
        $this->assertSame(0, SoftwareRequest::count());

        app(DynaActionService::class)->confirm($me, $out['pending_action_id'], 'tap');

        $r = SoftwareRequest::first();
        $this->assertSame($me->id, $r->user_id);
        $this->assertSame('submitted', $r->status);
        $this->assertSame('high', $r->urgency);
        $this->assertSame('Export class lists to Excel', $r->title);
        $this->assertMatchesRegularExpression('/^SWR-\d{4}-\d{4}$/', $r->request_no);
    }

    public function test_filing_a_request_with_a_bad_type_or_a_too_short_description_is_refused_before_asking(): void
    {
        $me = $this->person();
        $tool = app(FileSoftwareRequestTool::class);

        $this->assertArrayHasKey('error', $tool->execute($me, ['type' => 'nonsense', 'title' => 'X', 'description' => str_repeat('a', 30)]));
        $this->assertArrayHasKey('error', $tool->execute($me, ['type' => 'enhancement', 'title' => 'X', 'description' => 'too short']));
        $this->assertSame(0, SoftwareRequest::count());
    }

    public function test_the_owner_can_comment_a_stranger_cannot(): void
    {
        $me = $this->person();
        $stranger = $this->person();
        $r = $this->swr($me);

        $out = app(CommentOnSoftwareRequestTool::class)->execute($me, ['request_no' => $r->request_no, 'body' => 'Please also cover the SY 2026-27 lists.']);
        app(DynaActionService::class)->confirm($me, $out['pending_action_id'], 'tap');
        $this->assertSame('Please also cover the SY 2026-27 lists.', $r->events()->where('type', 'comment')->value('body'));

        $this->assertArrayHasKey('error', app(CommentOnSoftwareRequestTool::class)->execute($stranger, ['request_no' => $r->request_no, 'body' => 'hi']));
    }

    public function test_reviewers_can_move_a_decided_request_forward_but_only_with_a_tap(): void
    {
        $owner = $this->person();
        $manager = $this->person(['software-requests.manage']);
        $r = $this->swr($owner, ['status' => 'approved']);
        $tool = app(UpdateSoftwareRequestStatusTool::class);

        $this->assertTrue($tool->alwaysTap());
        $out = $tool->execute($manager, ['request_no' => $r->request_no, 'status' => 'in_development']);
        $this->assertTrue($out['needs_confirmation']);
        $this->assertSame('approved', $r->fresh()->status);

        $this->expectExceptionMessage('This one needs a tap');
        app(DynaActionService::class)->confirm($manager, $out['pending_action_id'], 'voice');
    }

    public function test_status_change_commits_and_refuses_moves_the_module_does_not_allow(): void
    {
        $owner = $this->person();
        $manager = $this->person(['software-requests.manage']);
        $staff = $this->person();
        $r = $this->swr($owner, ['status' => 'approved']);
        $tool = app(UpdateSoftwareRequestStatusTool::class);

        $out = $tool->execute($manager, ['request_no' => $r->request_no, 'status' => 'in_development']);
        app(DynaActionService::class)->confirm($manager, $out['pending_action_id'], 'tap');
        $this->assertSame('in_development', $r->fresh()->status);

        $this->assertArrayHasKey('error', $tool->execute($manager, ['request_no' => $r->request_no, 'status' => 'submitted'])); // not allowed from in_development
        $this->assertArrayHasKey('error', $tool->execute($manager, ['request_no' => $r->request_no, 'status' => 'deferred'])); // needs a note
        $this->assertArrayHasKey('error', $tool->execute($staff, ['request_no' => $r->request_no, 'status' => 'released'])); // not a reviewer
    }

    public function test_the_registry_offers_the_tools_by_permission(): void
    {
        $staff = $this->person();
        $manager = $this->person(['software-requests.manage']);
        $registry = app(DynaToolRegistry::class);

        $staffNames = $registry->forUser($staff)->toolNames();
        $this->assertContains('get_software_requests', $staffNames);
        $this->assertContains('file_software_request', $staffNames);
        $this->assertContains('comment_on_software_request', $staffNames);
        $this->assertNotContains('update_software_request_status', $staffNames);

        $managerNames = $registry->forUser($manager)->toolNames();
        $this->assertContains('update_software_request_status', $managerNames);
    }
}
