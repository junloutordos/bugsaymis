<?php

namespace App\Services\Atlas\Dyna;

use App\Models\User;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;

/**
 * Decides whether Dyna may send a user to a named page. Only plain GET pages with no required parameters,
 * and only when the route's own role/permission middleware would let the user in. (Pages that authorise
 * inside the controller still enforce themselves when opened; this keeps Dyna from advertising pages the
 * sidebar would hide.)
 */
class DynaRouteGuard
{
    /** @return array{ok:true, url:string}|array{ok:false, error:string} */
    public function check(User $user, string $routeName): array
    {
        $route = Route::getRoutes()->getByName($routeName);
        $cannot = ['ok' => false, 'error' => "That page isn't available for your role."];

        if (! $route instanceof LaravelRoute || ! in_array('GET', $route->methods(), true)) {
            return ['ok' => false, 'error' => "I can't open that page."];
        }

        if (preg_match('/\{[^}?]+\}/', $route->uri())) {
            return ['ok' => false, 'error' => "I can't open that page directly because it needs a specific record."];
        }

        if (! $this->permitted($user, $route)) {
            return $cannot;
        }

        return ['ok' => true, 'url' => route($routeName)];
    }

    /** True when the route's own role/permission middleware would let $user in (Administrators always pass). */
    public function permitted(User $user, LaravelRoute $route): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            if (str_starts_with($middleware, 'role:') && ! $user->hasAnyRole(explode(',', substr($middleware, 5)))) {
                return false;
            }
            if (str_starts_with($middleware, 'permission:') && ! $this->hasPermissions($user, substr($middleware, 11))) {
                return false;
            }
        }

        return true;
    }

    /** Same semantics as CheckPermission: pipe = any of, comma = all of. */
    private function hasPermissions(User $user, string $spec): bool
    {
        foreach (explode(',', $spec) as $group) {
            if (! $user->hasAnyPermission(explode('|', $group))) {
                return false;
            }
        }

        return true;
    }
}
