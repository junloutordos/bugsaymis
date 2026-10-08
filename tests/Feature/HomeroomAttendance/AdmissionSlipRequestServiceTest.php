<?php

namespace Tests\Feature\HomeroomAttendance;

use App\Models\HomeroomAttendance\AdmissionSlipRequest;
use App\Services\HomeroomAttendance\AdmissionSlipRequestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\HomeroomAttendance\Concerns\BuildsHomeroomFixtures;
use Tests\TestCase;

class AdmissionSlipRequestServiceTest extends TestCase
{
    use BuildsHomeroomFixtures, RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpHomeroom();
        Storage::fake('s3');
    }

    private function svc(): AdmissionSlipRequestService
    {
        return app(AdmissionSlipRequestService::class);
    }

    private function absentStudent(): array
    {
        $s = $this->makeStudent();
        $this->enrollInHomeroom($s);
        $rec = $this->makeHomeroomRecord($s, '2026-08-12', 'absent');

        return [$s, 'homeroom:'.$rec->id, $rec];
    }

    public function test_submit_creates_pending_request_and_notifies_registrars(): void
    {
        $registrar = $this->makeRegistrar();
        [$s, $key] = $this->absentStudent();

        $req = $this->svc()->submit($s->id, [$key], 'Fever', 'medical_certificate', 'data:image/png;base64,'.self::PNG);

        $this->assertSame('pending', $req->status);
        $this->assertSame($this->section->id, $req->section_id);
        $this->assertSame('absence', $req->items[0]['infraction_type']);
        $this->assertNotNull($req->supporting_document_path);
        Storage::disk('s3')->assertExists($req->supporting_document_path);
        $this->assertSame(1, DatabaseNotification::where('notifiable_id', $registrar->id)->count());
    }

    public function test_submit_without_document_is_allowed(): void
    {
        [$s, $key] = $this->absentStudent();
        $req = $this->svc()->submit($s->id, [$key], 'Fever', null, null);
        $this->assertNull($req->supporting_document_path);
    }

    public function test_cannot_request_another_students_item(): void
    {
        [, $key] = $this->absentStudent();
        $other = $this->makeStudent();
        $this->enrollInHomeroom($other);

        $this->expectException(HttpException::class);
        $this->svc()->submit($other->id, [$key], 'Not mine', null, null);
    }

    public function test_cannot_request_the_same_item_twice(): void
    {
        [$s, $key] = $this->absentStudent();
        $this->svc()->submit($s->id, [$key], 'Fever', null, null);

        $this->expectException(HttpException::class);
        $this->svc()->submit($s->id, [$key], 'Again', null, null);
    }

    public function test_empty_selection_is_rejected(): void
    {
        [$s] = $this->absentStudent();
        $this->expectException(HttpException::class);
        $this->svc()->submit($s->id, [], 'x', null, null);
    }

    /** @dataProvider badDocuments */
    public function test_bad_documents_are_rejected_and_nothing_is_written(string $payload): void
    {
        [$s, $key] = $this->absentStudent();

        try {
            $this->svc()->submit($s->id, [$key], 'Fever', 'parent_letter', $payload);
            $this->fail('expected 422');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $this->assertSame([], Storage::disk('s3')->allFiles());
        $this->assertSame(0, AdmissionSlipRequest::count());
    }

    public static function badDocuments(): array
    {
        return [
            'not base64' => ['data:image/png;base64,@@@not-base64@@@'],
            'empty' => ['data:image/png;base64,'],
            'svg disguised as png' => ['data:image/png;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')],
            'html' => ['data:text/html;base64,'.base64_encode('<html><script>1</script></html>')],
            'oversized' => ['data:image/png;base64,'.base64_encode(str_repeat("\x89PNG", 3_000_000))],
        ];
    }

    public function test_student_can_cancel_own_pending_request_only(): void
    {
        [$s, $key] = $this->absentStudent();
        $req = $this->svc()->submit($s->id, [$key], 'Fever', null, null);
        $stranger = $this->makeStudent();

        try {
            $this->svc()->cancel($req, $stranger->id);
            $this->fail('expected 404');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        $this->svc()->cancel($req, $s->id);
        $this->assertSame('cancelled', $req->fresh()->status);

        $this->expectException(HttpException::class);
        $this->svc()->cancel($req->fresh(), $s->id); // no longer pending
    }

    public function test_cancelled_item_can_be_requested_again(): void
    {
        [$s, $key] = $this->absentStudent();
        $req = $this->svc()->submit($s->id, [$key], 'Fever', null, null);
        $this->svc()->cancel($req, $s->id);

        $again = $this->svc()->submit($s->id, [$key], 'Fever again', null, null);
        $this->assertSame('pending', $again->status);
    }
}
