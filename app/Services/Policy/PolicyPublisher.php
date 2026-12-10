<?php

namespace App\Services\Policy;

use App\Models\Policy\PolicyDocument;
use App\Models\Policy\PolicyVersion;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PolicyPublisher
{
    public function __construct(private PolicyContent $content, private PolicyService $policies) {}

    public function publish(PolicyDocument $document, User $by, bool $requiresReacceptance, ?string $requiredFrom): PolicyVersion
    {
        $body = trim($document->draft_body);
        $blanks = $this->content->blanks($body);

        if ($blanks) {
            throw ValidationException::withMessages([
                'publish' => 'Fill in the '.count($blanks).' highlighted blank(s) before publishing.',
            ]);
        }

        if ($document->key === 'optional_consents' && ! $this->content->choices($body)) {
            throw ValidationException::withMessages([
                'publish' => 'Add at least one choice, written as "- (name) text".',
            ]);
        }

        $version = DB::transaction(function () use ($document, $by, $body, $requiresReacceptance, $requiredFrom) {
            $all = PolicyVersion::where('document_key', $document->key)->lockForUpdate()->orderByDesc('version')->get();
            // What is in effect now; after a withdrawal there is none, so it starts again.
            $previous = $all->whereNull('withdrawn_at')->first();

            if ($previous && trim($previous->body) === $body) {
                throw ValidationException::withMessages(['publish' => 'Nothing has changed since version '.$previous->version.'.']);
            }

            $asks = config("policies.documents.{$document->key}.action") !== 'choose';
            // The first version is always something people have not agreed to yet.
            $again = ! $previous || $requiresReacceptance;

            if ($asks && $again && ! $requiredFrom) {
                throw ValidationException::withMessages(['required_from' => 'Choose the date from which agreement is required.']);
            }

            return PolicyVersion::create([
                'document_key' => $document->key,
                'version' => ($all->first()->version ?? 0) + 1,
                'title' => $document->title,
                'body' => $body,
                'requires_reacceptance' => $again,
                'required_from' => $asks && $again ? $requiredFrom : null,
                'published_by' => $by->id,
                'published_at' => now(),
            ]);
        });

        $this->policies->forgetPublished();
        $this->record('policy.published', $by, $version, null, [
            'document' => $document->key, 'version' => $version->version, 'required_from' => $version->required_from?->toDateString(),
        ]);

        return $version;
    }

    /**
     * Moves the date from which a response is required, for everyone who still has to answer.
     * Only the date changes: the published wording and what people already accepted stay as they are.
     */
    public function reschedule(PolicyDocument $document, User $by, string $requiredFrom): void
    {
        $live = $this->live($document);

        if (config("policies.documents.{$document->key}.action") === 'choose' || $live->isEmpty()) {
            throw ValidationException::withMessages(['required_from' => 'This document has no required date to change.']);
        }

        // The two dates that count: the first time anyone was asked, and the latest "accept again".
        $dated = collect([$live->first(), $live->where('requires_reacceptance', true)->last()])->filter()->unique('id');
        $old = $dated->mapWithKeys(fn ($v) => [$v->version => $v->required_from?->toDateString()])->all();

        DB::transaction(fn () => $dated->each->update(['required_from' => $requiredFrom]));

        $this->policies->forgetPublished();
        $this->record('policy.rescheduled', $by, $live->last(), ['required_from_by_version' => $old], [
            'document' => $document->key, 'required_from' => $requiredFrom,
        ]);
    }

    /** Stops asking for and showing a document. Its versions and everyone's responses are kept. */
    public function withdraw(PolicyDocument $document, User $by): void
    {
        $live = $this->live($document);

        if ($live->isEmpty()) {
            throw ValidationException::withMessages(['withdraw' => 'This document is not published.']);
        }

        PolicyVersion::whereIn('id', $live->pluck('id'))->update(['withdrawn_at' => now(), 'withdrawn_by' => $by->id]);

        $this->policies->forgetPublished();
        $this->record('policy.withdrawn', $by, $live->last(), null, [
            'document' => $document->key, 'versions' => $live->pluck('version')->all(),
        ]);
    }

    /** @return Collection<int, PolicyVersion> oldest first */
    private function live(PolicyDocument $document): Collection
    {
        return PolicyVersion::live()->where('document_key', $document->key)->orderBy('version')->get();
    }

    private function record(string $action, User $by, PolicyVersion $version, ?array $old, array $new): void
    {
        AuditLogger::log([
            'user_id' => $by->id,
            'action' => $action,
            'auditable_type' => PolicyVersion::class,
            'auditable_id' => $version->id,
            'old_values' => $old,
            'new_values' => $new,
        ]);
    }
}
