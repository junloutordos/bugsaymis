<?php

namespace Tests\Feature\Rbac;

use App\Models\AccessDelegation;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\Rbac\DelegationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DelegationServiceTest extends TestCase
{
    use RefreshDatabase;

    private DelegationService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(DelegationService::class);
    }

    private function emp(array $attrs = []): User
    {
        return User::factory()->create(['account_type' => 'employee'] + $attrs);
    }

    private function admin(): User
    {
        $u = $this->emp();
        $u->roles()->attach(Role::firstOrCreate(['name' => 'Administrator']));

        return $u->fresh();
    }

    public function test_admin_creates_open_ended_delegation_and_delegate_covers_the_teacher(): void
    {
        [$admin, $teacher, $sub] = [$this->admin(), $this->emp(), $this->emp()];

        $d = $this->svc->create($admin, $teacher, $sub, ['class_records', 'wat'], null, null, 'Maternity leave');

        $this->assertSame('active', $d->status);
        $this->assertNull($d->ends_on);
        $this->assertSame([$teacher->id], $sub->coveredUserIds('class_records'));
        $this->assertSame([$teacher->id], $sub->coveredUserIds('wat'));
        $this->assertSame([], $sub->coveredUserIds('ila'), 'modules not delegated stay uncovered');
        $this->assertTrue($sub->covers($teacher->id, 'class_records'));
        $this->assertFalse($teacher->covers($sub->id, 'class_records'), 'cover is one-directional');
        $this->assertEqualsCanonicalizing([$sub->id, $teacher->id], $sub->actingIds('wat'));
    }

    public function test_non_admin_cannot_create_or_end(): void
    {
        [$teacher, $sub, $other] = [$this->emp(), $this->emp(), $this->emp()];

        try {
            $this->svc->create($other, $teacher, $sub, ['class_records']);
            $this->fail('expected a validation error');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('delegation', $e->errors());
        }

        $d = $this->svc->create($this->admin(), $teacher, $sub, ['class_records']);
        $this->expectException(ValidationException::class);
        $this->svc->end($other, $d);
    }

    public function test_end_removes_access_immediately_and_is_audited(): void
    {
        [$admin, $teacher, $sub] = [$this->admin(), $this->emp(), $this->emp()];
        $d = $this->svc->create($admin, $teacher, $sub, ['class_records']);
        $this->assertTrue($sub->covers($teacher->id, 'class_records'));

        $this->svc->end($admin, $d, 'Teacher is back');

        $this->assertFalse($sub->covers($teacher->id, 'class_records'));
        $d->refresh();
        $this->assertSame('ended', $d->status);
        $this->assertSame($admin->id, $d->ended_by);
        $this->assertSame(['rbac.delegation_created', 'rbac.delegation_ended'], AuditLog::where('action', 'like', 'rbac.%')->orderBy('id')->pluck('action')->all());

        $this->expectException(ValidationException::class);
        $this->svc->end($admin, $d);
    }

    public function test_date_window_is_respected(): void
    {
        [$admin, $teacher, $sub, $later, $past] = [$this->admin(), $this->emp(), $this->emp(), $this->emp(), $this->emp()];

        $this->svc->create($admin, $teacher, $later, ['wat'], now()->addDays(3)->toDateString());
        $this->svc->create($admin, $teacher, $past, ['wat'], now()->subDays(10)->toDateString(), now()->subDays(2)->toDateString());
        $this->svc->create($admin, $teacher, $sub, ['wat'], now()->subDay()->toDateString(), now()->toDateString());

        $this->assertSame([], $later->coveredUserIds('wat'), 'not started yet');
        $this->assertSame([], $past->coveredUserIds('wat'), 'expired');
        $this->assertSame([$teacher->id], $sub->coveredUserIds('wat'), 'ends_on is inclusive');
    }

    public function test_guards(): void
    {
        [$admin, $teacher, $sub] = [$this->admin(), $this->emp(), $this->emp()];

        $cases = [
            'self'      => fn () => $this->svc->create($admin, $teacher, $teacher, ['wat']),
            'no module' => fn () => $this->svc->create($admin, $teacher, $sub, []),
            'bad module' => fn () => $this->svc->create($admin, $teacher, $sub, ['payroll']),
            'admin delegator' => fn () => $this->svc->create($admin, $this->admin(), $sub, ['wat']),
            'inactive delegate' => fn () => $this->svc->create($admin, $teacher, $this->emp(['status' => 'inactive']), ['wat']),
            'end before start' => fn () => $this->svc->create($admin, $teacher, $sub, ['wat'], '2026-11-10', '2026-11-01'),
        ];

        foreach ($cases as $label => $run) {
            try {
                $run();
                $this->fail("{$label}: expected a validation error");
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors(), $label);
            }
        }

        $this->assertSame(0, AccessDelegation::count());
    }

    public function test_overlap_on_same_pair_and_module_is_rejected_but_other_modules_are_fine(): void
    {
        [$admin, $teacher, $sub] = [$this->admin(), $this->emp(), $this->emp()];
        $this->svc->create($admin, $teacher, $sub, ['wat']);

        $this->svc->create($admin, $teacher, $sub, ['ila']);            // different module → ok
        $this->expectException(ValidationException::class);
        $this->svc->create($admin, $teacher, $sub, ['wat', 'ila']);     // shares wat, overlaps in time
    }

    public function test_cover_is_not_transitive(): void
    {
        [$admin, $a, $b, $c] = [$this->admin(), $this->emp(), $this->emp(), $this->emp()];
        $this->svc->create($admin, $b, $a, ['class_records']);   // A covers B
        $this->svc->create($admin, $c, $b, ['class_records']);   // B covers C

        $this->assertSame([$b->id], $a->coveredUserIds('class_records'));
        $this->assertFalse($a->covers($c->id, 'class_records'));
    }

    public function test_both_parties_are_notified_on_start_and_end(): void
    {
        [$admin, $teacher, $sub] = [$this->admin(), $this->emp(), $this->emp()];
        $d = $this->svc->create($admin, $teacher, $sub, ['class_records']);
        $this->assertSame(1, $teacher->notifications()->count());
        $this->assertSame(1, $sub->notifications()->count());

        $this->svc->end($admin, $d);
        $this->assertSame(2, $teacher->notifications()->count());
        $this->assertSame(2, $sub->notifications()->count());
    }
}
