<?php

namespace Tests\Feature\Planning;

use App\Models\Permission;
use App\Models\Planning\CalendarActivity;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PlanningPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    private function activity(array $over = []): CalendarActivity
    {
        return CalendarActivity::create(array_merge([
            'kind' => 'activity', 'title' => 'Foundation Day', 'status' => 'programmed',
            'budget' => 25000, 'budget_remaining' => 25000, 'source' => 'planning',
        ], $over));
    }

    public function test_calendar_tables_and_document_links_exist(): void
    {
        foreach (['calendar_activities', 'calendar_activity_dates', 'calendar_proposals',
            'calendar_proposal_cancellations', 'calendar_date_change_requests', 'calendar_activity_logs'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        $this->assertTrue(Schema::hasColumns('documents', ['calendar_activity_id', 'calendar_proposal_id']));
        $this->assertTrue(Schema::hasColumn('document_types', 'requires_calendar'));
        $this->assertTrue(Schema::hasColumn('competitions', 'calendar_activity_id'));
    }

    public function test_for_user_hides_budget_from_plain_users(): void
    {
        $plain = User::factory()->create(['status' => 'active']);
        $row = $this->activity()->forUser($plain);

        $this->assertSame('Foundation Day', $row['title']);
        $this->assertArrayNotHasKey('budget', $row);
        $this->assertArrayNotHasKey('budget_remaining', $row);
    }

    public function test_for_user_shows_budget_to_budget_holders_and_own_proponent(): void
    {
        (new PlanningPermissionSeeder)->run();
        $officer = User::factory()->create(['status' => 'active']);
        $officer->roles()->attach(Role::where('name', 'Budget Officer')->firstOrFail()->id);

        $own = User::factory()->create(['status' => 'active']);
        $act = $this->activity(['proponent_id' => $own->id]);

        $this->assertEquals(25000, $act->forUser($officer)['budget']);
        $this->assertEquals(25000, $act->forUser($own)['budget']);
        $this->assertArrayNotHasKey('budget', $act->forUser(User::factory()->create(['status' => 'active'])));
    }

    public function test_seeder_creates_permissions_and_planning_officer_role(): void
    {
        (new PlanningPermissionSeeder)->run();
        (new PlanningPermissionSeeder)->run(); // idempotent

        foreach (['planning.calendar.manage', 'planning.calendar.budget', 'planning.calendar.override'] as $p) {
            $this->assertSame(1, Permission::where('name', $p)->count(), $p);
        }
        $po = Role::where('name', 'Planning Officer')->firstOrFail();
        $this->assertEqualsCanonicalizing(
            ['planning.calendar.manage', 'planning.calendar.budget', 'planning.calendar.override'],
            $po->permissions()->pluck('name')->all()
        );
    }
}
