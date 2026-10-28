<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\DocumentAttachment;
use App\Models\DocumentRouting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentAccessScopeTest extends TestCase
{
    use RefreshDatabase, BuildsApprovalChain;

    public function test_being_a_receiver_on_one_document_does_not_open_other_documents(): void
    {
        [$filerA] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $type = $this->chainType();
        $docA = $this->fileDocument($type, $filerA);
        $docB = $this->fileDocument($type, $filerA);

        // A receiver of a step on document A only
        $receiver = $this->user();
        DocumentRouting::create([
            'document_id' => $docA->id, 'sequence' => 9, 'sender_id' => $filerA->id,
            'receiver_id' => $receiver->id, 'status' => 'Forwarded',
        ]);
        $this->assertFalse($docB->routings()->where('receiver_id', $receiver->id)->exists());

        $this->actingAs($receiver)->get(route('document-tracking.show', $docA->id))->assertOk();
        $this->actingAs($receiver)->get(route('document-tracking.show', $docB->id))->assertForbidden();

        $att = DocumentAttachment::create([
            'document_id' => $docB->id, 'file_name' => 'b.pdf', 'file_path' => null,
            'gdrive_file_id' => 'gdB', 'kind' => 'scan', 'uploaded_by' => $filerA->id,
        ]);
        $this->actingAs($receiver)->get(route('document-tracking.scan', [$docB->id, $att->id]))->assertForbidden();
    }
}
