<?php

namespace App\Http\Controllers;

use App\Mail\DigestMail;
use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestSubscription;
use App\Models\Digest\DigestType;
use App\Models\User;
use App\Services\Digest\DigestComposer;
use App\Services\Digest\DigestPreview;
use App\Services\Digest\PeriodResolver;
use App\Services\Notifications\NotificationPreferenceService as Prefs;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Profile → Notifications → "Email summaries": which digests this employee receives. */
class DigestPreferenceController extends Controller
{
    private const ORDER = ['daily', 'weekly', 'monthly', 'quarterly', 'annual'];

    private const DESCRIPTIONS = [
        'daily' => 'What needs your action, your events for today and the next two days, and new announcements.',
        'weekly' => 'What happened last week and what is coming this week.',
        'monthly' => 'A look back at last month, with what is coming next.',
        'quarterly' => 'The school-year quarter in review.',
        'annual' => 'The school year in review.',
    ];

    /** "See an example": this person's own next email, rendered but never sent or stored. */
    public function preview(Request $request, string $key, DigestComposer $composer, DigestPreview $preview): JsonResponse
    {
        $user = $request->user();
        abort_unless(Prefs::appliesTo($user), 403);
        $type = DigestType::where('enabled', true)->where('key', $key)->firstOrFail();

        $content = $composer->compose($preview->edition($type), $user);

        return response()->json($content === null
            ? ['empty' => true, 'subject' => null, 'html' => null]
            : ['empty' => false, 'subject' => $content['subject'], 'html' => (new DigestMail($user, new DigestDelivery(), $content, '#', '#'))->render()]);
    }

    public function show(Request $request): JsonResponse
    {
        abort_unless(Prefs::appliesTo($request->user()), 403);

        return response()->json(['digests' => $this->rows($request->user())]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(Prefs::appliesTo($user), 403);

        $data = $request->validate([
            'subscriptions' => 'required|array',
            'subscriptions.*.key' => ['required', 'string', Rule::exists('digest_types', 'key')],
            'subscriptions.*.enabled' => 'required|boolean',
        ]);

        foreach ($data['subscriptions'] as $row) {
            DigestSubscription::updateOrCreate(
                ['user_id' => $user->id, 'digest_type_id' => DigestType::where('key', $row['key'])->value('id')],
                ['enabled' => (bool) $row['enabled']],
            );
        }

        return response()->json(['digests' => $this->rows($user)]);
    }

    private function rows(User $user): array
    {
        $resolver = app(PeriodResolver::class);
        $now = CarbonImmutable::now(PeriodResolver::TZ);

        return DigestType::where('enabled', true)->get()
            ->sortBy(fn ($t) => array_search($t->key, self::ORDER, true))
            ->map(fn (DigestType $t) => [
                'key' => $t->key,
                'name' => $t->name,
                'description' => self::DESCRIPTIONS[$t->key] ?? '',
                'cadence' => $t->cadence,
                'subscribed' => $t->isSubscribed($user),
                'last_received_at' => DigestDelivery::where('user_id', $user->id)->where('status', 'sent')
                    ->whereHas('edition', fn ($q) => $q->where('digest_type_id', $t->id))
                    ->max('sent_at'),
                'next_send_at' => $resolver->nextSendAt($t->key, $now)?->toIso8601String(),
            ])->values()->all();
    }
}
