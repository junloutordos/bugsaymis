<?php

namespace Tests\Feature\Atlas\Dyna;

use App\Models\Document;
use App\Models\DocumentRouting;
use App\Models\DocumentType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Atlas\Dyna\Tools\GetDocumentsTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentTrackingToolTest extends TestCase
{
    use RefreshDatabase;

    private function person(array $permissions = [], string $role = 'Staff'): User
    {
        $user = User::factory()->create(['status' => 'active', 'account_type' => 'employee']);
        $r = Role::firstOrCreate(['name' => $role]);
        foreach ($permissions as $p) {
            $r->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => $p], ['module' => 'T', 'description' => $p])->id]);
        }
        $user->roles()->syncWithoutDetaching([$r->id]);

        return $user->fresh();
    }

    private function doc(User $creator, array $over = []): Document
    {
        static $n = 0;
        $n++;
        $type = DocumentType::firstOrCreate(['code' => 'MEM'], ['name' => 'Memo', 'lead_time_hours' => 24, 'routing_type' => 'sequential']);

        return Document::create($over + ['tracking_no' => sprintf('2026-11-%04d', $n), 'document_type_id' => $type->id, 'subject' => "Subject {$n}",
            'origin_type' => 'internal', 'priority' => 'Normal', 'urgency' => 'Normal', 'overall_status' => 'In-Transit', 'created_by' => $creator->id]);
    }

    public function test_people_see_only_documents_they_are_part_of(): void
    {
        $me = $this->person();
        $other = $this->person();
        $mine = $this->doc($me);
        $routed = $this->doc($other);
        DocumentRouting::create(['document_id' => $routed->id, 'sequence' => 1, 'sender_id' => $other->id, 'receiver_id' => $me->id, 'status' => 'Pending']);
        $hidden = $this->doc($other);

        $out = app(GetDocumentsTool::class)->execute($me, []);
        $json = json_encode($out);

        $this->assertStringContainsString($mine->tracking_no, $json);
        $this->assertStringContainsString($routed->tracking_no, $json);
        $this->assertStringNotContainsString($hidden->tracking_no, $json);
    }

    public function test_awaiting_my_action_lists_only_documents_routed_to_me_and_still_open(): void
    {
        $me = $this->person();
        $other = $this->person();
        $toMe = $this->doc($other);
        DocumentRouting::create(['document_id' => $toMe->id, 'sequence' => 1, 'sender_id' => $other->id, 'receiver_id' => $me->id, 'status' => 'Pending']);
        $done = $this->doc($other);
        DocumentRouting::create(['document_id' => $done->id, 'sequence' => 1, 'sender_id' => $other->id, 'receiver_id' => $me->id, 'status' => 'Completed']);
        $this->doc($me); // mine, but nothing is waiting on me

        $out = app(GetDocumentsTool::class)->execute($me, ['scope' => 'awaiting_me']);

        $this->assertSame(1, $out['total']);
        $this->assertStringContainsString($toMe->tracking_no, json_encode($out));
    }

    public function test_approvers_see_everything_and_search_and_status_filter_work(): void
    {
        $approver = $this->person(['documents.approve']);
        $other = $this->person();
        $this->doc($other, ['subject' => 'Budget memo', 'overall_status' => 'Completed']);
        $this->doc($other, ['subject' => 'Travel order']);

        $this->assertSame(2, app(GetDocumentsTool::class)->execute($approver, [])['total']);
        $this->assertSame(1, app(GetDocumentsTool::class)->execute($approver, ['search' => 'budget'])['total']);
        $this->assertSame(1, app(GetDocumentsTool::class)->execute($approver, ['status' => 'Completed'])['total']);
    }

    public function test_one_document_by_tracking_number_respects_visibility(): void
    {
        $me = $this->person();
        $other = $this->person();
        $mine = $this->doc($me);
        $theirs = $this->doc($other);

        $this->assertSame($mine->tracking_no, app(GetDocumentsTool::class)->execute($me, ['tracking_no' => $mine->tracking_no])['document']['tracking_no']);
        $this->assertArrayHasKey('error', app(GetDocumentsTool::class)->execute($me, ['tracking_no' => $theirs->tracking_no]));
    }
}
