<?php

namespace Tests\Feature\Status;

use App\Models\Status\Component;
use App\Models\Status\Incident;
use App\Models\Status\IncidentUpdate;
use App\Models\Status\Maintenance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StatusModelsTest extends TestCase
{
    use RefreshDatabase;

    private function incident(array $over = []): Incident
    {
        return Incident::create(array_merge([
            'title' => 'Sign-in is slow', 'status' => 'investigating', 'impact' => 'major',
            'auto' => false, 'started_at' => now(),
        ], $over));
    }

    public function test_the_probed_components_are_seeded_by_the_migration(): void
    {
        $this->assertEqualsCanonicalizing(
            ['web', 'signin', 'realtime', 'mobile-api', 'storage'],
            Component::pluck('slug')->all(),
        );
    }

    public function test_an_incident_lists_its_updates_newest_first(): void
    {
        $incident = $this->incident();
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => 'investigating', 'body' => 'first', 'created_at' => now()->subHour()]);
        IncidentUpdate::create(['incident_id' => $incident->id, 'status' => 'identified', 'body' => 'second', 'created_at' => now()]);

        $this->assertSame(['second', 'first'], $incident->updates->pluck('body')->all());
    }

    public function test_resolved_at_null_means_active(): void
    {
        $active = $this->incident();
        $done = $this->incident(['title' => 'Old', 'status' => 'resolved', 'resolved_at' => now()]);

        $this->assertTrue($active->isActive());
        $this->assertFalse($done->isActive());
        $this->assertSame([$active->id], Incident::active()->pluck('id')->all());
    }

    public function test_components_attach_to_incidents_and_maintenances(): void
    {
        $web = Component::where('slug', 'web')->first();
        $incident = $this->incident();
        $incident->components()->attach($web->id);

        $maintenance = Maintenance::create([
            'title' => 'DB upgrade', 'body' => null, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
        ]);
        $maintenance->components()->attach($web->id);

        $this->assertSame(['web'], $incident->fresh()->components->pluck('slug')->all());
        $this->assertSame(['web'], $maintenance->fresh()->components->pluck('slug')->all());
    }

    public function test_a_maintenance_reports_scheduled_in_progress_or_completed(): void
    {
        $future = Maintenance::create(['title' => 'a', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
        $now = Maintenance::create(['title' => 'b', 'starts_at' => now()->subMinutes(5), 'ends_at' => now()->addHour()]);
        $past = Maintenance::create(['title' => 'c', 'starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour()]);

        $this->assertSame('scheduled', $future->state());
        $this->assertSame('in_progress', $now->state());
        $this->assertSame('completed', $past->state());
    }
}
