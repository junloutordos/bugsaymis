<?php

namespace Tests\Feature;

use App\Models\PMS;
use App\Models\Role;
use App\Models\User;
use App\Services\DigitalSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PmsEquipmentsSignatureTest extends TestCase
{
    use \Tests\Support\AssumesSignerPin;

    use RefreshDatabase;

    public function test_printable_schedule_receives_the_preparers_signature_image(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('signatures/prep.png', 'PNGDATA');

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $prep = User::factory()->create(['electronic_signature' => 'signatures/prep.png']);

        $pms = PMS::create([
            'title' => 'Test PMS', 'frequency' => 'Bi-Annual', 'status' => 'Pending',
            'approval_status' => 'pending', 'created_by' => $prep->id,
        ]);
        app(DigitalSignatureService::class)->sign(
            $prep, PMS::class, $pms->id, 'PMS Schedule: Test PMS',
            PMS::class . $pms->id . 'prepared_by', ['stage' => 'prepared_by'],
        );

        $this->actingAs($admin)
            ->get(route('ict-pms.show-equipments', $pms->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('prepared_by.name', $prep->name)
                ->where('prepared_by.signature_uri', 'data:image/png;base64,' . base64_encode('PNGDATA'))
                ->where('noted_by', null));
    }

    public function test_pms_list_page_carries_signatories_with_signature_image(): void
    {
        Storage::fake('s3');
        Storage::disk('s3')->put('signatures/prep.png', 'PNGDATA');

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'Administrator'])->id);
        $prep = User::factory()->create(['electronic_signature' => 'signatures/prep.png']);

        $signed = PMS::create(['title' => 'A', 'frequency' => 'Bi-Annual', 'status' => 'Pending', 'approval_status' => 'pending', 'created_by' => $prep->id]);
        $unsigned = PMS::create(['title' => 'B', 'frequency' => 'Bi-Annual', 'status' => 'Pending', 'approval_status' => 'pending', 'created_by' => $prep->id]);
        app(DigitalSignatureService::class)->sign(
            $prep, PMS::class, $signed->id, 'PMS Schedule: A', PMS::class . $signed->id . 'prepared_by', ['stage' => 'prepared_by'],
        );

        $this->actingAs($admin)
            ->get(route('ict-pms.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where("signatories.{$signed->id}.prepared_by.signature_uri", 'data:image/png;base64,' . base64_encode('PNGDATA'))
                ->where("signatories.{$signed->id}.prepared_by.name", $prep->name)
                ->where("signatories.{$unsigned->id}.prepared_by.signature_uri", null)
                ->where("signatories.{$signed->id}.noted_by", null));
    }
}
