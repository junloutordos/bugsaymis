<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SCM\ScmDocumentTables;
use App\Support\StudentOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentListSortTest extends TestCase
{
    use RefreshDatabase;

    private function directorsListVm(): array
    {
        $row = fn ($no, $name) => ['no' => $no, 'name' => $name, 'scholar' => '', 'average' => 1.25];

        return ['meta' => [], 'documents' => ['directors_list' => [
            'males' => [$row(1, 'DELA CRUZ, JUAN'), $row(2, 'REYES, PEDRO')],
            'females' => [$row(1, 'ABAD, ANA'), $row(2, 'SANTOS, MARIA')],
            'count' => ['male' => 2, 'female' => 2],
            'footer' => '',
        ]]];
    }

    public function test_the_default_applies_until_a_user_picks_a_mode(): void
    {
        $this->actingAs(User::factory()->create(['student_list_sort' => null]));

        $this->assertSame('sex', StudentOrder::mode('sex'));
        $this->assertSame('alpha', StudentOrder::mode('alpha'));
    }

    public function test_user_can_save_a_mode_and_it_overrides_every_list_default(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('preferences.student-sort'), ['mode' => 'alpha'])
            ->assertOk()->assertJson(['mode' => 'alpha']);

        $this->assertSame('alpha', $user->fresh()->student_list_sort);
        $this->assertSame('alpha', StudentOrder::mode('sex'));
    }

    public function test_an_unknown_mode_is_rejected(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson(route('preferences.student-sort'), ['mode' => 'height'])
            ->assertStatus(422);
    }

    public function test_sort_rows_orders_males_first_only_in_sex_mode(): void
    {
        $rows = [
            ['sex' => 'Female', 'name' => 'ABAD'], ['sex' => 'Male', 'name' => 'REYES'],
            ['sex' => 'F', 'name' => 'CRUZ'], ['sex' => 'M', 'name' => 'ÑAÑEZ'], ['sex' => 'M', 'name' => 'ocampo'],
        ];
        $get = fn ($r) => [$r['sex'], $r['name'], null, null];

        $this->actingAs(User::factory()->create(['student_list_sort' => 'alpha']));
        $this->assertSame(['ABAD', 'CRUZ', 'ÑAÑEZ', 'ocampo', 'REYES'], array_column(StudentOrder::sortRows($rows, 'sex', $get), 'name'));

        $this->actingAs(User::factory()->create(['student_list_sort' => 'sex']));
        $this->assertSame(['ÑAÑEZ', 'ocampo', 'REYES', 'ABAD', 'CRUZ'], array_column(StudentOrder::sortRows($rows, 'alpha', $get), 'name'));
    }

    public function test_scm_table_follows_the_viewers_choice_even_for_a_frozen_snapshot(): void
    {
        $this->actingAs(User::factory()->create(['student_list_sort' => 'sex']));
        $rows = ScmDocumentTables::forViewModel($this->directorsListVm())['directors_list'][0]['rows'];
        $this->assertSame('MALE', $rows[0]['_heading']);

        $this->actingAs(User::factory()->create(['student_list_sort' => 'alpha']));
        $rows = ScmDocumentTables::forViewModel($this->directorsListVm())['directors_list'][0]['rows'];
        $this->assertSame([], array_filter($rows, fn ($r) => isset($r['_heading'])));
        $this->assertSame(['ABAD, ANA', 'DELA CRUZ, JUAN', 'REYES, PEDRO', 'SANTOS, MARIA'], array_column($rows, 'name'));
        $this->assertSame([1, 2, 3, 4], array_column($rows, 'no'));
    }
}
