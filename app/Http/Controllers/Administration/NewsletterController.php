<?php

namespace App\Http\Controllers\Administration;

use App\Http\Controllers\Controller;
use App\Mail\DigestMail;
use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestEdition;
use App\Models\Digest\DigestType;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Digest\BlockRegistry;
use App\Services\Digest\DigestComposer;
use App\Services\Digest\DigestDispatcher;
use App\Services\Digest\DigestPeriod;
use App\Services\Digest\DigestUnsubscribeLinks;
use App\Services\Digest\PeriodResolver;
use App\Services\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Newsletter Studio: configure Atlas Digests, preview them, send tests, and review what went out. */
class NewsletterController extends Controller
{
    private const ORDER = ['daily', 'weekly', 'monthly', 'quarterly', 'annual'];

    public function __construct(private PeriodResolver $periods) {}

    public function index(): Response
    {
        $user = Auth::user();
        $now = CarbonImmutable::now(PeriodResolver::TZ);

        $types = DigestType::all()
            ->sortBy(fn ($t) => array_search($t->key, self::ORDER, true))
            ->map(fn (DigestType $t) => [
                'id' => $t->id, 'key' => $t->key, 'name' => $t->name, 'cadence' => $t->cadence,
                'blocks' => $t->blocks, 'audience_roles' => $t->audience_roles ?? [],
                'rollout_mode' => $t->rollout_mode, 'enabled' => $t->enabled, 'default_on' => $t->default_on,
                'next_send_at' => $this->periods->nextSendAt($t->key, $now)?->toIso8601String(),
                'upcoming' => $this->upcomingFor($t),
            ])->values();

        return Inertia::render('Administration/Newsletter/Index', [
            'types' => $types,
            'blockCatalog' => collect(BlockRegistry::all())->map(fn ($b) => ['key' => $b->key(), 'label' => $b->label()])->values(),
            'editions' => DigestEdition::with('type:id,name')->orderByDesc('period_start')->orderByDesc('id')->limit(20)->get()
                ->map(fn ($e) => $this->editionSummary($e))->values(),
            'roles' => Role::orderBy('name')->pluck('name'),
            'employees' => User::employees()->where('status', '<>', 'inactive')->orderBy('name')->get(['id', 'name']),
            'paused' => (bool) app(SystemSettings::class)->get('digests.paused'),
            'ownerEmail' => config('digests.owner_email'),
            'canManage' => $user->isSuperAdmin() || $user->hasPermission('newsletter.manage'),
        ]);
    }

    public function updateType(Request $request, DigestType $type): JsonResponse
    {
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'rollout_mode' => ['required', Rule::in(['owner_only', 'everyone'])],
            'default_on' => 'sometimes|boolean',
            'blocks' => 'required|array|min:1',
            'blocks.*' => ['required', 'string', Rule::in(array_keys(config('digests.blocks')))],
            'audience_roles' => 'nullable|array',
            'audience_roles.*' => ['string', Rule::exists('roles', 'name')],
        ]);

        $old = $type->only(['enabled', 'rollout_mode', 'default_on', 'blocks', 'audience_roles']);
        $type->update([
            'enabled' => $data['enabled'],
            'rollout_mode' => $data['rollout_mode'],
            // Absent from a client that predates the toggle: leave the stored value alone.
            'default_on' => $data['default_on'] ?? $type->default_on,
            'blocks' => array_values(array_unique($data['blocks'])),
            'audience_roles' => $data['audience_roles'] ?: null,
        ]);

        AuditLogger::log([
            'user_id' => $request->user()->id, 'action' => 'digest.type_updated',
            'auditable_type' => DigestType::class, 'auditable_id' => $type->id,
            'old_values' => $old, 'new_values' => $type->only(['enabled', 'rollout_mode', 'default_on', 'blocks', 'audience_roles']),
        ]);

        return response()->json(['ok' => true]);
    }

    /** "View as": exactly what the person would receive, without minting real links for them. */
    public function preview(Request $request, DigestType $type, DigestComposer $composer): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer', Rule::exists('users', 'id')]]);
        $person = User::findOrFail($data['user_id']);

        AuditLogger::log([
            'user_id' => $request->user()->id, 'action' => 'digest.preview_as',
            'auditable_type' => DigestType::class, 'auditable_id' => $type->id,
            'new_values' => ['digest' => $type->key, 'viewed_as_user_id' => $person->id],
        ]);

        $content = $composer->compose($this->previewEdition($type), $person);
        if ($content === null) {
            return response()->json(['empty' => true, 'html' => null, 'subject' => null]);
        }

        return response()->json([
            'empty' => false,
            'subject' => $content['subject'],
            'html' => (new DigestMail($person, new DigestDelivery(), $content, '#', '#'))->render(),
        ]);
    }

    /** Sends the admin their own copy, never anyone else's. */
    public function test(Request $request, DigestType $type, DigestComposer $composer, DigestUnsubscribeLinks $links): JsonResponse
    {
        $admin = $request->user();
        $content = $composer->compose($this->previewEdition($type), $admin);
        if ($content === null) {
            return response()->json(['message' => 'There is nothing in this digest for you right now, so there is nothing to send. Try the preview with another person.'], 422);
        }
        $content['subject'] = '[Test] '.$content['subject'];

        Mail::to($admin->email)->send(new DigestMail($admin, new DigestDelivery(), $content, $links->unsubscribeUrl($admin, $type), url('/dashboard')));

        AuditLogger::log([
            'user_id' => $admin->id, 'action' => 'digest.test_sent',
            'auditable_type' => DigestType::class, 'auditable_id' => $type->id,
            'new_values' => ['digest' => $type->key],
        ]);

        return response()->json(['sent_to' => $admin->email]);
    }

    /** Creates (or returns) the draft for the next send, so an editor's note can be written before it goes out. */
    public function upcoming(DigestType $type): JsonResponse
    {
        $now = CarbonImmutable::now(PeriodResolver::TZ);
        $sendAt = $this->periods->nextSendAt($type->key, $now);
        $period = $sendAt ? $this->periods->closedPeriod($type->key, $sendAt) : null;
        if (! $period) {
            return response()->json(['message' => 'There is no upcoming send for this digest yet (a school year may need to be set up).'], 422);
        }

        $edition = DigestEdition::firstOrCreate(
            ['digest_type_id' => $type->id, 'period_start' => $period->start->toDateString()],
            ['period_end' => $period->end->toDateString(), 'label' => $period->label, 'status' => 'draft'],
        );

        return response()->json(['edition' => $this->editionSummary($edition->load('type:id,name'))]);
    }

    public function showEdition(DigestEdition $edition): Response
    {
        $user = Auth::user();
        $edition->load('type:id,name');

        return Inertia::render('Administration/Newsletter/Edition', [
            'edition' => $this->editionSummary($edition) + ['editors_note' => $edition->editors_note],
            'deliveries' => $edition->deliveries()->with('user:id,name,email')->get()->sortBy(fn ($d) => $d->user?->name)->values()
                ->map(fn ($d) => [
                    'id' => $d->id, 'name' => $d->user?->name, 'email' => $d->user?->email, 'status' => $d->status,
                    'skip_reason' => $d->skip_reason, 'error' => $d->error, 'sent_at' => $d->sent_at?->toIso8601String(),
                ]),
            'editable' => $this->isEditable($edition),
            'canManage' => $user->isSuperAdmin() || $user->hasPermission('newsletter.manage'),
        ]);
    }

    public function updateEdition(Request $request, DigestEdition $edition): JsonResponse
    {
        if (! $this->isEditable($edition)) {
            return response()->json(['message' => 'This edition has already gone out, so its note can no longer be changed.'], 422);
        }

        $data = $request->validate(['editors_note' => 'nullable|string|max:1000']);
        $edition->update(['editors_note' => ($data['editors_note'] ?? '') === '' ? null : $data['editors_note']]);

        return response()->json(['ok' => true]);
    }

    public function resendFailed(Request $request, DigestEdition $edition, DigestDispatcher $dispatcher): RedirectResponse
    {
        $count = $dispatcher->requeueFailed($edition);

        AuditLogger::log([
            'user_id' => $request->user()->id, 'action' => 'digest.resend_failed',
            'auditable_type' => DigestEdition::class, 'auditable_id' => $edition->id,
            'new_values' => ['requeued' => $count],
        ]);

        return back()->with('success', $count ? "{$count} failed email(s) queued again." : 'There were no failed emails to re-send.');
    }

    public function pause(Request $request): JsonResponse
    {
        $data = $request->validate(['paused' => 'required|boolean']);
        app(SystemSettings::class)->set('digests.paused', (bool) $data['paused'], $request->user());

        return response()->json(['paused' => (bool) $data['paused']]);
    }

    private function isEditable(DigestEdition $edition): bool
    {
        return $edition->dispatched_at === null && in_array($edition->status, ['draft', 'scheduled'], true);
    }

    /** The next edition that has not gone out yet, if a draft already exists for it. */
    private function upcomingFor(DigestType $type): ?array
    {
        $edition = $type->editions()->whereNull('dispatched_at')->orderBy('period_start')->first();

        return $edition ? $this->editionSummary($edition->setRelation('type', $type)) + ['editors_note' => $edition->editors_note] : null;
    }

    /** What a preview or test would use: the period the type would report on next, or the last seven days as a fallback. */
    private function previewEdition(DigestType $type): DigestEdition
    {
        $now = CarbonImmutable::now(PeriodResolver::TZ);
        $sendAt = $this->periods->nextSendAt($type->key, $now);
        $period = ($sendAt ? $this->periods->closedPeriod($type->key, $sendAt) : null)
            ?? new DigestPeriod($now->subDays(7)->startOfDay(), $now->subDay()->startOfDay(), $now->subDays(7)->format('j M').' – '.$now->subDay()->format('j M Y'));

        $edition = new DigestEdition([
            'period_start' => $period->start->toDateString(), 'period_end' => $period->end->toDateString(),
            'label' => $period->label,
        ]);
        $edition->setRelation('type', $type);

        return $edition;
    }

    private function editionSummary(DigestEdition $e): array
    {
        return [
            'id' => $e->id, 'type_name' => $e->type?->name, 'label' => $e->label, 'status' => $e->status,
            'period_start' => $e->period_start->toDateString(), 'period_end' => $e->period_end->toDateString(),
            'sent_count' => $e->sent_count, 'failed_count' => $e->failed_count, 'skipped_count' => $e->skipped_count,
            'dispatched_at' => $e->dispatched_at?->toIso8601String(),
        ];
    }
}
