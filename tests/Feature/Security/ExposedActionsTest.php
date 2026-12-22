<?php

namespace Tests\Feature\Security;

use App\Models\DigitalSignature;
use App\Models\ITJobRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Five actions that were reachable by people they were never meant for. */
class ExposedActionsTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\AssumesSignerPin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function userWith(array $permissions = [], array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        if ($permissions) {
            $role = Role::create(['name' => 'Exposed '.uniqid()]);
            foreach ($permissions as $name) {
                $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'X', 'description' => $name]));
            }
            $user->roles()->attach($role);
        }

        return $user;
    }

    // ── Library borrowing history ────────────────────────────────────────────

    public function test_borrowing_history_is_not_public(): void
    {
        foreach ([route('library.collections.history', 1), route('library.borrowers.history', ['type' => 'student', 'id' => 1])] as $url) {
            $this->get($url)->assertRedirect(route('login'));
            $this->actingAs($this->userWith())->get($url)->assertForbidden();
            $this->actingAs($this->userWith(['library.manage']))->get($url)->assertOk();
            auth()->logout();
        }
    }

    public function test_guests_cannot_reach_the_borrowing_screens(): void
    {
        $this->get(route('library.borrowings.index'))->assertRedirect(route('login'));
        $this->post(route('library.borrowings.store'), [])->assertRedirect(route('login'));
        $this->post(route('library.borrowings.return', 1))->assertRedirect(route('login'));
    }

    // ── IT job requests ──────────────────────────────────────────────────────

    private function itjr(User $chief): ITJobRequest
    {
        return ITJobRequest::create([
            'itjr_no' => '20261222-0001', 'user_id' => $this->userWith()->id, 'category' => 'Hardware', 'title' => 'Printer',
            'description' => 'Does not print', 'status' => 'Pending Division Chief Approval', 'divisionchief_id' => $chief->id, 'assignedto' => null,
        ])->fresh();
    }

    public function test_only_the_requests_division_chief_can_approve_or_reject_it(): void
    {
        $chief = $this->userWith(['it.requests.manage']); // the permission the chief's approval page needs
        $request = $this->itjr($chief);
        $stranger = $this->userWith(['it.requests.manage']);

        foreach (['approve', 'reject'] as $action) {
            $this->actingAs($stranger)->post(route('job-requests.division-chief-action', $request), ['action' => $action])->assertForbidden();
        }
        $this->assertSame('Pending Division Chief Approval', $request->fresh()->status);

        $this->actingAs($chief)->post(route('job-requests.division-chief-action', $request), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('Pending OCD Approval', $request->fresh()->status);
    }

    public function test_the_old_approve_by_link_route_is_gone(): void
    {
        $chief = $this->userWith();
        $request = $this->itjr($chief);

        $this->actingAs($chief)->get("/itjr/{$request->id}/division-chief/reject")->assertNotFound();
        $this->assertSame('Pending Division Chief Approval', $request->fresh()->status);
    }

    public function test_only_mis_can_update_a_job_request(): void
    {
        $request = $this->itjr($this->userWith());
        $payload = ['mis_assessment' => 'Toner is empty'];

        $this->actingAs($this->userWith())->put(route('job-requests.update', $request->id), $payload)->assertForbidden();
        $this->assertNull($request->fresh()->mis_assessment);

        $this->actingAs($this->userWith(['it.requests.manage']))->put(route('job-requests.update', $request->id), $payload)->assertSessionHasNoErrors();
        $this->assertSame('Toner is empty', $request->fresh()->mis_assessment);
    }

    // ── Work request email links ─────────────────────────────────────────────

    public function test_gsu_links_need_the_signature_and_the_person_they_were_sent_to(): void
    {
        $head = $this->userWith();
        $work = WorkRequest::create(['issue' => 'Leak', 'description' => 'x', 'priority' => 'Low', 'status' => 'Pending', 'requester_id' => $this->userWith()->id]);
        $params = ['workRequest' => $work->id, 'gsu' => $head->id];
        $stranger = $this->userWith();

        $this->actingAs($stranger)->get(route('work-requests.gsu.approve', $params))->assertForbidden();
        $this->actingAs($stranger)->post(route('work-requests.gsu.decline.submit', $params), ['reason' => 'no'])->assertForbidden();
        $this->actingAs($head)->get(route('work-requests.gsu.approve', $params))->assertForbidden(); // unsigned
        $this->actingAs($stranger)->get(URL::signedRoute('work-requests.gsu.approve', $params))->assertForbidden(); // forwarded
        $this->assertSame('Pending', $work->fresh()->status);

        $this->actingAs($head)->get(URL::signedRoute('work-requests.gsu.approve', $params))->assertOk();
        $this->assertSame('GSU Approved', $work->fresh()->status);
    }

    // ── User accounts ────────────────────────────────────────────────────────

    public function test_viewing_the_user_list_is_not_enough_to_deactivate_or_re_sign_someone(): void
    {
        $viewer = $this->userWith(['users.view']);
        $target = $this->userWith([], ['status' => 'active']);

        $this->actingAs($viewer)->delete(route('users.destroy', $target->id))->assertForbidden();
        $this->actingAs($viewer)->post(route('users.upload_signature', $target), ['signature_base64' => 'data:image/png;base64,AAAA'])->assertForbidden();
        $this->assertSame('active', $target->fresh()->status);

        $hr = $this->userWith(['users.view', 'hr.employees.manage']);
        $this->actingAs($hr)->delete(route('users.destroy', $target->id))->assertRedirect();
        $this->assertSame('inactive', $target->fresh()->status);
    }
}
