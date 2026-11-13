<?php

namespace Tests\Feature\SoftwareRequests;

use App\Models\ITJobRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ItjrSoftwareRedirectTest extends TestCase
{
    use RefreshDatabase;

    public static function softwareCategories(): array
    {
        return [['Software Development'], ['Software Modification']];
    }

    #[DataProvider('softwareCategories')]
    public function test_itjr_store_rejects_software_categories(string $category): void
    {
        $user = User::factory()->create(['account_type' => 'employee']);

        $this->actingAs($user)
            ->post(route('jobrequests.store'), [
                'category'    => $category,
                'title'       => 'Visitor logbook',
                'description' => 'We need a digital visitor logbook.',
            ])
            ->assertSessionHasErrors('category');

        $this->assertSame(0, ITJobRequest::count());
    }

    public function test_software_request_form_opens_for_employee_with_prefill_params(): void
    {
        $user = User::factory()->create(['account_type' => 'employee']);

        $this->actingAs($user)
            ->get(route('software-requests.create', ['type' => 'new_module', 'title' => 'Visitor logbook']))
            ->assertOk();
    }
}
