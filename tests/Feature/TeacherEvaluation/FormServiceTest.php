<?php

namespace Tests\Feature\TeacherEvaluation;

use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Item;
use App\Services\TeacherEvaluation\FormService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesReportViewers;
use Tests\Support\CreatesTeacherEvaluationFixtures;
use Tests\TestCase;

class FormServiceTest extends TestCase
{
    use RefreshDatabase, CreatesTeacherEvaluationFixtures, CreatesReportViewers;

    private function draft(): Form
    {
        return app(FormService::class)->cloneAsDraft($this->form(), 'Ver03 Rev0');
    }

    public function test_clone_copies_the_structure_as_an_unpublished_draft(): void
    {
        $draft = $this->draft();

        $this->assertSame('draft', $draft->status);
        $this->assertSame('PSHS-00-F-CID-17', $draft->code);
        $this->assertSame([3, 3, 5, 4, 4, 2], $draft->sections()->pluck('weight')->all());
        $this->assertSame(21, Item::whereIn('section_id', $draft->sections()->pluck('id'))->count());
        $this->assertNotEquals($this->form()->sections()->first()->id, $draft->sections()->first()->id);
    }

    public function test_clone_rejects_a_duplicate_version(): void
    {
        $this->expectException(\DomainException::class);
        app(FormService::class)->cloneAsDraft($this->form(), 'Ver02 Rev1');
    }

    public function test_published_forms_are_immutable(): void
    {
        $svc = app(FormService::class);
        $form = $this->form();
        $itemId = $form->sections()->first()->items()->first()->id;

        $this->expectException(\DomainException::class);
        $svc->updateItem($form, $itemId, 'Changed');
    }

    public function test_edit_texts_and_titles_on_a_draft(): void
    {
        $svc = app(FormService::class);
        $draft = $this->draft();
        $section = $draft->sections()->first();
        $item = $section->items()->first();

        $svc->updateItem($draft, $item->id, 'Presents learning goals clearly');
        $svc->updateSection($draft, $section->id, 'CLARITY');

        $this->assertSame('Presents learning goals clearly', $item->fresh()->text);
        $this->assertSame('CLARITY', $section->fresh()->title);
    }

    public function test_add_and_remove_items_recompute_weights_and_renumber(): void
    {
        $svc = app(FormService::class);
        $draft = $this->draft();
        $first = $draft->sections()->first();

        $svc->addItem($draft, $first->id, 'A brand new item');
        $this->assertSame(4, $first->fresh()->weight);
        $numbers = Item::whereIn('section_id', $draft->sections()->pluck('id'))->orderBy('sort_order')->pluck('number')->all();
        $this->assertSame(range(1, 22), $numbers);

        $svc->removeItem($draft, $first->items()->orderByDesc('sort_order')->first()->id);
        $this->assertSame(3, $first->fresh()->weight);
        $this->assertSame(range(1, 21), Item::whereIn('section_id', $draft->sections()->pluck('id'))->orderBy('sort_order')->pluck('number')->all());
    }

    public function test_a_section_cannot_lose_its_last_item(): void
    {
        $svc = app(FormService::class);
        $draft = $this->draft();
        $last = $draft->sections()->get()->last();
        $svc->removeItem($draft, $last->items()->first()->id);

        $this->expectException(\DomainException::class);
        $svc->removeItem($draft, $last->items()->first()->id);
    }

    public function test_an_item_from_another_form_cannot_be_edited_through_this_one(): void
    {
        $svc = app(FormService::class);
        $draft = $this->draft();
        $foreign = $this->form()->sections()->first()->items()->first();

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $svc->updateItem($draft, $foreign->id, 'Nope');
    }

    public function test_publish_locks_the_form_and_makes_it_selectable_for_periods(): void
    {
        $svc = app(FormService::class);
        $draft = $this->draft();

        $svc->publish($draft);

        $this->assertSame('published', $draft->fresh()->status);
        $this->assertNotNull($draft->fresh()->locked_at);
        $this->expectException(\DomainException::class);
        $svc->updateItem($draft->fresh(), $draft->sections()->first()->items()->first()->id, 'Too late');
    }

    public function test_endpoints_require_the_manage_permission(): void
    {
        $this->actingAs($this->viewerWith([]))->get(route('cid.teacher-evaluation-forms.index'))->assertForbidden();

        $cid = $this->viewerWith(['cid.teacher-eval.manage']);
        $this->actingAs($cid)->get(route('cid.teacher-evaluation-forms.index'))->assertOk();
        $this->actingAs($cid)->postJson(route('cid.teacher-evaluation-forms.clone', $this->form()), ['version' => 'Ver03 Rev0'])->assertOk();
        $this->assertTrue(Form::where('version', 'Ver03 Rev0')->exists());
    }
}
