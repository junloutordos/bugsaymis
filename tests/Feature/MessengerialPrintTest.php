<?php

namespace Tests\Feature;

use App\Models\MessengerialRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The approved messengerial request prints as RMU-04 + RMU-05 on one A4 page, once (a single copy per page). */
class MessengerialPrintTest extends TestCase
{
    use RefreshDatabase;

    private User $requester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requester = User::factory()->create(['email' => 'req@crc.pshs.edu.ph', 'name' => 'Dela Cruz, Juan', 'position' => 'Teacher III']);
    }

    private function request(string $status = 'Approved', array $o = []): MessengerialRequest
    {
        return MessengerialRequest::create($o + [
            'user_id' => $this->requester->id, 'requestor' => 'Dela Cruz, Juan', 'email' => 'req@crc.pshs.edu.ph', 'unit' => 'CID',
            'purpose' => 'Submit board resolution', 'destination' => 'DepEd Region XIII, Butuan City',
            'reference_no' => 'MSG-2026-10-0007', 'status' => $status, 'messengerial_kinds' => ['Letter Envelope', 'Box Small'],
            'consignee_name' => 'Maria Santos', 'consignee_contact' => '09171234567', 'delivery_methods' => ['Hand-Carry'],
        ]);
    }

    private function manager(): User
    {
        $perm = Permission::firstOrCreate(['name' => 'messengerial.manage'], ['module' => 'Messengerial']);
        $role = Role::firstOrCreate(['name' => 'Records']);
        $role->permissions()->syncWithoutDetaching($perm);
        $u = User::factory()->create();
        $u->roles()->attach($role);

        return $u;
    }

    public function test_the_print_page_holds_one_copy_of_the_request_form_and_slip(): void
    {
        $r = $this->request();

        $html = $this->actingAs($this->requester)->get(route('messengerial.print', $r))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'REQUEST FOR MESSENGERIAL SERVICES'));
        $this->assertSame(1, substr_count($html, 'TRANSMITTAL SLIP</div>'));
        $this->assertSame(1, substr_count($html, 'PSHS-00-F-RMU-04-Ver02-Rev0-10/18/20'));
        $this->assertSame(1, substr_count($html, 'PSHS-00-F-RMU-05-Ver02-Rev0-10/18/20'));
        $this->assertStringNotContainsString('Duplicate copy', $html);
        $this->assertSame(1, substr_count($html, 'class="sheet"'));
        $this->assertStringContainsString('size: A4', $html);
        foreach (['MSG-2026-10-0007', 'Submit board resolution', 'Maria Santos', '09171234567', 'Letter Envelope, Box Small', 'CID / Teacher III', 'Division Chief'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('OCD', $html);
    }

    public function test_the_requester_can_still_print_after_delivery_and_after_rating(): void
    {
        foreach (['Completed', 'Rated'] as $status) {
            $r = $this->request($status, ['reference_no' => "MSG-{$status}"]);
            $this->actingAs($this->requester)->get(route('messengerial.print', $r))->assertOk()->assertSee("MSG-{$status}");
        }
    }

    public function test_the_requester_can_still_open_the_received_copy_after_rating(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('messengerial_proofs/p.pdf', '%PDF-1.4 proof');
        $r = $this->request('Rated', ['proof_of_delivery' => 'messengerial_proofs/p.pdf']);

        $this->actingAs($this->requester)->get(route('messengerial.proof', $r))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_index_flags_the_received_copy_viewable_for_a_rated_request_even_with_email_case_difference(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('messengerial_proofs/p.pdf', '%PDF-1.4 proof');
        $r = $this->request('Rated', ['proof_of_delivery' => 'messengerial_proofs/p.pdf', 'user_id' => null, 'email' => 'REQ@crc.pshs.edu.ph']);

        $this->actingAs($this->requester)->get(route('messengerial.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('requests.data.0.can_view_proof', true));
        $this->actingAs($this->requester)->get(route('messengerial.proof', $r))->assertOk();

        $other = User::factory()->create();
        $this->actingAs($other)->get(route('messengerial.proof', $r))->assertForbidden();
    }

    public function test_an_unrelated_user_cannot_print_but_records_can(): void
    {
        $r = $this->request();

        $this->actingAs(User::factory()->create(['email' => 'other@crc.pshs.edu.ph']))->get(route('messengerial.print', $r))->assertForbidden();
        $this->actingAs($this->manager())->get(route('messengerial.print', $r))->assertOk();
    }

    public function test_the_requesters_stored_signature_prints_from_s3(): void
    {
        Storage::fake('s3');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        Storage::disk('s3')->put('signatures/req.png', $png);
        $this->requester->forceFill(['electronic_signature' => 'signatures/req.png'])->save();
        $r = $this->request();

        $html = $this->actingAs($this->requester)->get(route('messengerial.print', $r))->assertOk()->getContent();

        $this->assertStringContainsString('data:image/png;base64,'.base64_encode($png), $html);
        $this->assertStringNotContainsString('/storage/signatures', $html);
    }

    public function test_the_separate_ocd_approval_step_is_gone(): void
    {
        $this->assertFalse(Route::has('messengerial.ocd-approval'));
        $this->assertFalse(Route::has('messengerial.ocd-action'));
    }

    public function test_requests_already_at_ocd_approved_become_approved(): void
    {
        $a = $this->request('OCD Approved', ['reference_no' => 'A']);
        $b = $this->request('Completed', ['reference_no' => 'B']);

        (include base_path('database/migrations/2026_10_26_130000_fold_ocd_approved_messengerial_status.php'))->up();

        $this->assertSame('Approved', $a->fresh()->status);
        $this->assertSame('Completed', $b->fresh()->status);
    }
}
