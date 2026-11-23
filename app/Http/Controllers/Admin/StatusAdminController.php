<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Status\Component;
use App\Models\Status\Incident;
use App\Models\Status\IncidentUpdate;
use App\Models\Status\Maintenance;
use App\Services\AuditLogger;
use App\Services\Status\StatusPublisher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class StatusAdminController extends Controller
{
    private const IMPACTS = ['minor', 'major', 'critical'];

    public function index(Request $request): Response
    {
        $incidents = Incident::with(['components:id,slug,name', 'updates'])
            ->where(fn ($q) => $q->whereNull('resolved_at')->orWhere('started_at', '>=', now()->subDays(30)))
            ->orderByDesc('started_at')->get();

        $maintenances = Maintenance::with('components:id,slug,name')
            ->where('ends_at', '>=', now()->subDay())->orderBy('starts_at')->get()
            ->map(fn (Maintenance $m) => $m->toArray() + ['state' => $m->state()]);

        return Inertia::render('Admin/Status/Index', [
            'incidents' => $incidents,
            'maintenances' => $maintenances,
            'components' => Component::where('active', true)->orderBy('sort_order')->get(['id', 'slug', 'name', 'group']),
            'publicUrl' => config('services.status.public_url'),
            'canManage' => $request->user()->isSuperAdmin() || $request->user()->hasPermission('status.manage'),
        ]);
    }

    public function storeIncident(Request $request, StatusPublisher $publisher): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'impact' => ['required', Rule::in(self::IMPACTS)],
            'status' => ['required', Rule::in(['investigating', 'identified', 'monitoring'])],
            'body' => ['required', 'string', 'max:2000'],
            'component_ids' => ['array'],
            'component_ids.*' => ['integer', 'exists:status_components,id'],
        ]);

        $incident = DB::transaction(function () use ($data, $request) {
            $incident = Incident::create([
                'title' => $data['title'], 'impact' => $data['impact'], 'status' => $data['status'],
                'auto' => false, 'started_at' => now(), 'created_by' => $request->user()->id,
            ]);
            IncidentUpdate::create(['incident_id' => $incident->id, 'status' => $data['status'], 'body' => $data['body'], 'created_by' => $request->user()->id, 'created_at' => now()]);
            $incident->components()->sync($data['component_ids'] ?? []);

            return $incident;
        });

        $this->audit('status.incident_opened', $incident, ['title' => $incident->title, 'impact' => $incident->impact]);
        $publisher->publish();

        return back()->with('success', 'Incident posted.');
    }

    public function updateIncident(Request $request, Incident $incident, StatusPublisher $publisher): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'impact' => ['required', Rule::in(self::IMPACTS)],
            'component_ids' => ['array'],
            'component_ids.*' => ['integer', 'exists:status_components,id'],
        ]);

        $incident->update(['title' => $data['title'], 'impact' => $data['impact']]);
        $incident->components()->sync($data['component_ids'] ?? []);

        $this->audit('status.incident_updated', $incident, ['title' => $incident->title, 'impact' => $incident->impact]);
        $publisher->publish();

        return back()->with('success', 'Incident updated.');
    }

    public function storeIncidentUpdate(Request $request, Incident $incident, StatusPublisher $publisher): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['investigating', 'identified', 'monitoring', 'resolved'])],
            'body' => ['required', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($data, $incident, $request) {
            IncidentUpdate::create(['incident_id' => $incident->id, 'status' => $data['status'], 'body' => $data['body'], 'created_by' => $request->user()->id, 'created_at' => now()]);
            $incident->update([
                'status' => $data['status'],
                // Keep the first resolution time when another "resolved" note is added later.
                'resolved_at' => $data['status'] === 'resolved' ? ($incident->resolved_at ?? now()) : null,
            ]);
        });

        $this->audit($data['status'] === 'resolved' ? 'status.incident_resolved' : 'status.incident_updated', $incident, ['status' => $data['status']]);
        $publisher->publish();

        return back()->with('success', $data['status'] === 'resolved' ? 'Incident resolved.' : 'Update posted.');
    }

    public function storeMaintenance(Request $request, StatusPublisher $publisher): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'body' => ['nullable', 'string', 'max:2000'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'component_ids' => ['array'],
            'component_ids.*' => ['integer', 'exists:status_components,id'],
        ]);

        $maintenance = Maintenance::create([
            'title' => $data['title'], 'body' => $data['body'] ?? null,
            'starts_at' => $data['starts_at'], 'ends_at' => $data['ends_at'], 'created_by' => $request->user()->id,
        ]);
        $maintenance->components()->sync($data['component_ids'] ?? []);

        $this->audit('status.maintenance_scheduled', $maintenance, ['title' => $maintenance->title, 'starts_at' => (string) $maintenance->starts_at]);
        $publisher->publish();

        return back()->with('success', 'Maintenance scheduled.');
    }

    public function destroyMaintenance(Maintenance $maintenance, StatusPublisher $publisher): RedirectResponse
    {
        $this->audit('status.maintenance_cancelled', $maintenance, ['title' => $maintenance->title]);
        $maintenance->delete();
        $publisher->publish();

        return back()->with('success', 'Maintenance cancelled.');
    }

    private function audit(string $action, $model, array $new): void
    {
        AuditLogger::log(['action' => $action, 'auditable_type' => get_class($model), 'auditable_id' => $model->id, 'new_values' => $new]);
    }
}
