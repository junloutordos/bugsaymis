<?php

namespace Tests\Feature\FacilityRequests;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FacilityRequestFilingWindowTest extends TestCase
{
    use RefreshDatabase;

    private function file(int $daysAhead)
    {
        Mail::fake();
        $user = User::factory()->create();

        return $this->actingAs($user)->post(route('facility-requests.store'), [
            'activity'   => 'Filing window test',
            'date_start' => now()->addDays($daysAhead)->toDateString(),
        ]);
    }

    public function test_event_one_day_away_is_rejected(): void
    {
        $this->file(1)->assertSessionHasErrors('date_start');
    }

    public function test_event_two_days_away_is_accepted(): void
    {
        $this->file(2)->assertSessionDoesntHaveErrors('date_start');
    }

    public function test_event_three_days_away_is_accepted(): void
    {
        $this->file(3)->assertSessionDoesntHaveErrors('date_start');
    }
}
