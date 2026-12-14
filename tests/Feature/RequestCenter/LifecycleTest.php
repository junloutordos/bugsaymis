<?php

namespace Tests\Feature\RequestCenter;

use App\Models\RequestCenter\DocumentType;
use App\Services\RequestCenter\CatalogueService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class LifecycleTest extends TestCase
{
    use RefreshDatabase, MakesRequests;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->travelTo(Carbon::parse('2026-12-14 09:00', 'Asia/Manila'));
    }

    private const PAID = ['or_number' => '0045821', 'amount_paid' => 150];

    private function assertHttp(int $status, callable $fn): void
    {
        try {
            $fn();
            $this->fail("Expected HTTP $status");
        } catch (HttpException $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }

    public function test_mixed_paid_and_free_request_asks_payment_once_and_releases_once(): void
    {
        $request = $this->received(['TOR', 'GMC']);
        $this->assertSame('received', $request->status);
        $this->assertSame('2026-12-18', $request->items->first()->due_date->toDateString());

        $this->complete($request, 'TOR', 'Registrar');
        $this->complete($request, 'GMC', 'Guidance');
        $this->assertSame('processing', $request->fresh()->status);

        $this->complete($request, 'TOR', 'Accountant');
        $this->complete($request, 'TOR', 'Cashier', self::PAID);
        $this->assertSame('0045821', $request->fresh()->or_number);

        $this->complete($request, 'TOR', 'Registrar');
        $this->assertSame('processing', $request->fresh()->status);
        $this->complete($request, 'GMC', 'Guidance');
        $this->assertSame('ready', $request->fresh()->status);

        $this->service()->release($request->fresh(), $this->staff('Records'), 'Maria Santos', 'Driver license');
        $this->assertSame('released', $request->fresh()->status);
    }

    public function test_release_records_claimant_and_id_and_is_refused_before_every_item_is_prepared(): void
    {
        $request = $this->received(['GMC']);
        $records = $this->staff('Records');
        $this->assertHttp(409, fn () => $this->service()->release($request, $records, 'Maria Santos', 'Passport'));

        $this->complete($request, 'GMC', 'Guidance');
        $this->complete($request, 'GMC', 'Guidance');
        $this->service()->release($request->fresh(), $records, 'Juan Santos', 'Passport');

        $request->refresh();
        $this->assertSame(['Juan Santos', 'Passport', $records->id], [$request->claimed_by_name, $request->id_presented, $request->released_by]);
        $this->assertNotNull($request->released_at);
    }

    public function test_only_the_assigned_role_can_complete_a_step(): void
    {
        $request = $this->received(['TOR']);
        $this->assertHttp(403, fn () => $this->complete($request, 'TOR', 'Cashier'));
    }

    public function test_return_and_payment_pause_the_clock(): void
    {
        $request = $this->received(['TOR']);
        $this->complete($request, 'TOR', 'Registrar');

        // Waiting for the client to pay from Mon 14 to Wed 16: two working days are given back.
        $this->complete($request, 'TOR', 'Accountant');
        $this->travelTo(Carbon::parse('2026-12-16 09:00', 'Asia/Manila'));
        $this->complete($request, 'TOR', 'Cashier', self::PAID);
        $this->assertSame('2026-12-22', $request->items()->first()->due_date->toDateString());

        $this->service()->returnToRequester($request->fresh(), $this->staff('Registrar'), 'Clearer ID please');
        $this->assertSame('returned', $request->fresh()->status);
        $this->travelTo(Carbon::parse('2026-12-17 09:00', 'Asia/Manila'));
        $this->service()->resubmit($request->fresh(), [$this->pdf('valid_id')]);
        $this->assertSame('processing', $request->fresh()->status);
        $this->assertSame('2026-12-23', $request->items()->first()->due_date->toDateString());
        $this->assertSame(1, $request->attachments()->where('requirement_key', 'valid_id')->count());
    }

    public function test_time_spent_preparing_the_order_of_payment_counts_against_the_office(): void
    {
        $request = $this->received(['TOR']);
        $this->complete($request, 'TOR', 'Registrar');

        $this->travelTo(Carbon::parse('2026-12-16 09:00', 'Asia/Manila'));
        $this->assertNull($request->items()->first()->paused_at);
        $this->complete($request, 'TOR', 'Accountant');
        $this->complete($request, 'TOR', 'Cashier', self::PAID);

        $this->assertSame('2026-12-18', $request->items()->first()->due_date->toDateString());
    }

    public function test_illegal_transitions_are_refused(): void
    {
        $request = $this->received(['GMC']);
        $this->assertHttp(409, fn () => $this->service()->cancel($request, 'changed my mind'));
        $this->assertHttp(409, fn () => $this->service()->receive($request, $this->staff('Guidance')));
    }

    public function test_disapproving_every_item_disapproves_the_request(): void
    {
        $request = $this->received(['GMC']);
        $this->service()->disapprove($request->items->first(), $this->staff('Guidance'), 'Not eligible');
        $this->assertSame('disapproved', $request->fresh()->status);
    }

    public function test_missing_requirement_and_authorization_letter_are_rejected(): void
    {
        foreach ([[[], ['TOR'], [$this->pdf('valid_id')]], [['requester_kind' => 'representative'], ['GMC'], [$this->pdf('valid_id')]]] as [$data, $codes, $files]) {
            try {
                $this->fileRequest($codes, $data, $files);
                $this->fail('Filing should have been refused');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('attachments', $e->errors());
            }
        }
        $this->assertDatabaseCount('rc_requests', 0);
    }

    public function test_oversize_and_disguised_files_are_rejected(): void
    {
        $disguised = ['key' => 'valid_id', 'name' => 'x.pdf', 'data_uri' => 'data:application/pdf;base64,'.base64_encode('<?php echo 1;')];
        $big = ['key' => 'valid_id', 'name' => 'x.pdf', 'data_uri' => 'data:application/pdf;base64,'.base64_encode('%PDF-1.4'.str_repeat('0', 5 * 1024 * 1024))];
        foreach ([$disguised, $big] as $bad) {
            try {
                $this->fileRequest(['GMC'], [], [$bad]);
                $this->fail('File should have been refused');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('attachments', $e->errors());
            }
        }
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_editing_the_workflow_leaves_open_requests_unchanged_and_bad_settings_are_refused(): void
    {
        $request = $this->received(['TOR']);
        $type = DocumentType::where('code', 'TOR')->with('steps')->first();
        $data = $type->only(['code', 'name', 'audiences', 'fee_unit', 'arta_class', 'release_mode', 'requirements', 'is_active']) + ['fee' => 500, 'processing_days' => 7];
        $steps = [['name' => 'Release', 'kind' => 'release', 'role_name' => 'Records', 'target_minutes' => 5]];
        $catalogue = app(CatalogueService::class);
        $admin = $this->staff('Registrar');

        $catalogue->save($type, $data, $steps, $admin);
        $item = $request->items()->with('steps')->first();
        $this->assertSame(['150.00', 4, 5], [$item->fee, $item->processing_days, $item->steps->count()]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'request_center.catalogue_saved']);

        foreach ([
            [['processing_days' => 8] + $data, $steps],
            [['release_mode' => 'digital'] + $data, $steps],
            [$data, [['name' => 'Prepare', 'kind' => 'prepare', 'role_name' => 'Registrar', 'target_minutes' => 5]]],
            [$data, [...$steps, ['name' => 'Payment', 'kind' => 'payment', 'role_name' => 'Cashier', 'target_minutes' => 5]]],
        ] as [$d, $s]) {
            try {
                $catalogue->save($type, $d, $s, $admin);
                $this->fail('Setting should have been refused');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_only_the_office_holding_the_request_can_verify_its_files(): void
    {
        [$request] = $this->fileRequest(['GMC']);
        $this->assertHttp(403, fn () => $this->service()->verify($request->attachments->first(), $this->staff('Cashier')));
        $this->assertNull($request->attachments()->first()->verified_at);
    }

    public function test_a_resubmitted_file_must_be_verified_before_work_continues(): void
    {
        $request = $this->received(['GMC']);
        $this->service()->returnToRequester($request, $this->staff('Guidance'), 'Blurred');
        $this->service()->resubmit($request->fresh(), [$this->pdf('valid_id')]);

        $this->assertSame(['valid_id'], $request->attachments()->pluck('requirement_key')->all());
        $this->assertHttp(409, fn () => $this->complete($request->fresh(), 'GMC', 'Guidance'));

        $this->service()->verify($request->attachments()->where('requirement_key', 'valid_id')->first(), $this->staff('Guidance'));
        $this->complete($request->fresh(), 'GMC', 'Guidance');
        $this->assertSame('processing', $request->fresh()->status);
    }

    public function test_internal_and_walk_in_filing_cannot_be_claimed_by_an_anonymous_caller(): void
    {
        $data = ['requester_kind' => 'self', 'requester_name' => 'X', 'scholar_name' => 'X', 'purpose' => 'x'];
        $this->assertHttp(403, fn () => $this->service()->file($data + ['series' => 'I'], [$this->typeId('GMC')], [], null));
        $this->assertHttp(403, fn () => $this->service()->file($data + ['series' => 'A', 'walk_in' => true], [$this->typeId('GMC')], [], null));
        $this->assertHttp(403, fn () => $this->service()->file($data + ['series' => 'A', 'walk_in' => true], [$this->typeId('GMC')], [], $this->staff('Faculty')));
    }
}
