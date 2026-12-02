<?php

namespace App\Services\Signature;

use App\Models\DigitalSignature;
use App\Models\SignatureEvent;
use App\Models\Student;
use App\Models\User;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Support\Str;

/**
 * Records signing acts from the one place every signature passes through. Scoped to a request or job.
 * A failure here is reported and swallowed: logging never blocks or undoes a signature.
 */
class SignatureEventRecorder
{
    /** @var array<int, array{method: string, signed: bool}> users who passed the PIN or passkey check */
    private array $pending = [];

    public function authorised(User $user, string $method): void
    {
        $this->safely(function () use ($user, $method) {
            // Testing or changing the PIN on the profile page signs nothing.
            if (str_starts_with((string) $this->routeName(), 'profile.signature') || $this->viewingAsSomeone()) {
                return;
            }
            $this->pending[$user->id] ??= ['method' => $method, 'signed' => false];
        });
    }

    public function signed(DigitalSignature $sig): void
    {
        $this->safely(function () use ($sig) {
            if ($sig->signer_type === Student::class || $this->viewingAsSomeone()) {
                return;
            }
            $method = $this->pending[$sig->signer_id]['method'] ?? null;
            if ($method !== null) {
                $this->pending[$sig->signer_id]['signed'] = true;
            }

            // Signed by the system, or while someone else was the one at the keyboard: their device and
            // address must not appear as the signer's.
            $automatic = ! empty($sig->metadata['auto_approved'])
                || ($method === null && (int) auth()->id() !== (int) $sig->signer_id);

            $context = $automatic ? ['route_name' => null, 'ip_address' => null, 'user_agent' => null] : $this->context();

            $this->write($context + [
                'user_id' => $sig->signer_id,
                'digital_signature_id' => $sig->id,
                'signable_type' => $sig->signable_type,
                'signable_id' => $sig->signable_id,
                'document_title' => Str::limit((string) $sig->document_title, 250, ''),
                'module' => self::moduleFor($sig->signable_type, $this->routeName()),
                'method' => $automatic ? 'automatic' : ($method ?? 'none'),
                'occurred_at' => $sig->signed_at,
            ]);
        });
    }

    /** End of a request or job: a PIN-gated action that made no signature record still shows, once. */
    public function flush(bool $succeeded = true): void
    {
        $pending = $this->pending;
        $this->pending = [];
        if (! $succeeded) {
            return;
        }

        foreach ($pending as $userId => $entry) {
            if (! $entry['signed']) {
                $this->safely(fn () => $this->write($this->context() + [
                    'user_id' => $userId,
                    'module' => self::moduleFor(null, $this->routeName()),
                    'method' => $entry['method'],
                    'occurred_at' => now(),
                ]));
            }
        }
    }

    public static function moduleFor(?string $signableType, ?string $routeName): string
    {
        if ($signableType) {
            return Str::limit(Str::headline(class_basename($signableType)), 80, '');
        }

        return $routeName ? Str::limit(Str::headline(Str::before($routeName, '.')), 80, '') : 'Other';
    }

    protected function write(array $row): void
    {
        SignatureEvent::create($row);
    }

    private function context(): array
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return [
            'route_name' => $this->routeName(),
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? Str::limit((string) $request->userAgent(), 500, '') : null,
        ];
    }

    private function routeName(): ?string
    {
        return request()?->route()?->getName();
    }

    private function viewingAsSomeone(): bool
    {
        return app(ImpersonationService::class)->isActive(request());
    }

    private function safely(\Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
