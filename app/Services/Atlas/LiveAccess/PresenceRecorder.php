<?php

namespace App\Services\Atlas\LiveAccess;

use App\Models\Student;
use App\Models\StudentAttendance\ParentContact;
use App\Models\User;
use App\Services\Atlas\AtlasModuleResolver;
use App\Services\Atlas\WatchTowerAccess;
use App\Services\Impersonation\ImpersonationService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes one live-access entry for the session behind a request. Stores no IP address,
 * no raw user agent and no name. Callers wrap it: monitoring must not break the app.
 */
class PresenceRecorder
{
    public function __construct(
        private readonly PresenceStore $store,
        private readonly DeviceParser $devices,
        private readonly PlaceResolver $places,
        private readonly AtlasModuleResolver $modules,
        private readonly ImpersonationService $impersonation,
    ) {}

    public function record(Request $request, Response $response): void
    {
        $routeName = $request->route()?->getName();
        if (! $routeName || ! $request->hasSession() || ! WatchTowerAccess::liveAccessCollecting() || ! $this->counts($request, $response, $routeName)) {
            return;
        }

        $identity = $this->identity($request, $routeName);
        if (! $identity) {
            return;
        }

        $module = $this->modules->resolve($routeName);

        $this->store->put($this->member($request), $identity
            + $this->devices->parse($request->userAgent())
            + $this->places->resolve($request)
            + [
                'module_key' => $module['key'] ?? null,
                'module_name' => $module['name'] ?? null,
                'app' => 'web',
                'at' => now()->timestamp,
            ]);
    }

    /**
     * AtlasGo (the mobile app). Only its `mobile` tokens count: Dyna apps and ICT agents
     * also use Sanctum but are not people moving around in Atlas.
     */
    public function recordApi(Request $request, Response $response): void
    {
        $principal = $request->user();
        if (! ($principal instanceof User || $principal instanceof Student || $principal instanceof ParentContact)) {
            return;
        }

        $token = $principal->currentAccessToken();
        if (! $token instanceof PersonalAccessToken || ! in_array('mobile', (array) $token->abilities, true)) {
            return;
        }

        $member = hash('sha256', 'token:'.$token->getKey());
        $routeName = (string) $request->route()?->getName();

        if (str_ends_with($routeName, 'logout')) {
            $this->store->forget($member);

            return;
        }

        if ($response->getStatusCode() >= 400 || ! WatchTowerAccess::liveAccessCollecting()
            || ($routeName !== '' && Str::is((array) config('atlas-modules.usage_excluded_routes', []), $routeName))) {
            return;
        }

        $identity = match (true) {
            // Same subject as the web portal, so a student on both counts once.
            $principal instanceof Student => ['subject' => 's:'.$principal->pisaysystemID, 'user_id' => null, 'audience' => 'student'],
            $principal instanceof ParentContact => ['subject' => 'p:'.$principal->id, 'user_id' => null, 'audience' => 'parent'],
            default => $this->userIdentity($principal),
        };
        $module = $this->modules->resolve($routeName ?: null);

        $this->store->put($member, $identity
            + ['device' => 'phone', 'os' => $this->devices->parse($request->userAgent())['os'], 'browser' => 'AtlasGo']
            + $this->places->resolve($request)
            + [
                'module_key' => $module['key'] ?? null,
                'module_name' => $module['name'] ?? null,
                'app' => 'atlasgo',
                'at' => now()->timestamp,
            ]);
    }

    public function forget(Request $request): void
    {
        if ($request->hasSession()) {
            $this->store->forget($this->member($request));
        }
    }

    private function member(Request $request): string
    {
        return hash('sha256', $request->session()->getId());
    }

    /** Page visits and actions count; background polling, errors and pictures do not. */
    private function counts(Request $request, Response $response, string $routeName): bool
    {
        if ($response->getStatusCode() >= 400 || Str::is((array) config('atlas-modules.usage_excluded_routes', []), $routeName)) {
            return false;
        }
        if (! $request->isMethod('GET')) {
            return true;
        }
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'image/')) {
            return false;
        }

        return $request->header('X-Inertia') !== null || ! ($request->ajax() || $request->expectsJson());
    }

    /** @return array{subject:string, user_id:?int, audience:string}|null */
    private function identity(Request $request, string $routeName): ?array
    {
        $user = $request->user();

        // View-as and acting-as: the person really signed in, never the account being shown.
        $realId = $this->impersonation->impersonatorId($request)
            ?? (int) ($request->session()->get(ImpersonationService::KEY_STUDENT_IMPERSONATOR) ?: $request->session()->get('true_user_id'));
        if ($realId && (! $user || (int) $user->getAuthIdentifier() !== $realId)) {
            $user = User::find($realId);
        }

        $student = $request->session()->get('student_pisaysystemID');
        if (! $realId && $student && str_starts_with($routeName, 'student-portal.')) {
            return ['subject' => 's:'.$student, 'user_id' => null, 'audience' => 'student'];
        }

        return $user instanceof User ? $this->userIdentity($user) : null;
    }

    /** @return array{subject:string, user_id:?int, audience:string} */
    private function userIdentity(User $user): array
    {
        $staff = $user->isEmployeeAccount();

        return [
            'subject' => 'u:'.$user->id,
            'user_id' => $staff ? (int) $user->id : null,
            'audience' => $staff ? 'staff' : ($user->hasRole('Student') ? 'student' : 'parent'),
        ];
    }
}
