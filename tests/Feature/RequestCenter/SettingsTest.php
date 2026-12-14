<?php

namespace Tests\Feature\RequestCenter;

use App\Models\RequestCenter\DocumentType;
use App\Models\RequestCenter\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    public function test_only_managers_can_open_and_save_settings(): void
    {
        $this->actingAs($this->staff('Cashier'))->get(route('request-center.settings.index'))->assertForbidden();
        $this->actingAs($this->staff('Registrar'))->get(route('request-center.settings.index'))->assertOk();

        $this->staff('Guidance');
        $this->staff('Records');
        $this->actingAs($this->staff('Registrar'));
        $type = DocumentType::with('steps')->where('code', 'GMC')->first();
        $this->put(route('request-center.settings.documents.update', $type), [
            'code' => 'GMC', 'name' => 'Good Moral', 'audiences' => ['alumni'], 'fee' => 25, 'fee_unit' => 'flat',
            'arta_class' => 'simple', 'processing_days' => 3, 'requirements' => $type->requirements, 'is_active' => true,
            'steps' => [['name' => 'Check', 'kind' => 'review', 'role_name' => 'Guidance', 'target_minutes' => 5], ['name' => 'Release', 'kind' => 'release', 'role_name' => 'Records', 'target_minutes' => 5]],
        ])->assertSessionHasNoErrors();

        $type->refresh()->load('steps');
        $this->assertSame(['25.00', 3, ['review', 'release']], [$type->fee, $type->processing_days, $type->steps->pluck('kind')->all()]);
    }

    public function test_public_form_needs_a_privacy_notice_and_numbers_cannot_go_backwards(): void
    {
        Storage::fake('s3');
        $this->actingAs($this->staff('Registrar'));
        $this->put(route('request-center.settings.general'), ['public_enabled' => true, 'privacy_notice' => '', 'claim_location' => 'Records'])
            ->assertSessionHasErrors('privacy_notice');
        $this->assertSame('0', Setting::get('public_enabled'));

        $this->fileRequest(['GMC']);
        $this->put(route('request-center.settings.sequences'), ['A' => 1, 'S' => 1, 'I' => 1])->assertSessionHasErrors('A');
        $this->put(route('request-center.settings.sequences'), ['A' => 48, 'S' => 112, 'I' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('rc_sequences', ['series' => 'S', 'next_seq' => 112]);
    }
}
