<?php

namespace App\Http\Controllers\CID;

use App\Http\Controllers\Controller;
use App\Models\TeacherEvaluation\Form;
use App\Models\TeacherEvaluation\Period;
use App\Services\AuditLogger;
use App\Services\TeacherEvaluation\FormService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TeacherEvaluationFormController extends Controller
{
    public function __construct(private FormService $forms) {}

    public function index()
    {
        $used = Period::pluck('form_id')->unique()->all();

        return Inertia::render('CID/TeacherEvaluation/Forms/Index', [
            'forms' => Form::withCount('sections')->orderByDesc('id')->get()->map(fn ($f) => [
                'id' => $f->id, 'code' => $f->code, 'version' => $f->version, 'status' => $f->status,
                'revision_date' => $f->revision_date?->toDateString(), 'in_use' => in_array($f->id, $used, true),
            ]),
        ]);
    }

    public function show(Form $form)
    {
        return Inertia::render('CID/TeacherEvaluation/Forms/Show', [
            'form' => ['id' => $form->id, 'code' => $form->code, 'version' => $form->version, 'status' => $form->status],
            'sections' => $form->sections()->with('items')->get()->map(fn ($s) => [
                'id' => $s->id, 'number' => $s->number, 'title' => $s->title, 'weight' => $s->weight,
                'items' => $s->items->map(fn ($i) => ['id' => $i->id, 'number' => $i->number, 'text' => $i->text])->values(),
            ])->values(),
        ]);
    }

    public function clone(Request $request, Form $form): JsonResponse
    {
        $version = $request->validate(['version' => 'required|string|max:40'])['version'];

        return $this->run('clone', $form, fn () => ['id' => $this->forms->cloneAsDraft($form, $version)->id]);
    }

    public function section(Request $request, Form $form, int $section): JsonResponse
    {
        $title = $request->validate(['title' => 'required|string|max:200'])['title'];

        return $this->run('section', $form, fn () => $this->forms->updateSection($form, $section, $title));
    }

    public function updateItem(Request $request, Form $form, int $item): JsonResponse
    {
        $text = $request->validate(['text' => 'required|string|max:500'])['text'];

        return $this->run('item_update', $form, fn () => $this->forms->updateItem($form, $item, $text));
    }

    public function addItem(Request $request, Form $form, int $section): JsonResponse
    {
        $text = $request->validate(['text' => 'required|string|max:500'])['text'];

        return $this->run('item_add', $form, fn () => $this->forms->addItem($form, $section, $text));
    }

    public function removeItem(Form $form, int $item): JsonResponse
    {
        return $this->run('item_remove', $form, fn () => $this->forms->removeItem($form, $item));
    }

    public function publish(Form $form): JsonResponse
    {
        return $this->run('publish', $form, fn () => $this->forms->publish($form));
    }

    private function run(string $action, Form $form, callable $fn): JsonResponse
    {
        try {
            $out = $fn();
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        AuditLogger::log(['action' => "teacher_eval.form.{$action}", 'auditable_type' => Form::class, 'auditable_id' => $form->id]);

        return response()->json(['ok' => true] + (is_array($out) ? $out : []));
    }
}
