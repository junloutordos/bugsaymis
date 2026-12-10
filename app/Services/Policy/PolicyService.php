<?php

namespace App\Services\Policy;

use App\Models\Policy\PolicyAcceptance;
use App\Models\Policy\PolicyConsent;
use App\Models\Policy\PolicyVersion;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Which documents a person still owes, by when, and the record of what they answered. */
class PolicyService
{
    private const CACHE_KEY = 'policies.published';

    public function __construct(private PolicyContent $content) {}

    /**
     * Per published document: the latest version, the version people must have accepted at least
     * ("since"), and the two deadlines (first time asked, and the latest re-acceptance).
     */
    public function published(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, function () {
            return PolicyVersion::query()
                ->live()
                ->orderBy('version')
                ->get(['id', 'document_key', 'version', 'requires_reacceptance', 'required_from'])
                ->groupBy('document_key')
                ->map(function (Collection $versions) {
                    $baseline = $versions->where('requires_reacceptance', true)->last() ?? $versions->first();

                    return [
                        'latest_id' => $versions->last()->id,
                        'since' => $baseline->version,
                        'first_required_from' => $versions->first()->required_from?->toDateString(),
                        'required_from' => $baseline->required_from?->toDateString(),
                    ];
                })
                ->all();
        });
    }

    public function forgetPublished(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public function latest(string $documentKey): ?PolicyVersion
    {
        $meta = $this->published()[$documentKey] ?? null;

        return $meta ? PolicyVersion::find($meta['latest_id']) : null;
    }

    /** Changes whenever anything is published, so a remembered "nothing pending" expires by itself. */
    public function stamp(): string
    {
        return collect($this->published())->pluck('latest_id')->sort()->implode('.');
    }

    /** @return list<string> document keys this person has to read or agree to, published ones only */
    public function documentsFor(PolicySubject $subject): array
    {
        $published = $this->published();

        if (! $published) {
            return [];
        }

        $notice = $subject->isMinor() && isset($published['student_notice']) ? 'student_notice' : 'privacy_notice';

        return array_values(array_filter([$notice, 'terms_of_use'], fn ($key) => isset($published[$key])));
    }

    /** @return array<string, array{version_id:int, required_from:?string}> */
    public function pending(PolicySubject $subject): array
    {
        $documents = $this->documentsFor($subject);

        if (! $documents) {
            return [];
        }

        $accepted = DB::table('policy_acceptances as a')
            ->join('policy_versions as v', 'v.id', '=', 'a.policy_version_id')
            ->where('a.subject_type', $subject->type)
            ->where('a.subject_key', $subject->key)
            ->groupBy('v.document_key')
            ->selectRaw('v.document_key, MAX(v.version) as version')
            ->pluck('version', 'document_key');

        $pending = [];
        foreach ($documents as $key) {
            $meta = $this->published()[$key];
            $mine = $accepted[$key] ?? null;

            if ($mine !== null && $mine >= $meta['since']) {
                continue;
            }

            $pending[$key] = [
                'version_id' => $meta['latest_id'],
                // Someone who never agreed gets no new grace period from a later version.
                'required_from' => $mine === null ? $meta['first_required_from'] : $meta['required_from'],
            ];
        }

        return $pending;
    }

    public function isMandatory(array $pending): bool
    {
        $today = Carbon::now('Asia/Manila')->toDateString();

        return collect($pending)->contains(fn ($p) => $p['required_from'] === null || $p['required_from'] <= $today);
    }

    /** Earliest date among the pending documents, for the "needed by" line. */
    public function deadline(array $pending): ?string
    {
        return collect($pending)->pluck('required_from')->filter()->sort()->first();
    }

    public function snooze(PolicySubject $subject): void
    {
        Cache::put($this->snoozeKey($subject), $this->stamp(), now()->addHours(config('policies.snooze_hours')));
    }

    public function isSnoozed(PolicySubject $subject): bool
    {
        return Cache::get($this->snoozeKey($subject)) === $this->stamp();
    }

    private function snoozeKey(PolicySubject $subject): string
    {
        return 'policies.snooze.'.$subject->id();
    }

    /** @param list<int> $versionIds */
    public function accept(PolicySubject $subject, array $versionIds, ?string $ip, ?string $userAgent): void
    {
        foreach ($versionIds as $versionId) {
            PolicyAcceptance::firstOrCreate(
                ['policy_version_id' => $versionId, 'subject_type' => $subject->type, 'subject_key' => $subject->key],
                ['accepted_at' => now(), 'ip_address' => $ip, 'user_agent' => mb_substr((string) $userAgent, 0, 255)],
            );
        }
    }

    /** The optional choices this person may answer; none for minors or while unpublished. */
    public function choicesFor(PolicySubject $subject): array
    {
        $version = $this->latest('optional_consents');

        if (! $version || $subject->isMinor()) {
            return ['version_id' => null, 'intro' => '', 'items' => []];
        }

        $current = $this->currentConsents($subject);

        $items = collect($this->content->choices($version->body))
            ->filter(fn ($c) => $c['audience'] === null || $c['audience'] === $subject->type)
            ->map(fn ($c) => ['purpose' => $c['purpose'], 'html' => $c['html'], 'granted' => $current[$c['purpose']] ?? false])
            ->values()
            ->all();

        return [
            'version_id' => $version->id,
            'intro' => $this->content->html($this->content->withoutChoices($version->body)),
            'items' => $items,
        ];
    }

    /** @return array<string, bool> latest answer per purpose */
    public function currentConsents(PolicySubject $subject): array
    {
        return PolicyConsent::query()
            ->where('subject_type', $subject->type)
            ->where('subject_key', $subject->key)
            ->orderBy('id')
            ->pluck('granted', 'purpose')
            ->map(fn ($granted) => (bool) $granted)
            ->all();
    }

    /**
     * Records only answers that differ from the current one. An untouched box that was never answered
     * is recorded as "no", so the file shows the person was asked.
     */
    public function saveChoices(PolicySubject $subject, array $answers, ?string $ip): void
    {
        $offered = $this->choicesFor($subject);
        $current = $this->currentConsents($subject);

        foreach ($offered['items'] as $item) {
            $purpose = $item['purpose'];
            $granted = filter_var($answers[$purpose] ?? false, FILTER_VALIDATE_BOOLEAN);

            if (array_key_exists($purpose, $current) && $current[$purpose] === $granted) {
                continue;
            }

            PolicyConsent::create([
                'policy_version_id' => $offered['version_id'],
                'subject_type' => $subject->type,
                'subject_key' => $subject->key,
                'purpose' => $purpose,
                'granted' => $granted,
                'ip_address' => $ip,
                'decided_at' => now(),
            ]);
        }
    }
}
