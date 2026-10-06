<?php

namespace App\Services\TeacherEvaluation;

use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Item;
use App\Models\TeacherEvaluation\Section;
use Illuminate\Support\Facades\DB;

class FormService
{
    public function cloneAsDraft(Form $source, string $version): Form
    {
        $version = trim($version);
        if ($version === '' || Form::where('code', $source->code)->where('version', $version)->exists()) {
            throw new \DomainException('Choose a version name that does not exist yet.');
        }

        return DB::transaction(function () use ($source, $version) {
            $copy = Form::create(['code' => $source->code, 'version' => $version, 'revision_date' => now()->toDateString(), 'status' => 'draft']);
            foreach ($source->sections()->with('items')->get() as $section) {
                $newSection = Section::create([
                    'form_id' => $copy->id, 'number' => $section->number, 'title' => $section->title,
                    'weight' => $section->weight, 'sort_order' => $section->sort_order,
                ]);
                foreach ($section->items as $item) {
                    Item::create(['section_id' => $newSection->id, 'number' => $item->number, 'text' => $item->text, 'sort_order' => $item->sort_order]);
                }
            }

            return $copy;
        });
    }

    public function updateSection(Form $form, int $sectionId, string $title): void
    {
        $this->assertDraft($form);
        Section::where('form_id', $form->id)->findOrFail($sectionId)->update(['title' => $this->required($title)]);
    }

    public function updateItem(Form $form, int $itemId, string $text): void
    {
        $this->assertDraft($form);
        $this->itemOf($form, $itemId)->update(['text' => $this->required($text)]);
    }

    public function addItem(Form $form, int $sectionId, string $text): Item
    {
        $this->assertDraft($form);
        $section = Section::where('form_id', $form->id)->findOrFail($sectionId);

        return DB::transaction(function () use ($form, $section, $text) {
            $last = $section->items()->max('sort_order') ?? 0;
            // Park the new item just after the section's last one, then renumber the whole form.
            Item::where('section_id', '!=', $section->id)
                ->whereIn('section_id', Section::where('form_id', $form->id)->pluck('id'))
                ->where('sort_order', '>', $last)->increment('sort_order');
            $item = Item::create(['section_id' => $section->id, 'number' => 0, 'text' => $this->required($text), 'sort_order' => $last + 1]);
            $this->renumber($form);

            return $item->fresh();
        });
    }

    public function removeItem(Form $form, int $itemId): void
    {
        $this->assertDraft($form);
        $item = $this->itemOf($form, $itemId);
        if (Item::where('section_id', $item->section_id)->count() <= 1) {
            throw new \DomainException('A section needs at least one item.');
        }
        DB::transaction(function () use ($form, $item) {
            $item->delete();
            $this->renumber($form);
        });
    }

    public function publish(Form $form): Form
    {
        $this->assertDraft($form);
        foreach ($form->sections()->withCount('items')->get() as $section) {
            if ($section->items_count < 1) {
                throw new \DomainException("Section {$section->number} has no items.");
            }
        }
        $form->update(['status' => 'published', 'locked_at' => now()]);

        return $form;
    }

    /** Items numbered 1..n in form order; each section's weight equals its item count. */
    private function renumber(Form $form): void
    {
        $n = 0;
        foreach ($form->sections()->get() as $section) {
            $items = $section->items()->orderBy('sort_order')->orderBy('id')->get();
            foreach ($items as $item) {
                $item->update(['number' => ++$n, 'sort_order' => $n]);
            }
            $section->update(['weight' => $items->count()]);
        }
    }

    private function itemOf(Form $form, int $itemId): Item
    {
        return Item::whereIn('section_id', Section::where('form_id', $form->id)->pluck('id'))->findOrFail($itemId);
    }

    private function assertDraft(Form $form): void
    {
        if ($form->status !== 'draft') {
            throw new \DomainException('Published forms cannot be edited. Clone it to a new draft first.');
        }
    }

    private function required(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            throw new \DomainException('Text cannot be empty.');
        }

        return mb_substr($value, 0, 500);
    }
}
