<?php

namespace Tests\Feature\Status;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Status\Component;
use App\Models\Status\Incident;
use App\Models\Status\Maintenance;
use App\Models\User;
use App\Services\AuditLogPresenter;
use App\Services\Status\StatusPublisher;
use Database\Seeders\StatusPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StatusAdminTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(array $perms): User
    {
        $user = User::factory()->create();
        $role = Role::create(['name' => 'StatusRole_'.uniqid()]);
        foreach ($perms as $p) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $p], ['module' => 'MIS', 'description' => $p])->id);
        }
        $user->roles()->attach($role->id);

        return $user;
    }

    private function publisherExpectingCalls(int $times): void
    {
        $this->mock(StatusPublisher::class, fn ($m) => $m->shouldReceive('publish')->times($times));
    }

    private function openIncident(User $manager, array $over = [])
    {
        return $this->actingAs($manager)->post(route('admin.status.incidents.store'), array_merge([
            'title' => 'Sign-in is slow', 'impact' => 'major', 'status' => 'investigating',
            'body' => 'We are looking into it.', 'component_ids' => [Component::where('slug', 'signin')->value('id')],
        ], $over));
    }

    public function test_users_without_the_permission_are_forbidden(): void
    {
        $this->publisherExpectingCalls(0);
        $viewer = $this->userWith(['status.view']);

        $this->openIncident($viewer)->assertForbidden();
        $this->actingAs($this->userWith([]))->get(route('admin.status.index'))->assertForbidden();
    }

    public function test_a_viewer_can_open_the_index(): void
    {
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->actingAs($this->userWith(['status.view']))->get(route('admin.status.index'))->assertOk();
    }

    public function test_the_index_tells_the_page_whether_the_viewer_can_manage(): void
    {
        config(['inertia.testing.ensure_pages_exist' => false]);

        $this->actingAs($this->userWith(['status.view']))->get(route('admin.status.index'))
            ->assertInertia(fn ($page) => $page->where('canManage', false)->has('components', 5));
        $this->actingAs($this->userWith(['status.manage']))->get(route('admin.status.index'))
            ->assertInertia(fn ($page) => $page->where('canManage', true));
    }

    public function test_opening_an_incident_creates_it_with_a_first_update_audits_and_publishes(): void
    {
        $this->publisherExpectingCalls(1);
        $manager = $this->userWith(['status.manage']);

        $this->openIncident($manager)->assertRedirect();

        $incident = Incident::firstOrFail();
        $this->assertSame('major', $incident->impact);
        $this->assertSame(['signin'], $incident->components->pluck('slug')->all());
        $this->assertSame(['We are looking into it.'], $incident->updates->pluck('body')->all());
        $this->assertTrue($incident->isActive());
        $this->assertSame($manager->id, $incident->created_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'status.incident_opened', 'auditable_id' => $incident->id, 'user_id' => $manager->id]);
    }

    public function test_posting_a_resolved_update_closes_the_incident(): void
    {
        $this->publisherExpectingCalls(2);
        $manager = $this->userWith(['status.manage']);
        $this->openIncident($manager);
        $incident = Incident::firstOrFail();

        $this->actingAs($manager)->post(route('admin.status.incidents.updates.store', $incident), [
            'status' => 'resolved', 'body' => 'Fixed.',
        ])->assertRedirect();

        $incident->refresh();
        $this->assertSame('resolved', $incident->status);
        $this->assertNotNull($incident->resolved_at);
        $this->assertSame(['Fixed.', 'We are looking into it.'], $incident->updates->pluck('body')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'status.incident_resolved', 'auditable_id' => $incident->id]);
    }

    public function test_posting_another_resolved_update_keeps_the_original_resolution_time(): void
    {
        $this->publisherExpectingCalls(3);
        $manager = $this->userWith(['status.manage']);
        $this->openIncident($manager);
        $incident = Incident::firstOrFail();

        $this->actingAs($manager)->post(route('admin.status.incidents.updates.store', $incident), ['status' => 'resolved', 'body' => 'Fixed.']);
        $first = $incident->fresh()->resolved_at;
        $this->travel(2)->hours();
        $this->actingAs($manager)->post(route('admin.status.incidents.updates.store', $incident), ['status' => 'resolved', 'body' => 'Postmortem note.']);

        $this->assertTrue($incident->fresh()->resolved_at->equalTo($first));
    }

    public function test_a_non_resolving_update_changes_status_but_keeps_it_active(): void
    {
        $this->publisherExpectingCalls(2);
        $manager = $this->userWith(['status.manage']);
        $this->openIncident($manager);
        $incident = Incident::firstOrFail();

        $this->actingAs($manager)->post(route('admin.status.incidents.updates.store', $incident), ['status' => 'identified', 'body' => 'Found the cause.']);

        $this->assertSame('identified', $incident->fresh()->status);
        $this->assertTrue($incident->fresh()->isActive());
        $this->assertDatabaseHas('audit_logs', ['action' => 'status.incident_updated', 'auditable_id' => $incident->id]);
    }

    public function test_editing_an_incident_changes_title_impact_and_components(): void
    {
        $this->publisherExpectingCalls(2);
        $manager = $this->userWith(['status.manage']);
        $this->openIncident($manager);
        $incident = Incident::firstOrFail();
        $webId = Component::where('slug', 'web')->value('id');

        $this->actingAs($manager)->patch(route('admin.status.incidents.update', $incident), [
            'title' => 'Sign-in and web are slow', 'impact' => 'critical', 'component_ids' => [$webId],
        ])->assertRedirect();

        $incident->refresh();
        $this->assertSame('Sign-in and web are slow', $incident->title);
        $this->assertSame('critical', $incident->impact);
        $this->assertSame(['web'], $incident->components->pluck('slug')->all());
    }

    public function test_validation_rejects_an_empty_title_and_unknown_impact_without_publishing(): void
    {
        $this->publisherExpectingCalls(0);
        $manager = $this->userWith(['status.manage']);

        $this->openIncident($manager, ['title' => '', 'impact' => 'apocalyptic'])->assertSessionHasErrors(['title', 'impact']);
        $this->assertSame(0, Incident::count());
    }

    public function test_scheduling_and_cancelling_a_maintenance_publishes_each_time(): void
    {
        $this->publisherExpectingCalls(2);
        $manager = $this->userWith(['status.manage']);

        $this->actingAs($manager)->post(route('admin.status.maintenances.store'), [
            'title' => 'Database upgrade', 'body' => 'Up to 20 minutes.',
            'starts_at' => now()->addDay()->toDateTimeString(), 'ends_at' => now()->addDay()->addHour()->toDateTimeString(),
            'component_ids' => [Component::where('slug', 'web')->value('id')],
        ])->assertRedirect();

        $maintenance = Maintenance::firstOrFail();
        $this->assertSame(['web'], $maintenance->components->pluck('slug')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'status.maintenance_scheduled', 'auditable_id' => $maintenance->id]);

        $this->actingAs($manager)->delete(route('admin.status.maintenances.destroy', $maintenance))->assertRedirect();
        $this->assertSame(0, Maintenance::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'status.maintenance_cancelled']);
    }

    public function test_a_maintenance_must_end_after_it_starts(): void
    {
        $this->publisherExpectingCalls(0);
        $this->actingAs($this->userWith(['status.manage']))->post(route('admin.status.maintenances.store'), [
            'title' => 'Backwards', 'starts_at' => now()->addDay()->toDateTimeString(), 'ends_at' => now()->toDateTimeString(),
        ])->assertSessionHasErrors('ends_at');
    }

    public function test_the_seeder_creates_both_permissions_and_gives_them_to_the_mis_role(): void
    {
        Role::create(['name' => 'MIS']);
        $this->seed(StatusPermissionSeeder::class);

        $mis = Role::where('name', 'MIS')->first();
        $this->assertEqualsCanonicalizing(['status.manage', 'status.view'], $mis->permissions->pluck('name')->all());
    }

    public function test_every_status_action_code_has_a_readable_phrase(): void
    {
        foreach (['status.incident_opened', 'status.incident_updated', 'status.incident_resolved', 'status.maintenance_scheduled', 'status.maintenance_cancelled'] as $code) {
            $this->assertArrayHasKey($code, AuditLogPresenter::PHRASES);
        }
    }
}
