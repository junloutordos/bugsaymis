<?php

namespace Tests\Feature\SALN;

use App\Models\Permission;
use App\Models\Role;
use App\Models\SALN\SalnRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A SALN committee member never reviews, returns or approves their own SALN. */
class SalnSelfReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reviewer = User::factory()->create();
        $role = Role::create(['name' => 'SALN Committee']);
        foreach (['saln.review', 'saln.approve'] as $name) {
            $role->permissions()->attach(Permission::firstOrCreate(['name' => $name], ['module' => 'SALN', 'description' => $name]));
        }
        $this->reviewer->roles()->attach($role);
    }

    private function saln(User $owner): SalnRecord
    {
        return SalnRecord::create(['user_id' => $owner->id, 'year' => 2026, 'as_of_date' => '2026-12-31', 'status' => 'submitted'])->refresh();
    }

    public function test_a_reviewer_cannot_decide_their_own_saln(): void
    {
        $own = $this->saln($this->reviewer);

        $this->actingAs($this->reviewer)->post(route('saln.review.approve', $own))->assertForbidden();
        $this->actingAs($this->reviewer)->post(route('saln.review.return', $own), ['remarks' => 'x'])->assertForbidden();

        $this->assertSame('submitted', $own->fresh()->status);
    }

    public function test_opening_their_own_does_not_count_as_a_review(): void
    {
        $own = $this->saln($this->reviewer);

        $this->actingAs($this->reviewer)->get(route('saln.review.show', $own))->assertOk()
            ->assertInertia(fn ($page) => $page->where('saln.is_own', true));

        $this->assertSame('submitted', $own->fresh()->status);
        $this->assertNull($own->fresh()->reviewed_by);
    }

    public function test_they_can_still_approve_a_colleagues(): void
    {
        $other = $this->saln(User::factory()->create());

        $this->actingAs($this->reviewer)->post(route('saln.review.approve', $other))->assertRedirect();

        $this->assertSame('approved', $other->fresh()->status);
    }
}
