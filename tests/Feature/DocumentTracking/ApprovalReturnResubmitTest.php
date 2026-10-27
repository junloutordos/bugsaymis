<?php

namespace Tests\Feature\DocumentTracking;

use App\Models\Document;
use App\Models\DocumentRouting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * "Return for revision" on an approval step must lead somewhere: the filer revises and resubmits to the
 * same approver, the chain carries on from there, and nobody can decide (or sidestep) a returned step.
 */
class ApprovalReturnResubmitTest extends TestCase
{
    use RefreshDatabase, BuildsApprovalChain;

    private function routingFor(Document $doc, $user): DocumentRouting
    {
        return $doc->routings()->where('receiver_id', $user->id)->firstOrFail();
    }

    private function decide($user, DocumentRouting $r, string $decision, array $extra = [])
    {
        return $this->actingAs($user)->postJson(route('document-tracking.decide', $r), array_merge(['decision' => $decision], $extra));
    }

    private function sendBack($approver, Document $doc)
    {
        return $this->actingAs($approver)->postJson(route('document-tracking.return', $this->routingFor($doc, $approver)), ['return_reason' => 'Please revise the budget']);
    }

    /** @return array{0:\App\Models\User,1:\App\Models\User,2:array,3:Document} */
    private function returnedByChief(): array
    {
        Mail::fake();
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $doc = $this->fileDocument($this->chainType(), $filer);
        $this->sendBack($chief, $doc)->assertRedirect();

        return [$filer, $chief, $h, $doc->fresh()];
    }

    public function test_review_endpoint_refuses_every_decision_on_an_approval_step(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $doc = $this->fileDocument($this->chainType(), $filer);
        $routing = $this->routingFor($doc, $chief);

        foreach ([
            ['decision' => 'return', 'return_target' => 'original', 'return_reason' => 'x'],
            ['decision' => 'forward', 'forward_to' => $filer->id],
            ['decision' => 'complete'],
        ] as $payload) {
            $this->actingAs($chief)->postJson(route('document-tracking.review', $routing), $payload)->assertUnprocessable();
        }

        $this->assertSame('Pending', $routing->fresh()->status);
        $this->assertSame($doc->routings()->count(), DocumentRouting::where('document_id', $doc->id)->count(), 'no stray routing was created');
    }

    public function test_a_returned_document_cannot_be_decided_until_it_is_resubmitted(): void
    {
        [$filer, $chief, , $doc] = $this->returnedByChief();

        $this->assertSame('Returned', $doc->overall_status);
        $this->decide($chief, $this->routingFor($doc, $chief), 'approve')->assertUnprocessable();
        $this->assertSame('Returned', $this->routingFor($doc, $chief)->status);
    }

    public function test_a_sibling_holder_cannot_approve_what_a_colleague_returned(): void
    {
        Mail::fake();
        [$filer, $chief] = $this->filerWithChief();
        $h = $this->holdersForAllRoles();
        $second = $this->holder('Accountant');   // two Accountants share the step
        $doc = $this->fileDocument($this->chainType(), $filer);
        $this->decide($chief, $this->routingFor($doc, $chief), 'approve')->assertOk();

        $this->sendBack($h['acct'], $doc)->assertRedirect();

        $this->decide($second, $this->routingFor($doc, $second), 'approve')->assertUnprocessable();
        $this->assertSame('Returned', $doc->fresh()->overall_status);
    }

    public function test_the_filer_resubmits_to_the_same_approver_and_the_chain_continues(): void
    {
        [$filer, $chief, $h, $doc] = $this->returnedByChief();

        $this->actingAs($filer)->postJson(route('document-tracking.resubmit', $doc))->assertOk();

        $doc->refresh();
        $this->assertSame('In-Transit', $doc->overall_status);
        $this->assertSame($chief->id, (int) $doc->current_holder_id);
        $mine = $this->routingFor($doc, $chief);
        $this->assertSame('Pending', $mine->status);
        $this->assertNull($mine->decision);
        $this->assertNull($mine->returned_at);

        foreach ([$chief, $h['acct'], $h['bo'], $h['fad'], $h['ocd']] as $approver) {
            $this->decide($approver, $this->routingFor($doc, $approver), 'approve')->assertOk();
        }
        $this->assertSame('Completed', $doc->fresh()->overall_status);
    }

    public function test_a_co_proponent_may_resubmit_but_a_stranger_may_not(): void
    {
        Mail::fake();
        [$filer, $chief] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $co = $this->user();
        $doc = $this->fileDocument($this->chainType(), $filer, ['co_proponent_ids' => [$co->id]]);
        $this->sendBack($chief, $doc)->assertRedirect();

        $this->actingAs($this->user())->postJson(route('document-tracking.resubmit', $doc))->assertForbidden();
        $this->assertSame('Returned', $doc->fresh()->overall_status);

        $this->actingAs($co)->postJson(route('document-tracking.resubmit', $doc))->assertOk();
        $this->assertSame('In-Transit', $doc->fresh()->overall_status);
    }

    public function test_only_a_returned_approval_document_can_be_resubmitted(): void
    {
        [$filer, $chief] = $this->filerWithChief();
        $this->holdersForAllRoles();
        $doc = $this->fileDocument($this->chainType(), $filer);

        $this->actingAs($filer)->postJson(route('document-tracking.resubmit', $doc))->assertUnprocessable(); // not returned

        $this->decide($chief, $this->routingFor($doc, $chief), 'reject', ['confirm' => true, 'remarks' => 'Not this year'])->assertOk();
        $this->actingAs($filer)->postJson(route('document-tracking.resubmit', $doc))->assertUnprocessable(); // rejected is final
    }
}
