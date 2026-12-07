<?php

namespace App\Services\Atlas\Usage;

use App\Models\User;
use App\Services\Atlas\AtlasModuleResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Counts one request into the per-hour usage buffer, keyed by module / user / role.
 * Staff users are attributed by id; students, parents and non-User principals share user id 0.
 * Never throws — monitoring must not break the app.
 */
class AtlasUsageRecorder
{
    public function __construct(
        private readonly UsageBuffer $buffer,
        private readonly AtlasModuleResolver $resolver,
    ) {}

    public function record(Request $request, Response $response, int $durationMs, int $queryMs): void
    {
        try {
            $routeName = $request->route()?->getName();
            $user = $request->user();
            if (! $routeName || ! $user || $this->isExcluded($routeName)) {
                return;
            }

            $module = $this->resolver->resolve($routeName);
            if (! $module) {
                return;
            }

            $isStaff = $user instanceof User && $user->isEmployeeAccount();
            $uid = $isStaff ? (int) $user->id : 0;
            $role = $this->roleLabel($user);
            $prefix = $module['key'].'|'.$uid.'|'.$role;
            $hour = now()->format('Y-m-d-H');

            $this->buffer->increment($hour, $prefix.'|req', 1);
            if ($response->getStatusCode() >= 500) {
                $this->buffer->increment($hour, $prefix.'|err', 1);
            }
            $this->buffer->increment($hour, $prefix.'|ms', max(0, $durationMs));
            $this->buffer->increment($hour, $prefix.'|dbms', max(0, $queryMs));
        } catch (Throwable) {
            // Never let monitoring break the app
        }
    }

    private function isExcluded(string $routeName): bool
    {
        return Str::is((array) config('atlas-modules.usage_excluded_routes', []), $routeName);
    }

    private function roleLabel(object $user): string
    {
        if (! $user instanceof User) {
            return 'Student';
        }
        $name = (string) ($user->roles->first()?->name ?? 'None');

        return str_replace('|', '/', $name);
    }
}
