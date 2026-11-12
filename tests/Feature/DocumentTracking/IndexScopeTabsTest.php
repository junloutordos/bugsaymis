<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\DocumentType;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class IndexScopeTabsTest extends TestCase
{
    use RefreshDatabase;

    private DocumentType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->type = DocumentType::create(['name' => 'Letter', 'code' => 'LTR', 'lead_time_hours' => 24]);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role])->id);
        return $user;
    }

    private function doc(User $by, array $over = []): Document
    {
        static $n = 0;
        $n++;
        return Document::create(array_merge([
            'tracking_no' => 'T-' . str_pad((string) $n, 5, '0', STR_PAD_LEFT),
            'subject' => "Subject $n", 'origin_type' => 'internal', 'document_type_id' => $this->type->id,
            'priority' => 'Normal', 'urgency' => 'Normal', 'overall_status' => 'In-Transit',
            'created_by' => $by->id, 'date_received' => now()->toDateString(),
        ], $over));
    }

    private function step(Document $doc, User $from, User $to, string $stage, string $status = 'Pending'): void
    {
        DocumentRouting::create([
            'document_id' => $doc->id, 'sequence' => 1, 'sender_id' => $from->id, 'receiver_id' => $to->id,
            'status' => $status, 'stage' => $stage,
        ]);
    }

    public function test_scopes_never_mix_and_tabs_split_pending_from_completed(): void
    {
        $records = $this->userWithRole('Records');
        $this->doc($records, ['origin_type' => 'external']);
        $this->doc($records, ['origin_type' => 'external', 'overall_status' => 'Completed']);
        $this->doc($records, ['origin_type' => 'external', 'overall_status' => 'Completed']);
        $this->doc($records);
        $this->doc($records, ['overall_status' => 'Rejected']);

        // Records lands on the external register
        $this->actingAs($records)->get(route('document-tracking.index'))
            ->assertInertia(fn (Assert $p) => $p
                ->where('filters.scope', 'external')
                ->where('documents.total', 1)
                ->where('documents.data.0.origin_type', 'external')
                ->where('counts.open', 1)->where('counts.completed', 2)->where('counts.closed', 0));

        $this->actingAs($records)->get(route('document-tracking.index', ['scope' => 'external', 'tab' => 'completed']))
            ->assertInertia(fn (Assert $p) => $p->where('documents.total', 2));

        $this->actingAs($records)->get(route('document-tracking.index', ['scope' => 'internal']))
            ->assertInertia(fn (Assert $p) => $p
                ->where('documents.total', 1)->where('documents.data.0.origin_type', 'internal')
                ->where('counts.open', 1)->where('counts.closed', 1));

        $this->actingAs($records)->get(route('document-tracking.index', ['scope' => 'internal', 'tab' => 'closed']))
            ->assertInertia(fn (Assert $p) => $p->where('documents.total', 1)->where('documents.data.0.overall_status', 'Rejected'));
    }

    public function test_old_tab_links_still_land_somewhere_sensible(): void
    {
        $records = $this->userWithRole('Records');
        $this->doc($records, ['origin_type' => 'external']);
        $this->doc($records);

        $this->actingAs($records)->get(route('document-tracking.index', ['tab' => 'internal']))
            ->assertInertia(fn (Assert $p) => $p->where('filters.scope', 'internal')->where('filters.tab', 'open'));
        $this->actingAs($records)->get(route('document-tracking.index', ['tab' => 'external']))
            ->assertInertia(fn (Assert $p) => $p->where('filters.scope', 'external')->where('filters.tab', 'open'));
        $this->actingAs($records)->get(route('document-tracking.index', ['tab' => 'all']))
            ->assertInertia(fn (Assert $p) => $p->where('filters.tab', 'open'));
        $this->actingAs($records)->get(route('document-tracking.index', ['tab' => 'mine']))
            ->assertInertia(fn (Assert $p) => $p->where('filters.tab', 'mine'));
    }

    public function test_a_user_sees_external_documents_only_when_they_are_in_the_routing(): void
    {
        $records   = $this->userWithRole('Records');
        $recipient = $this->userWithRole('Faculty');
        $bystander = $this->userWithRole('Faculty');

        $dispatched = $this->doc($records, ['origin_type' => 'external']);
        $this->step($dispatched, $records, $recipient, 'recipient');
        $this->doc($records, ['origin_type' => 'external']);   // never sent to anyone
        $this->doc($recipient);                                  // an internal one of their own

        $this->actingAs($recipient)->get(route('document-tracking.index'))
            ->assertInertia(fn (Assert $p) => $p->where('filters.scope', 'internal')->where('canSeeExternal', true)
                ->where('switchMine.external', 1)->where('documents.total', 1));

        $this->actingAs($recipient)->get(route('document-tracking.index', ['scope' => 'external']))
            ->assertInertia(fn (Assert $p) => $p
                ->where('documents.total', 1)->where('documents.data.0.id', $dispatched->id)
                ->where('documents.data.0.stage', 'recipient'));

        // someone never routed an external document has no external register at all
        $this->actingAs($bystander)->get(route('document-tracking.index', ['scope' => 'external']))
            ->assertInertia(fn (Assert $p) => $p->where('canSeeExternal', false)->where('filters.scope', 'internal')->where('documents.total', 0));
    }

    public function test_ocd_reviewer_finds_the_document_and_external_rows_carry_the_stage(): void
    {
        $records = $this->userWithRole('Records');
        $ocd     = $this->userWithRole('OCD');
        $a       = $this->userWithRole('Faculty');

        $withOcd = $this->doc($records, ['origin_type' => 'external', 'date_received' => now()->subDays(5)->toDateString()]);
        $this->step($withOcd, $records, $ocd, 'ocd_review');
        $forDispatch = $this->doc($records, ['origin_type' => 'external']);
        $this->step($forDispatch, $ocd, $records, 'records_dispatch');
        $withRecipients = $this->doc($records, ['origin_type' => 'external']);
        $this->step($withRecipients, $records, $a, 'recipient');
        $this->step($withRecipients, $records, $this->userWithRole('Faculty'), 'recipient', 'Action Taken');

        $this->actingAs($ocd)->get(route('document-tracking.index'))
            ->assertInertia(fn (Assert $p) => $p->where('filters.scope', 'external')
                ->where('documents.total', 2)  // the one with OCD, plus the one OCD sent on to Records
                ->where('counts.mine', 1));

        $this->actingAs($records)->get(route('document-tracking.index', ['sort' => 'oldest']))
            ->assertInertia(fn (Assert $p) => $p
                ->where('documents.total', 3)
                ->where('documents.data.0.id', $withOcd->id)                 // oldest received first when asked
                ->where('documents.data.0.stage', 'ocd')
                ->where('documents.data.0.age_days', 5)
                ->where('stageCounts', ['ocd' => 1, 'dispatch' => 1, 'recipient' => 1]));

        $this->actingAs($records)->get(route('document-tracking.index', ['stage' => 'recipient']))
            ->assertInertia(fn (Assert $p) => $p->where('documents.total', 1)
                ->where('documents.data.0.recipients_total', 2)->where('documents.data.0.recipients_done', 1));
    }

    public function test_lists_are_newest_first_by_default_and_the_toggle_flips_them(): void
    {
        $records = $this->userWithRole('Records');
        $old   = $this->doc($records, ['origin_type' => 'external', 'date_received' => '2026-01-10']);
        $mid   = $this->doc($records, ['origin_type' => 'external', 'date_received' => '2026-02-10']);
        $new   = $this->doc($records, ['origin_type' => 'external', 'date_received' => '2026-03-10']);

        $ids = fn (array $q) => collect($this->actingAs($records)->get(route('document-tracking.index', $q))
            ->viewData('page')['props']['documents']['data'])->pluck('id')->all();

        $this->assertSame([$new->id, $mid->id, $old->id], $ids([]));
        $this->assertSame([$new->id, $mid->id, $old->id], $ids(['tab' => 'open', 'sort' => 'garbage']));
        $this->assertSame([$old->id, $mid->id, $new->id], $ids(['sort' => 'oldest']));

        $this->actingAs($records)->get(route('document-tracking.index'))
            ->assertInertia(fn (Assert $p) => $p->where('filters.sort', 'newest'));
        $this->actingAs($records)->get(route('document-tracking.index', ['sort' => 'oldest']))
            ->assertInertia(fn (Assert $p) => $p->where('filters.sort', 'oldest'));
    }

    public function test_internal_lists_sort_by_creation_newest_first_and_toggle(): void
    {
        $records = $this->userWithRole('Records');
        $first  = $this->doc($records, ['created_at' => now()->subDays(3)]);
        $second = $this->doc($records, ['created_at' => now()->subDay()]);

        $ids = fn (array $q) => collect($this->actingAs($records)->get(route('document-tracking.index', ['scope' => 'internal'] + $q))
            ->viewData('page')['props']['documents']['data'])->pluck('id')->all();

        $this->assertSame([$second->id, $first->id], $ids([]));
        $this->assertSame([$first->id, $second->id], $ids(['sort' => 'oldest']));
    }

    public function test_received_date_range_applies_to_external_only(): void
    {
        $records = $this->userWithRole('Records');
        $this->doc($records, ['origin_type' => 'external', 'date_received' => '2026-01-10']);
        $this->doc($records, ['origin_type' => 'external', 'date_received' => '2026-03-10']);

        $this->actingAs($records)->get(route('document-tracking.index', ['from' => '2026-03-01', 'to' => '2026-03-31']))
            ->assertInertia(fn (Assert $p) => $p->where('documents.total', 1)->where('filters.from', '2026-03-01'));

        $this->actingAs($records)->get(route('document-tracking.index', ['from' => 'garbage']))
            ->assertInertia(fn (Assert $p) => $p->where('documents.total', 2)->where('filters.from', ''));
    }
}
