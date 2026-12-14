<?php

namespace Tests\Feature\RequestCenter;

use App\Models\RequestCenter\DocumentType;
use App\Models\RequestCenter\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogueSeedTest extends TestCase
{
    use RefreshDatabase;

    public function test_seed_matches_the_charter(): void
    {
        $this->assertSame(12, DocumentType::count());

        $tor = DocumentType::where('code', 'TOR')->firstOrFail();
        $this->assertSame('150.00', $tor->fee);
        $this->assertSame(4, $tor->processing_days);
        $this->assertSame('complex', $tor->arta_class);
        $this->assertSame('manual', $tor->release_mode);
        $this->assertSame(
            ['review', 'order_of_payment', 'payment', 'prepare', 'release'],
            $tor->steps->pluck('kind')->all(),
        );
        $this->assertSame(['valid_id', 'clearance'], array_column($tor->requirements, 'key'));

        $this->assertSame('Guidance', DocumentType::where('code', 'GMC')->firstOrFail()->steps->first()->role_name);
        $this->assertSame('0', Setting::get('public_enabled'));
    }
}
