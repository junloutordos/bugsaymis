<?php

namespace App\Http\Controllers\Policy;

use App\Http\Controllers\Controller;
use App\Services\Policy\PolicyContent;
use App\Services\Policy\PolicyService;
use Inertia\Inertia;

/** The published documents as ordinary reading pages. */
class PolicyPageController extends Controller
{
    public function __construct(private PolicyService $policies, private PolicyContent $content) {}

    public function terms()
    {
        $policy = $this->read('terms_of_use');
        abort_unless($policy, 404);

        return Inertia::render('Policies/Public', ['policy' => $policy]);
    }

    /** The published notice, or the previous built-in page until one is published. */
    public function privacyPublic()
    {
        $policy = $this->read('privacy_notice');

        return $policy ? Inertia::render('Policies/Public', ['policy' => $policy]) : Inertia::render('Privacy/Public');
    }

    public function privacy()
    {
        return Inertia::render('Privacy/Index', ['policy' => $this->read('privacy_notice')]);
    }

    private function read(string $key): ?array
    {
        $version = $this->policies->latest($key);

        return $version ? [
            'title' => $version->title,
            'version' => $version->version,
            'published_at' => $version->published_at->toDateString(),
            'html' => $this->content->html($version->body),
        ] : null;
    }
}
