<?php

namespace Tests\Feature\GeneralServices;

use App\Models\Facility;
use App\Models\FacilityRequest;
use App\Models\Role;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Models\VehicleRequest;
use App\Models\WorkRequest;
use App\Models\WorkRequestPreRepairInspection;
use App\Support\FacilityPermitForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The GSU QMS forms (GSM-01/02/03/09/14) print as mPDF documents, like the IT Job Request.
 */
class GsuFormPdfTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'Administrator']);
        $user->roles()->attach($role);

        return $user;
    }

    private function assertPdf($response): void
    {
        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    public function test_service_request_prints_as_pdf_when_approved(): void
    {
        $requester = User::factory()->create();
        $sr = ServiceRequest::create([
            'service_type' => 'Reproduction', 'copies' => 40, 'sheets_per_set' => 2,
            'date_needed'  => now()->addDay()->toDateString(), 'time_needed' => '08:00',
            'purposes'     => 'Exam papers', 'details' => 'Double sided',
            'status'       => 'FAD Approved', 'requestor_id' => $requester->id,
        ]);

        $this->assertPdf($this->actingAs($this->admin())->get(route('service-requests.print', $sr->id)));
    }

    public function test_service_request_print_is_blocked_until_approved(): void
    {
        $sr = ServiceRequest::create([
            'service_type' => 'Security', 'date_needed' => now()->addDay()->toDateString(),
            'purposes' => 'Event', 'status' => 'Pending', 'requestor_id' => User::factory()->create()->id,
        ]);

        $this->actingAs($this->admin())->get(route('service-requests.print', $sr->id))->assertForbidden();
    }

    public function test_vehicle_request_prints_as_pdf_after_ocd_approval(): void
    {
        $vr = VehicleRequest::factory()->create([
            'requestor_id' => User::factory()->create()->id,
            'status'       => 'OCD Approved',
            'destination'  => 'Butuan City',
            'vehicle_type' => 'Van',
        ]);

        $this->assertPdf($this->actingAs($this->admin())->get(route('vehicle-requests.print', $vr->id)));
    }

    public function test_vehicle_request_print_is_blocked_before_ocd_approval(): void
    {
        $vr = VehicleRequest::factory()->create([
            'requestor_id' => User::factory()->create()->id,
            'status'       => 'Pending',
        ]);

        $this->actingAs($this->admin())->get(route('vehicle-requests.print', $vr->id))->assertForbidden();
    }

    public function test_facility_request_prints_as_pdf(): void
    {
        $gym = Facility::create(['name' => 'Gymnasium', 'location' => 'Main', 'capacity' => 100, 'status' => 'active']);
        $fr = FacilityRequest::create([
            'requestor_id' => User::factory()->create()->id,
            'activity' => 'Sports Fest', 'purpose' => 'Intramurals', 'nature' => 'Others: Sports',
            'date_start' => now()->addDays(5)->toDateString(), 'date_end' => now()->addDays(6)->toDateString(),
            'time_start' => '08:00', 'time_end' => '17:00', 'participants' => 'Students', 'male' => 10, 'female' => 12,
            'venue' => [$gym->id], 'equipment' => ['Chairs', 'Sound System'], 'equipment_quantities' => ['Chairs' => 50, 'Sound System' => 1],
            'status' => 'OCD Approved',
        ]);

        $this->assertPdf($this->actingAs($this->admin())->get(route('facility-requests.print', $fr->id)));
    }

    public function test_facility_permit_form_maps_requests_onto_form_checkboxes(): void
    {
        $av = Facility::create(['name' => 'Audio Visual Room', 'location' => 'A', 'capacity' => 30, 'status' => 'active']);
        $hall = Facility::create(['name' => 'Multi-Purpose Hall', 'location' => 'B', 'capacity' => 300, 'status' => 'active']);

        $fr = new FacilityRequest([
            'nature'               => 'Others: Sports clinic',
            'venue'                => [$av->id, $hall->id],
            'equipment'            => ['Microphone', 'Airconditioner', 'Sound System'],
            'equipment_quantities' => ['Microphone' => 2, 'Airconditioner' => 1, 'Sound System' => 1],
        ]);

        $map = FacilityPermitForm::build($fr);

        $this->assertSame('Others', $map['nature']);
        $this->assertSame('Sports clinic', $map['natureOther']);
        $this->assertSame(['Audio-Visual Room'], $map['venueChecked']);
        $this->assertSame('Multi-Purpose Hall', $map['venueOther']);

        $flat = collect($map['equipmentRows'])->flatten(1)->keyBy('label');
        $this->assertTrue($flat['Microphones']['checked']);
        $this->assertEquals(2, $flat['Microphones']['qty']);
        $this->assertTrue($flat['Airconditioning Unit']['checked']);
        $this->assertFalse($flat['Chairs']['checked']);
        $this->assertStringContainsString('Sound System', $map['othersText']);
    }

    public function test_work_request_prints_as_pdf(): void
    {
        $wr = WorkRequest::create([
            'issue' => 'Broken door', 'description' => 'Door will not close',
            'requester_id' => User::factory()->create()->id, 'status' => 'FAD Approved',
        ]);

        $this->assertPdf($this->actingAs($this->admin())->get(route('work-requests.print', $wr->id)));
    }

    public function test_pre_repair_inspection_prints_as_pdf_and_404s_without_a_report(): void
    {
        $wr = WorkRequest::create([
            'issue' => 'Leaking roof', 'description' => 'Leak', 'requester_id' => User::factory()->create()->id,
            'status' => 'GSU Approved',
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('work-requests.pre-repair-inspection.print', $wr->id))
            ->assertNotFound();

        WorkRequestPreRepairInspection::create([
            'work_request_id' => $wr->id, 'status' => 'draft', 'asset_type' => 'building_facility',
            'building_facility' => 'Main Building', 'nature_of_defect' => 'Leak',
            'material_items' => [['item_description' => 'Roof sealant', 'qty' => 2, 'unit_cost' => 350, 'total' => 700]],
            'total_material_cost' => 700, 'total_estimated_repair_cost' => 700,
        ]);

        $this->assertPdf($this->actingAs($admin)->get(route('work-requests.pre-repair-inspection.print', $wr->id)));
    }
}
