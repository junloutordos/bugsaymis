<?php

namespace App\Http\Controllers\Payroll;

use App\Http\Controllers\Controller;
use App\Models\Payroll\PayrollSignatorySlot;
use App\Models\User;
use App\Services\Payroll\Workbench\PayrollSignatoryService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class PayrollSignatoryController extends Controller
{
    public function __construct(private PayrollSignatoryService $signatories)
    {
    }

    public function index()
    {
        $slots = PayrollSignatorySlot::with('actingUser:id,name')->orderBy('sign_order')->orderBy('id')->get()->map(function ($s) {
            $holder = $this->signatories->holder($s, now());

            return [
                'id' => $s->id, 'code' => $s->code, 'box' => $s->box, 'label' => $s->label, 'designation' => $s->designation,
                'resolver' => $s->resolver, 'resolver_value' => $s->resolver_value, 'is_active' => $s->is_active,
                'acting_user' => $s->actingUser ? ['id' => $s->actingUser->id, 'name' => $s->actingUser->name] : null,
                'acting_from' => $s->acting_from?->toDateString(), 'acting_to' => $s->acting_to?->toDateString(),
                'holder' => $holder ? ['id' => $holder->id, 'name' => $holder->name, 'position' => $holder->position] : null,
            ];
        });

        return Inertia::render('Payroll/Signatories/Index', ['slots' => $slots, 'resolvers' => PayrollSignatorySlot::RESOLVERS]);
    }

    public function lookup(Request $request)
    {
        $q = trim((string) $request->input('q', ''));

        return response()->json(User::where('status', '<>', 'inactive')->when($q !== '', fn ($w) => $w->where('name', 'like', "%{$q}%"))->orderBy('name')->limit(15)->get(['id', 'name', 'position']));
    }

    public function update(Request $request, PayrollSignatorySlot $slot)
    {
        $data = $request->validate([
            'label' => 'sometimes|required|string|max:255', 'designation' => 'nullable|string|max:255',
            'resolver' => ['sometimes', Rule::in(PayrollSignatorySlot::RESOLVERS)], 'resolver_value' => 'sometimes|required|string|max:255',
            'acting_user_id' => 'nullable|integer|exists:users,id', 'acting_from' => 'nullable|date', 'acting_to' => 'nullable|date|after_or_equal:acting_from',
            'is_active' => 'sometimes|boolean',
        ]);

        $this->signatories->update($slot, $data, $request->user()->id);

        return back()->with('success', 'Signatory slot saved.');
    }
}
