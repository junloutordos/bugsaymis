<?php

namespace App\Services\Signature;

use App\Models\SignatureEvent;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class SignatureActivityService
{
    /** @param array{q?: ?string, module?: ?string, method?: ?string, from?: ?string, to?: ?string} $filters */
    public function query(User $subject, array $filters): Builder
    {
        $manila = fn (string $d) => Carbon::parse($d, 'Asia/Manila');
        $tz = config('app.timezone');

        // Always scoped to the subject first: no filter can widen it to someone else's activity.
        return SignatureEvent::with('digitalSignature:id,verification_token,document_hash')
            ->where('user_id', $subject->id)
            ->when($filters['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('document_title', 'like', "%{$s}%")->orWhere('module', 'like', "%{$s}%")))
            ->when($filters['module'] ?? null, fn ($q, $m) => $q->where('module', $m))
            ->when($filters['method'] ?? null, fn ($q, $m) => $q->where('method', $m))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('occurred_at', '>=', $manila($d)->startOfDay()->setTimezone($tz)))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('occurred_at', '<=', $manila($d)->endOfDay()->setTimezone($tz)))
            ->orderByDesc('occurred_at')->orderByDesc('id');
    }

    public function row(SignatureEvent $e): array
    {
        $sig = $e->digitalSignature;

        return [
            'id' => $e->id,
            'occurred_at' => $e->occurred_at->toIso8601String(),
            'document_title' => $e->document_title,
            'module' => $e->module,
            'method' => $e->method,
            'device' => $this->device($e->user_agent),
            'ip_address' => $e->ip_address,
            'verify_url' => $sig ? route('document.verify', $sig->verification_token) : null,
            'document_hash' => $sig?->document_hash,
            'signed' => $sig !== null,
        ];
    }

    public function stats(User $subject): array
    {
        $base = SignatureEvent::where('user_id', $subject->id);
        $monthStart = now('Asia/Manila')->startOfMonth()->setTimezone(config('app.timezone'));
        $last = (clone $base)->max('occurred_at');

        return [
            'this_month' => (clone $base)->where('occurred_at', '>=', $monthStart)->count(),
            'documents' => (clone $base)->whereNotNull('signable_id')->distinct()->count(\Illuminate\Support\Facades\DB::raw("CONCAT(signable_type, ':', signable_id)")),
            'last_used_at' => $last ? Carbon::parse($last)->toIso8601String() : null,
            'locked' => $subject->signature_locked_at !== null,
        ];
    }

    public function modules(User $subject): array
    {
        return SignatureEvent::where('user_id', $subject->id)->distinct()->orderBy('module')->pluck('module')->all();
    }

    /** "Chrome · Windows" — enough to recognise your own device. */
    public function device(?string $agent): string
    {
        if (! $agent) {
            return '—';
        }
        $first = fn (array $map) => collect($map)->first(fn ($label, $needle) => str_contains($agent, $needle));
        $browser = $first(['Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'CriOS' => 'Chrome', 'Chrome' => 'Chrome', 'Safari' => 'Safari', 'Dart' => 'Mobile app', 'okhttp' => 'Mobile app']);
        $os = $first(['Windows' => 'Windows', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Mac OS X' => 'Mac', 'Linux' => 'Linux']);

        return implode(' · ', array_filter([$browser, $os])) ?: '—';
    }
}
