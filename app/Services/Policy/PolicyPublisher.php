<?php

namespace App\Services\Policy;

use App\Models\Policy\PolicyDocument;
use App\Models\Policy\PolicyVersion;
use App\Models\User;
use App\Services\AuditLogger;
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
            $previous = PolicyVersion::where('document_key', $document->key)->lockForUpdate()->orderByDesc('version')->first();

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
                'version' => ($previous->version ?? 0) + 1,
                'title' => $document->title,
                'body' => $body,
                'requires_reacceptance' => $again,
                'required_from' => $asks && $again ? $requiredFrom : null,
                'published_by' => $by->id,
                'published_at' => now(),
            ]);
        });

        $this->policies->forgetPublished();
        AuditLogger::log([
            'user_id' => $by->id,
            'action' => 'policy.published',
            'auditable_type' => PolicyVersion::class,
            'auditable_id' => $version->id,
            'new_values' => ['document' => $document->key, 'version' => $version->version, 'required_from' => $version->required_from?->toDateString()],
        ]);

        return $version;
    }
}
