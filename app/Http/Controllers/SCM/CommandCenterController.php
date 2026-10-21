<?php

namespace App\Http\Controllers\SCM;

use App\Http\Controllers\Controller;
use App\Models\FacultyLoading\SchoolYear;
use App\Models\FacultyLoading\Section;
use App\Models\SCM\ScmPacket;
use App\Services\SCM\ScmAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CommandCenterController extends Controller
{
    public function index(Request $request, ScmAccess $access)
    {
        $user = $request->user();
        $schoolYears = SchoolYear::orderByDesc('start_date')->get(['id', 'name', 'is_current']);
        $sy = $request->filled('school_year_id')
            ? $schoolYears->firstWhere('id', $request->integer('school_year_id'))
            : ($schoolYears->firstWhere('is_current', true) ?? $schoolYears->first());
        abort_unless($sy, 404, 'No school year configured.');
        $quarter = min(4, max(1, $request->integer('quarter', 1)));

        $visible = $access->visibleSectionIds($user, $sy->id);
        $sections = Section::where('school_year_id', $sy->id)->where('is_active', true)->homeroom()
            ->when($visible !== null, fn ($q) => $q->whereIn('id', $visible))
            ->orderBy('levelid')->orderBy('sectionname')->get();
        $packets = ScmPacket::where('school_year_id', $sy->id)->where('quarter', $quarter)
            ->whereIn('section_id', $sections->pluck('id'))->get()->keyBy('section_id');

        $canCreateAny = $user->isSuperAdmin() || $user->hasPermission('scm.packet.check');

        return Inertia::render('SCM/CommandCenter', [
            'schoolYears' => $schoolYears,
            'schoolYear' => ['id' => $sy->id, 'name' => $sy->name],
            'quarter' => $quarter,
            'canSummary' => $visible === null,   // reviewers who see every section can open the campus-wide Summary Report
            'canManage' => $user->isSuperAdmin() || $user->hasPermission('scm.config.manage'),
            'sections' => $sections->map(fn ($s) => [
                'id' => $s->id, 'name' => $s->sectionname, 'level' => (int) $s->levelid,
                'packet' => ($p = $packets->get($s->id)) ? ['id' => $p->id, 'status' => $p->status, 'released' => $p->isReleased(), 'can_release' => $p->status === 'locked' && ! $p->isReleased() && $access->canRelease($user, $s->id, $sy->id)] : null,
                'can_generate' => $canCreateAny || $access->canEditSection($user, $s->id, $sy->id),
            ])->values(),
        ]);
    }
}
