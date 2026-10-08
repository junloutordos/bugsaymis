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

class IndexPaginationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        return $user;
    }

    private function doc(User $by, DocumentType $type, array $over = []): Document
    {
        static $n = 0;
        $n++;
        return Document::create(array_merge([
            'tracking_no' => 'DTS-T-' . str_pad((string) $n, 5, '0', STR_PAD_LEFT),
            'subject' => "Subject $n", 'origin_type' => 'internal', 'document_type_id' => $type->id,
            'priority' => 'Normal', 'urgency' => 'Normal', 'overall_status' => 'In-Transit',
            'created_by' => $by->id,
        ], $over));
    }

    public function test_index_sends_only_one_slim_page_and_filters_server_side(): void
    {
        $admin = $this->admin();
        $type  = DocumentType::create(['name' => 'Letter', 'code' => 'LTR', 'lead_time_hours' => 24]);
        for ($i = 0; $i < 20; $i++) {
            $this->doc($admin, $type);
        }
        $rush = $this->doc($admin, $type, ['subject' => 'Needle subject', 'priority' => 'Rush']);
        DocumentRouting::create([
            'document_id' => $rush->id, 'sequence' => 1, 'sender_id' => $admin->id, 'receiver_id' => $admin->id,
            'status' => 'Pending', 'stage' => 'recipient', 'due_at' => now()->subDay(),
        ]);

        $this->actingAs($admin)->get(route('document-tracking.index'))
            ->assertInertia(fn (Assert $p) => $p
                ->component('DocumentTracking/Index')
                ->has('documents.data', 15)
                ->where('documents.total', 21)
                ->where('myActionCount', 1)
                ->missing('documents.data.0.routings')
                ->missing('documents.data.0.attachments'));

        $this->actingAs($admin)->get(route('document-tracking.index', ['search' => 'needle']))
            ->assertInertia(fn (Assert $p) => $p
                ->has('documents.data', 1)
                ->where('documents.data.0.has_overdue', true)
                ->where('documents.data.0.has_pending', true));

        $this->actingAs($admin)->get(route('document-tracking.index', ['priority' => 'Rush']))
            ->assertInertia(fn (Assert $p) => $p->where('documents.total', 1));

        $this->actingAs($admin)->get(route('document-tracking.index', ['tab' => 'mine']))
            ->assertInertia(fn (Assert $p) => $p->where('documents.total', 1)->where('myActionCount', 1));
    }

    public function test_plain_user_only_sees_own_internal_documents(): void
    {
        $user  = User::factory()->create(['status' => 'active']);
        $other = $this->admin();
        $type  = DocumentType::create(['name' => 'Memo', 'code' => 'MEM', 'lead_time_hours' => 24]);
        $this->doc($user, $type);
        $this->doc($other, $type);
        $this->doc($user, $type, ['origin_type' => 'external']);

        $this->actingAs($user)->get(route('document-tracking.index'))
            ->assertInertia(fn (Assert $p) => $p->where('documents.total', 1));
    }
}
