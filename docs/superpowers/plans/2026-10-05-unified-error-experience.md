# Unified Error Experience — Phase 1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every failure in every module reaches the user as one consistent, illustrated, animated error UI with a plain explanation, suggested fix steps, a reference ID and (admins/MIS only) technical details.

**Architecture:** A server-side `ErrorCatalog` + `ErrorPayload` + `ErrorRenderer` convert exceptions into a structured payload (JSON, Inertia flash, or an Inertia `Errors/ErrorScreen` page). A pure-JS normalizer + reactive composable feeds one `ErrorPanel` mounted once in `app.js`, fed by an axios interceptor and Inertia router events.

**Tech Stack:** Laravel 12 / PHP 8.4, Inertia 2, Vue 3 `<script setup>` (plain JS), Tailwind 3, Heroicons, `node --test` for pure JS, PHPUnit feature tests.

**Spec:** `docs/superpowers/specs/2026-10-05-unified-error-experience-design.md`

## Global Constraints

- Technical details (`debug`) only for users where `$user->hasPermission('error-reports.manage')` (Administrators pass automatically via `isSuperAdmin()`). **Resolves the spec's open item: "MIS" = `error-reports.manage`.**
- Never send stack traces, SQL bindings, env values or secrets to any browser.
- Skip `api/*` requests entirely (mobile API contract unchanged). Do not touch `ValidationException`, `AuthenticationException`, `HttpResponseException`.
- Keep the existing 419/405 `sessionExpired` overlay (`Composables/useSession.js`); do not replace it.
- Plain JS only (no TypeScript). Import path casing is `@/Composables/...` (git tracks capital C).
- Palette: indigo/blue dominant, navy text (`text-slate-800`), status colours only for real status; no gradient text, glassmorphism, blob glows. Animation CSS-only, disabled under `prefers-reduced-motion`.
- Stage files by name, never `git add -A`. Commits end with:
  `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>` and `Claude-Session: https://claude.ai/code/session_01CVgvt4JpSi6D1YJiJhGHZp`.
- Run PHP in dev via: `cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && OTEL_SDK_DISABLED=true php artisan test <path>"`.

## Review Focus

- Custom `abort(422, 'Only draft…')` messages must survive (not replaced by catalog text) — Task 1 test.
- `NotFoundHttpException`/`ModelNotFoundException` messages leak route/model names — must use catalog text — Task 1 test.
- 500 from a raw `QueryException` must not leak SQL to non-admins — Task 1 + 2 tests.
- Unmatched route (middleware group not run, no session user) must still render the error page — Task 2 test.
- Network failure (no `response`) and a non-JSON HTML body from a proxy (e.g. Cloudflare 502) must normalize to a sane payload — Task 3 test.

---

## File Structure

- Create `app/Support/Errors/ErrorCatalog.php` — status → code/title/message/fixes.
- Create `app/Support/Errors/ErrorPayload.php` — exception → payload array (+ debug gate).
- Create `app/Support/Errors/ErrorRenderer.php` — request-type aware response builder.
- Modify `bootstrap/app.php` — replace the two 403 handlers with `ErrorRenderer`.
- Modify `app/Http/Middleware/HandleInertiaRequests.php` — share `flash.error_payload`.
- Create `resources/js/Utils/errors/normalizeError.js` — pure normalizer (testable).
- Create `tests/js/normalizeError.test.mjs`.
- Create `resources/js/Composables/useErrorHandler.js` — reactive state + `showError`.
- Create `resources/js/Components/Errors/ErrorIllustration.vue` — SVG set + CSS animation.
- Create `resources/js/Pages/Errors/ErrorScreen.vue` — full-page screen (standalone layout).
- Create `resources/js/Components/Errors/ErrorPanel.vue` — in-page slide-in panel.
- Modify `resources/js/Components/ErrorReportModal.vue` — optional `prefill` prop.
- Modify `resources/js/app.js` and `resources/js/bootstrap.js` — mount panel, interceptors, router events.
- Tests: `tests/Unit/Errors/ErrorPayloadTest.php`, `tests/Feature/Errors/ErrorRendererTest.php`.

---

### Task 1: ErrorCatalog and ErrorPayload

**Files:**
- Create: `app/Support/Errors/ErrorCatalog.php`, `app/Support/Errors/ErrorPayload.php`
- Test: `tests/Unit/Errors/ErrorPayloadTest.php`

**Interfaces:**
- Produces: `ErrorCatalog::for(int $status): array{code:string,title:string,message:string,fixes:string[]}`
- Produces: `ErrorPayload::statusFor(Throwable $e): int`
- Produces: `ErrorPayload::fromThrowable(Throwable $e, ?User $user = null, ?Request $request = null): array` returning `{status, code, title, message, fixes, reference, retry_after?, debug?}`

- [ ] **Step 1: Write the failing test** `tests/Unit/Errors/ErrorPayloadTest.php`

```php
<?php

namespace Tests\Unit\Errors;

use App\Models\User;
use App\Support\Errors\ErrorCatalog;
use App\Support\Errors\ErrorPayload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class ErrorPayloadTest extends TestCase
{
    public function test_status_mapping(): void
    {
        $this->assertSame(404, ErrorPayload::statusFor(new ModelNotFoundException));
        $this->assertSame(419, ErrorPayload::statusFor(new TokenMismatchException));
        $this->assertSame(403, ErrorPayload::statusFor(new AuthorizationException('no')));
        $this->assertSame(429, ErrorPayload::statusFor(new HttpException(429)));
        $this->assertSame(500, ErrorPayload::statusFor(new \RuntimeException('x')));
    }

    public function test_custom_abort_message_is_preserved_for_422(): void
    {
        $p = ErrorPayload::fromThrowable(new HttpException(422, 'Only draft or returned activities can be edited.'));
        $this->assertSame('Only draft or returned activities can be edited.', $p['message']);
        $this->assertSame(422, $p['status']);
        $this->assertStringStartsWith('ERR-', $p['reference']);
        $this->assertNotEmpty($p['fixes']);
    }

    public function test_not_found_uses_catalog_text_not_route_name(): void
    {
        $p = ErrorPayload::fromThrowable(new NotFoundHttpException('The route secret/admin could not be found.'));
        $this->assertSame(ErrorCatalog::for(404)['message'], $p['message']);
        $this->assertStringNotContainsString('secret', json_encode($p));
    }

    public function test_500_hides_internal_message_and_debug_from_regular_user(): void
    {
        $e = new QueryException('mysql', 'select * from users where id = ?', [1], new \Exception('SQLSTATE[42S02] Table missing'));
        $p = ErrorPayload::fromThrowable($e, null);
        $this->assertSame(ErrorCatalog::for(500)['message'], $p['message']);
        $this->assertArrayNotHasKey('debug', $p);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($p));
        $this->assertStringNotContainsString('select *', json_encode($p));
    }

    public function test_debug_present_for_error_report_managers_without_trace_or_bindings(): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasPermission')->with('error-reports.manage')->andReturn(true);
        $e = new QueryException('mysql', 'select * from users where id = ?', [42], new \Exception('SQLSTATE[42S02]'));
        $p = ErrorPayload::fromThrowable($e, $user);
        $this->assertArrayHasKey('debug', $p);
        $this->assertSame(QueryException::class, $p['debug']['exception']);
        $this->assertArrayNotHasKey('trace', $p['debug']);
        $this->assertStringNotContainsString('42', json_encode(array_diff_key($p['debug'], ['location' => 1, 'sql_code' => 1])));
    }

    public function test_429_exposes_retry_after(): void
    {
        $p = ErrorPayload::fromThrowable(new HttpException(429, '', null, ['Retry-After' => '30']));
        $this->assertSame(30, $p['retry_after']);
    }
}
```

- [ ] **Step 2: Run it to verify it fails** — expected: class `App\Support\Errors\ErrorPayload` not found.

- [ ] **Step 3: Implement** `app/Support/Errors/ErrorCatalog.php`

```php
<?php

namespace App\Support\Errors;

final class ErrorCatalog
{
    public static function for(int $status): array
    {
        return match (true) {
            $status === 403 => [
                'code' => 'forbidden', 'title' => 'You don\'t have access to this',
                'message' => 'Your account does not have permission to perform this action.',
                'fixes' => ['Check that you are signed in with the right account.', 'Ask your division chief or HR to grant the access you need.', 'If you believe this is a mistake, report it with the reference ID below.'],
            ],
            $status === 404 => [
                'code' => 'not_found', 'title' => 'We couldn\'t find that',
                'message' => 'The page or record you asked for does not exist or was moved.',
                'fixes' => ['Check the address for typos.', 'Go back and open it from the menu instead.', 'The record may have been deleted or archived.'],
            ],
            $status === 419 => [
                'code' => 'session_expired', 'title' => 'Your session expired',
                'message' => 'For your security you were signed out after a period of inactivity.',
                'fixes' => ['Refresh the page and sign in again.', 'Copy any unsaved text first so you can paste it back.'],
            ],
            $status === 422 => [
                'code' => 'invalid', 'title' => 'Please check the form',
                'message' => 'Some of the information could not be accepted.',
                'fixes' => ['Fix the highlighted fields and try again.', 'Make sure required fields are filled and dates are in order.'],
            ],
            $status === 429 => [
                'code' => 'too_many_requests', 'title' => 'Too many attempts',
                'message' => 'You are sending requests faster than the system allows.',
                'fixes' => ['Wait a moment, then try again.', 'Avoid pressing the button repeatedly.'],
            ],
            $status === 503 => [
                'code' => 'unavailable', 'title' => 'Temporarily unavailable',
                'message' => 'The system is being updated or is under heavy load.',
                'fixes' => ['Wait a minute and refresh the page.', 'If it persists, contact the MIS team with the reference ID.'],
            ],
            $status >= 500 => [
                'code' => 'server_error', 'title' => 'Something went wrong on our side',
                'message' => 'The system hit an unexpected problem. Your data was not changed unless you were told it was saved.',
                'fixes' => ['Try the action again in a moment.', 'Refresh the page and check whether your change was saved.', 'If it keeps happening, press "Report this" so MIS can look into it.'],
            ],
            default => [
                'code' => 'request_failed', 'title' => 'The request could not be completed',
                'message' => 'The system could not complete that action.',
                'fixes' => ['Try again.', 'If it keeps happening, report it with the reference ID below.'],
            ],
        };
    }
}
```

`app/Support/Errors/ErrorPayload.php`:

```php
<?php

namespace App\Support\Errors;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ErrorPayload
{
    /** Statuses whose own exception message is generic/leaky — always use catalog text. */
    private const CATALOG_ONLY = [404, 419, 429];

    public static function statusFor(Throwable $e): int
    {
        return match (true) {
            $e instanceof HttpExceptionInterface => $e->getStatusCode(),
            $e instanceof AuthorizationException => $e->status() ?? 403,
            $e instanceof ModelNotFoundException => 404,
            $e instanceof TokenMismatchException => 419,
            default => 500,
        };
    }

    public static function fromThrowable(Throwable $e, ?User $user = null, ?Request $request = null): array
    {
        $status = self::statusFor($e);
        $entry = ErrorCatalog::for($status);

        $own = trim((string) $e->getMessage());
        $useOwn = $own !== ''
            && $status >= 400 && $status < 500
            && ! in_array($status, self::CATALOG_ONLY, true)
            && ($e instanceof HttpExceptionInterface || $e instanceof AuthorizationException);

        $payload = [
            'status' => $status,
            'code' => $entry['code'],
            'title' => $entry['title'],
            'message' => $useOwn ? $own : $entry['message'],
            'fixes' => $entry['fixes'],
            'reference' => 'ERR-'.now()->format('ymd').'-'.strtoupper(Str::random(5)),
        ];

        if ($status === 429 && $e instanceof HttpExceptionInterface) {
            $retry = $e->getHeaders()['Retry-After'] ?? null;
            if (is_numeric($retry)) {
                $payload['retry_after'] = (int) $retry;
            }
        }

        if ($user && $user->hasPermission('error-reports.manage')) {
            $payload['debug'] = [
                'exception' => get_class($e),
                'location' => str_replace(base_path().'/', '', $e->getFile()).':'.$e->getLine(),
                'method' => $request?->method(),
                'path' => $request?->path(),
                'sql_code' => $e instanceof QueryException ? ($e->errorInfo[1] ?? null) : null,
            ];
        }

        return $payload;
    }
}
```

- [ ] **Step 4: Run test to verify it passes** (Unit test, no DB). Expected: 6 passed.

- [ ] **Step 5: Commit**

```bash
git add app/Support/Errors/ErrorCatalog.php app/Support/Errors/ErrorPayload.php tests/Unit/Errors/ErrorPayloadTest.php
git commit -m "feat(errors): ErrorCatalog and ErrorPayload with admin-only debug gate"
```

---

### Task 2: ErrorRenderer, exception wiring, shared flash payload

**Files:**
- Create: `app/Support/Errors/ErrorRenderer.php`
- Modify: `bootstrap/app.php:53-72`, `app/Http/Middleware/HandleInertiaRequests.php:94-98`
- Test: `tests/Feature/Errors/ErrorRendererTest.php`

**Interfaces:**
- Consumes: `ErrorPayload::statusFor`, `ErrorPayload::fromThrowable` (Task 1)
- Produces: `ErrorRenderer::render(Throwable $e, Request $request): ?\Symfony\Component\HttpFoundation\Response`; Inertia page `Errors/ErrorScreen` with prop `error` (payload); session flash key `error_payload`; shared prop `flash.error_payload`.

- [ ] **Step 1: Write the failing test** `tests/Feature/Errors/ErrorRendererTest.php`

```php
<?php

namespace Tests\Feature\Errors;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ErrorRendererTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('web')->group(function () {
            Route::get('/_t/boom', fn () => throw new \RuntimeException('secret internal detail'));
            Route::post('/_t/boom', fn () => throw new \RuntimeException('secret internal detail'));
            Route::get('/_t/deny', fn () => abort(403));
            Route::post('/_t/unprocessable', fn () => abort(422, 'Only draft activities can be edited.'));
        });
        Route::middleware('api')->get('/api/_t/boom', fn () => throw new \RuntimeException('x'));
    }

    private function user(bool $manager = false): User
    {
        $user = User::factory()->create();
        if ($manager) {
            $perm = Permission::firstOrCreate(['name' => 'error-reports.manage'], ['module' => 'Error Reports', 'description' => 'x']);
            $role = Role::create(['name' => 'MisTester_'.uniqid()]);
            $role->permissions()->attach($perm->id);
            $user->roles()->attach($role->id);
        }

        return $user;
    }

    public function test_json_500_has_payload_and_no_leak_for_regular_user(): void
    {
        $r = $this->actingAs($this->user())->getJson('/_t/boom');
        $r->assertStatus(500)->assertJsonStructure(['status', 'code', 'title', 'message', 'fixes', 'reference'])->assertJsonMissingPath('debug');
        $this->assertStringNotContainsString('secret internal detail', $r->getContent());
    }

    public function test_json_500_includes_debug_for_error_report_manager(): void
    {
        $r = $this->actingAs($this->user(true))->getJson('/_t/boom');
        $r->assertStatus(500)->assertJsonPath('debug.exception', \RuntimeException::class);
        $this->assertStringNotContainsString('secret internal detail', $r->getContent());
    }

    public function test_custom_422_abort_message_survives_in_json(): void
    {
        $this->actingAs($this->user())->postJson('/_t/unprocessable')
            ->assertStatus(422)->assertJsonPath('message', 'Only draft activities can be edited.');
    }

    public function test_inertia_post_failure_redirects_back_with_error_payload(): void
    {
        $r = $this->actingAs($this->user())->withHeader('X-Inertia', 'true')->from('/somewhere')->post('/_t/boom');
        $r->assertRedirect('/somewhere');
        $r->assertSessionHas('error_payload.status', 500);
    }

    public function test_inertia_get_403_renders_error_screen_with_status(): void
    {
        $r = $this->actingAs($this->user())->withHeader('X-Inertia', 'true')->get('/_t/deny');
        $r->assertStatus(403)->assertJsonPath('component', 'Errors/ErrorScreen')->assertJsonPath('props.error.code', 'forbidden');
    }

    public function test_unmatched_route_renders_error_screen_without_session(): void
    {
        $r = $this->get('/definitely/not/a/route');
        $r->assertStatus(404);
        $this->assertStringContainsString('Errors\/ErrorScreen', $r->getContent());
    }

    public function test_api_routes_are_left_untouched(): void
    {
        $r = $this->getJson('/api/_t/boom');
        $r->assertStatus(500);
        $r->assertJsonMissingPath('reference');
    }
}
```

- [ ] **Step 2: Run to verify failures** (expected: renderer class missing / wrong shapes).

- [ ] **Step 3: Implement** `app/Support/Errors/ErrorRenderer.php`

```php
<?php

namespace App\Support\Errors;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ErrorRenderer
{
    public static function render(Throwable $e, Request $request): ?Response
    {
        if ($e instanceof ValidationException || $e instanceof AuthenticationException || $e instanceof HttpResponseException) {
            return null;
        }
        if ($request->is('api/*')) {
            return null; // mobile/API contract is unchanged
        }

        $status = ErrorPayload::statusFor($e);
        if ($status < 400) {
            return null;
        }

        $payload = ErrorPayload::fromThrowable($e, $request->user(), $request);

        if ($status >= 500) {
            Log::error("[{$payload['reference']}] ".get_class($e).': '.$e->getMessage());
        }

        $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

        if ($request->header('X-Inertia') && ! $request->isMethod('GET')) {
            return back()->with('error_payload', $payload);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($payload, $status, $headers);
        }

        return Inertia::render('Errors/ErrorScreen', ['error' => $payload])
            ->toResponse($request)
            ->setStatusCode($status);
    }
}
```

In `bootstrap/app.php` replace the whole 403 comment block and both `$exceptions->render(...)` calls with:

```php
        // One renderer for every module: structured payload for JSON, flashed payload for
        // Inertia mutations (so the SPA never full-page-navigates to raw HTML), and the
        // Errors/ErrorScreen page for navigations. See App\Support\Errors\ErrorRenderer.
        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            return \App\Support\Errors\ErrorRenderer::render($e, $request);
        });
```

In `HandleInertiaRequests::share()` flash array add:

```php
                'error_payload' => fn () => $request->session()->get('error_payload'),
```

- [ ] **Step 4: Run tests.** Expected: all pass. If `test_unmatched_route_renders_error_screen_without_session` fails because Inertia shared props need the middleware, set `Inertia::setRootView('app')` before `render` in `ErrorRenderer` and re-run; do not weaken the test.

- [ ] **Step 5: Regression check** — run `tests/Feature/ALP/AlpActivityTest.php` and any existing test asserting the old 403 flash (`grep -rn "with('error'" tests | head`); update those expectations to `error_payload` only if they assert the old 403 behaviour.

- [ ] **Step 6: Commit**

```bash
git add app/Support/Errors/ErrorRenderer.php bootstrap/app.php app/Http/Middleware/HandleInertiaRequests.php tests/Feature/Errors/ErrorRendererTest.php
git commit -m "feat(errors): central ErrorRenderer with Inertia flash payload and error screen page"
```

---

### Task 3: Pure normalizer and reactive handler

**Files:**
- Create: `resources/js/Utils/errors/normalizeError.js`, `resources/js/Composables/useErrorHandler.js`
- Test: `tests/js/normalizeError.test.mjs`

**Interfaces:**
- Produces: `normalizeError(input): Payload` where input is an axios error, a payload object, or Inertia validation `{errors}`. Payload shape = server payload plus optional `fields: {name: message}`.
- Produces: `useErrorHandler()` → `{ error: Ref<Payload|null>, showError(input), clearError() }` (module-level state).
- Produces: `isGloballyShown(status): boolean` — true for no-response, 403, 404, 429, ≥500; false for 422/419 (callers/overlay handle those).

- [ ] **Step 1: Write the failing test** `tests/js/normalizeError.test.mjs`

```js
import test from 'node:test'
import assert from 'node:assert/strict'
import { normalizeError, isGloballyShown } from '../../resources/js/Utils/errors/normalizeError.js'

test('passes through a server payload', () => {
  const p = { status: 500, code: 'server_error', title: 't', message: 'm', fixes: ['a'], reference: 'ERR-1' }
  assert.equal(normalizeError({ response: { status: 500, data: p } }).reference, 'ERR-1')
})

test('network failure (no response) becomes a retryable offline payload', () => {
  const p = normalizeError({ message: 'Network Error', config: {} })
  assert.equal(p.code, 'network')
  assert.equal(p.status, 0)
  assert.ok(p.fixes.length > 0)
  assert.ok(p.reference.startsWith('ERR-'))
})

test('HTML body from a proxy (e.g. Cloudflare 502) does not leak markup', () => {
  const p = normalizeError({ response: { status: 502, data: '<html><body>bad gateway</body></html>' } })
  assert.equal(p.status, 502)
  assert.ok(!p.message.includes('<'))
})

test('legacy {message} body keeps its message', () => {
  const p = normalizeError({ response: { status: 422, data: { message: 'Only draft activities can be edited.' } } })
  assert.equal(p.message, 'Only draft activities can be edited.')
})

test('422 {errors} becomes fields summary', () => {
  const p = normalizeError({ response: { status: 422, data: { message: 'x', errors: { end_date: ['The end date must be after start.'], title: ['Required.'] } } } })
  assert.deepEqual(p.fields, { end_date: 'The end date must be after start.', title: 'Required.' })
  assert.equal(p.code, 'invalid')
})

test('Inertia errors bag becomes an invalid payload', () => {
  const p = normalizeError({ errors: { venue: 'Venue is required.' } })
  assert.equal(p.status, 422)
  assert.deepEqual(p.fields, { venue: 'Venue is required.' })
})

test('isGloballyShown', () => {
  assert.equal(isGloballyShown(0), true)
  assert.equal(isGloballyShown(500), true)
  assert.equal(isGloballyShown(403), true)
  assert.equal(isGloballyShown(422), false)
  assert.equal(isGloballyShown(419), false)
})
```

- [ ] **Step 2: Run** `npm run test:js` — expected: FAIL (module not found).

- [ ] **Step 3: Implement** `resources/js/Utils/errors/normalizeError.js`

```js
const FALLBACK = {
  0:   { code: 'network', title: 'Can\'t reach the server', message: 'Your connection to the system was interrupted.', fixes: ['Check your internet connection.', 'Try again in a few seconds.', 'If you are on campus Wi-Fi, reconnect and retry.'] },
  403: { code: 'forbidden', title: 'You don\'t have access to this', message: 'Your account does not have permission to perform this action.', fixes: ['Check you are signed in with the right account.', 'Ask your division chief or HR for access.'] },
  404: { code: 'not_found', title: 'We couldn\'t find that', message: 'The page or record does not exist or was moved.', fixes: ['Go back and open it from the menu.'] },
  422: { code: 'invalid', title: 'Please check the form', message: 'Some of the information could not be accepted.', fixes: ['Fix the highlighted fields and try again.'] },
  429: { code: 'too_many_requests', title: 'Too many attempts', message: 'You are sending requests faster than allowed.', fixes: ['Wait a moment, then try again.'] },
  500: { code: 'server_error', title: 'Something went wrong on our side', message: 'The system hit an unexpected problem.', fixes: ['Try again in a moment.', 'Press "Report this" if it keeps happening.'] },
}

const reference = () => `ERR-${new Date().toISOString().slice(2, 10).replace(/-/g, '')}-${Math.random().toString(36).slice(2, 7).toUpperCase()}`
const fallbackFor = (status) => FALLBACK[status] ?? (status >= 500 ? FALLBACK[500] : { code: 'request_failed', title: 'The request could not be completed', message: 'The system could not complete that action.', fixes: ['Try again.'] })
const firstOf = (v) => (Array.isArray(v) ? v[0] : v)
const fieldsFrom = (errors) => Object.fromEntries(Object.entries(errors ?? {}).map(([k, v]) => [k, String(firstOf(v))]))

export function isGloballyShown(status) {
  return status === 0 || status === 403 || status === 404 || status === 429 || status >= 500
}

export function normalizeError(input) {
  // Inertia validation bag: { errors: {field: msg} } with no HTTP response
  if (input && !input.response && input.errors && typeof input.errors === 'object') {
    return { status: 422, ...fallbackFor(422), fields: fieldsFrom(input.errors), reference: reference() }
  }
  // Already a server payload
  if (input && input.reference && input.code) return input

  const res = input?.response
  if (!res) return { status: 0, ...fallbackFor(0), reference: reference() }

  const status = res.status
  const data = res.data
  if (data && typeof data === 'object' && data.reference && data.code) return data

  const base = { status, ...fallbackFor(status), reference: reference() }
  if (data && typeof data === 'object') {
    if (typeof data.message === 'string' && data.message && !data.message.startsWith('<')) base.message = data.message
    if (data.errors) base.fields = fieldsFrom(data.errors)
  }
  return base
}
```

`resources/js/Composables/useErrorHandler.js`:

```js
import { ref } from 'vue'
import { normalizeError } from '@/Utils/errors/normalizeError'

// Module-level state so the single ErrorPanel (mounted in app.js) and every caller share it.
const error = ref(null)

export function useErrorHandler() {
  const showError = (input) => { error.value = normalizeError(input) }
  const clearError = () => { error.value = null }
  return { error, showError, clearError }
}
```

- [ ] **Step 4: Run** `npm run test:js` — expected: all pass (existing + 7 new).

- [ ] **Step 5: Commit**

```bash
git add resources/js/Utils/errors/normalizeError.js resources/js/Composables/useErrorHandler.js tests/js/normalizeError.test.mjs
git commit -m "feat(errors): pure error normalizer and shared error handler state"
```

---

### Task 4: Illustrations and full-page ErrorScreen

**Files:**
- Create: `resources/js/Components/Errors/ErrorIllustration.vue`, `resources/js/Pages/Errors/ErrorScreen.vue`

**Interfaces:**
- Consumes: payload shape (Task 2/3).
- Produces: `<ErrorIllustration :code="payload.code" class="..."/>` (codes: forbidden, not_found, session_expired, server_error, too_many_requests, unavailable, network, invalid, default); page `Errors/ErrorScreen` with prop `error`.

- [ ] **Step 1: Create `ErrorIllustration.vue`** — one 160×160 inline SVG per code selected by `v-if`/`v-else-if`, all using `stroke="currentColor"`, `fill="none"`, `stroke-width="2"`, `stroke-linecap="round"`, container class `text-indigo-500`. Each SVG: a soft `fill-indigo-50` circle backdrop, plus the icon paths:
  - forbidden: padlock (`rect x=52 y=76 w=56 h=44 rx=8`, shackle `path d="M64 76V62a16 16 0 0132 0v14"`).
  - not_found: compass (`circle cx=80 cy=80 r=34`, needle `path d="M66 94l8-20 20-8-8 20z"`).
  - session_expired: hourglass (`path d="M62 52h36M62 108h36M66 52c0 20 28 20 28 28s-28 8-28 28M94 52c0 20-28 20-28 28"`).
  - server_error / unavailable / default: plug (`path d="M70 48v20M90 48v20M62 68h36v14a18 18 0 01-36 0zM80 100v16"`), unavailable adds a small wrench-like diagonal stroke.
  - too_many_requests: gauge (`path d="M44 104a36 36 0 1172 0"`, needle `path d="M80 104l22-26"`).
  - network: broken wifi (arcs `M48 76a46 46 0 0164 0`, `M60 90a30 30 0 0140 0`, dot `circle cx=80 cy=106 r=3`, slash `M52 58l56 52`).
  - invalid: document with exclamation (`rect x=56 y=44 w=48 h=72 rx=8`, `path d="M80 66v22"`, `circle cx=80 cy=100 r=2`).
  Animation (scoped CSS): `.draw path, .draw rect, .draw circle { stroke-dasharray: 220; stroke-dashoffset: 220; animation: err-draw 900ms ease-out forwards }`, `.float { animation: err-float 4s ease-in-out infinite }`, keyframes `err-draw { to { stroke-dashoffset: 0 } }` and `err-float { 50% { transform: translateY(-4px) } }`, and `@media (prefers-reduced-motion: reduce) { .draw *, .float { animation: none; stroke-dashoffset: 0 } }`.

- [ ] **Step 2: Create `Pages/Errors/ErrorScreen.vue`** — standalone (no AdminLayout, so it renders without a session):

```vue
<script setup>
import { Head, Link } from '@inertiajs/vue3'
import ErrorIllustration from '@/Components/Errors/ErrorIllustration.vue'
import { ref } from 'vue'

const props = defineProps({ error: { type: Object, required: true } })
const copied = ref(false)
const copy = async () => {
  try { await navigator.clipboard.writeText(props.error.reference); copied.value = true; setTimeout(() => (copied.value = false), 1500) } catch { /* clipboard unavailable */ }
}
</script>

<template>
  <Head :title="error.title" />
  <div class="flex min-h-screen items-center justify-center bg-slate-50 px-4 py-10">
    <div class="w-full max-w-lg rounded-2xl border border-slate-100 bg-white p-8 text-center shadow-sm">
      <ErrorIllustration :code="error.code" class="mx-auto h-40 w-40" />
      <p class="mt-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Error {{ error.status }}</p>
      <h1 class="mt-1 text-xl font-semibold text-slate-800">{{ error.title }}</h1>
      <p class="mt-2 text-sm text-slate-600">{{ error.message }}</p>

      <div class="mt-5 rounded-xl bg-slate-50 p-4 text-left">
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">What you can do</p>
        <ul class="mt-2 space-y-1.5 text-sm text-slate-700">
          <li v-for="(fix, i) in error.fixes" :key="i" class="flex gap-2"><span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-indigo-500"></span>{{ fix }}</li>
        </ul>
      </div>

      <details v-if="error.debug" class="mt-4 rounded-xl border border-slate-200 p-3 text-left text-xs text-slate-600">
        <summary class="cursor-pointer font-semibold text-slate-700">Technical details (MIS only)</summary>
        <dl class="mt-2 space-y-1 font-mono">
          <div v-for="(v, k) in error.debug" :key="k" v-show="v !== null && v !== undefined" class="flex gap-2"><dt class="w-20 shrink-0 text-slate-400">{{ k }}</dt><dd class="break-all">{{ v }}</dd></div>
        </dl>
      </details>

      <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
        <button type="button" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="() => history.back()">Go back</button>
        <Link href="/" class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Home</Link>
      </div>
      <button type="button" class="mt-4 text-xs text-slate-500 hover:text-slate-700" @click="copy">
        Reference <span class="font-mono font-semibold text-indigo-600">{{ error.reference }}</span> · {{ copied ? 'copied' : 'copy' }}
      </button>
    </div>
  </div>
</template>
```

- [ ] **Step 3: Build** — `docker compose exec -T php bash -c "cd /var/www/html/bugsaymis && npm run build 2>&1 | tail -5"`; expect success.

- [ ] **Step 4: Browser check** — open `http://localhost:8080/definitely/not/a/route` (404 screen), confirm illustration draws in and floats, copy button works; toggle `prefers-reduced-motion` in devtools to confirm it is static. Screenshot and show the user.

- [ ] **Step 5: Commit**

```bash
git add resources/js/Components/Errors/ErrorIllustration.vue resources/js/Pages/Errors/ErrorScreen.vue
git commit -m "feat(errors): animated SVG illustrations and full-page error screen"
```

---

### Task 5: ErrorPanel, report prefill, and global wiring

**Files:**
- Create: `resources/js/Components/Errors/ErrorPanel.vue`
- Modify: `resources/js/Components/ErrorReportModal.vue` (add `prefill` prop), `resources/js/app.js`, `resources/js/bootstrap.js:30-49`

**Interfaces:**
- Consumes: `useErrorHandler()`, `normalizeError`, `isGloballyShown` (Task 3); `ErrorIllustration` (Task 4); flash `error_payload` (Task 2).
- Produces: `ErrorReportModal` prop `prefill: { title?: string, description?: string }` applied when `open` becomes true.

- [ ] **Step 1: Add the prefill prop to `ErrorReportModal.vue`.** Change `defineProps({ open: Boolean })` to `defineProps({ open: Boolean, prefill: { type: Object, default: null } })` and add, after `form` is defined:

```js
watch(() => props.open, (isOpen) => {
  if (isOpen && props.prefill) {
    form.value.title = props.prefill.title ?? form.value.title
    form.value.description = props.prefill.description ?? form.value.description
  }
})
```
(Ensure `watch` is imported from `vue`.)

- [ ] **Step 2: Create `ErrorPanel.vue`** — non-blocking slide-in card, bottom-right, fixed `z-[9998]` (below the report modal's `z-[9999]`). Contents:
  - `<Transition>` with enter `translate-y-3 opacity-0 → 0`, 200ms; honours reduced motion via Tailwind `motion-reduce:transition-none`.
  - Header: small `ErrorIllustration` (`h-14 w-14`), title, close button; `Error {status}` eyebrow; message.
  - If `error.fields`: list `field → message` rows (`field` humanised: `end_date` → `End date`).
  - "What you can do" bullets from `fixes`.
  - Footer: reference ID + copy; buttons **Retry** (shown for `network`, `server_error`, `unavailable`, `too_many_requests`; calls `router.reload()` and clears), **Report this** (opens `ErrorReportModal` with `prefill = { title: error.title + ' (' + error.reference + ')', description: 'Reference: ' + reference + '\nPage: ' + location.href }`).
  - `error.debug` → `<details>` "Technical details (MIS only)" identical to ErrorScreen.
  - Script uses `const { error, clearError } = useErrorHandler()`.

- [ ] **Step 3: Wire `app.js`.** Replace the render with a fragment and add router events:

```js
import { h, Fragment } from 'vue';
import ErrorPanel from './Components/Errors/ErrorPanel.vue';
import { useErrorHandler } from './Composables/useErrorHandler';

const { showError } = useErrorHandler();

// Server-flashed payload (failed Inertia mutations): shown once, flash is consumed server-side.
router.on('success', (event) => {
    const payload = event.detail.page.props.flash?.error_payload;
    if (payload) showError(payload);
});

// Inertia validation errors: summarise so a failed save is never silent.
router.on('error', (event) => {
    showError({ errors: event.detail.errors });
});
```
and in `setup`: `createApp({ render: () => h(Fragment, null, [h(App, props), h(ErrorPanel)]) })`. (Keep the existing `invalid` handler for 419/405 untouched.)

- [ ] **Step 4: Replace the axios interceptor in `bootstrap.js`.** Keep the vehicle-requests logging block, and add before `return Promise.reject(error)`:

```js
import { normalizeError, isGloballyShown } from './Utils/errors/normalizeError';
import { useErrorHandler } from './Composables/useErrorHandler';
// (place imports at the top of the file)

const status = error.response?.status ?? 0;
const skip = error.config?.skipGlobalError === true || axios.isCancel?.(error);
if (!skip && isGloballyShown(status)) useErrorHandler().showError(error);
```
Callers that already present their own error UI can pass `{ skipGlobalError: true }` in the axios config; Phase 2 migrates them.

- [ ] **Step 5: Build** (`npm run build`) and run `npm run test:js`. Expected: both green.

- [ ] **Step 6: Browser verification in dev** (as a logged-in dev user): (a) in devtools console run `axios.get('/does-not-exist-json', {headers:{Accept:'application/json'}})` → panel slides in with 404 copy; (b) submit the ALP "New activity" form with end date before start → inline error plus panel with field list; (c) throttle/offline → "Can't reach the server" with Retry; (d) click "Report this" → modal opens prefilled with the reference; (e) light/dark and reduced-motion. Screenshot and show the user.

- [ ] **Step 7: Commit**

```bash
git add resources/js/Components/Errors/ErrorPanel.vue resources/js/Components/ErrorReportModal.vue resources/js/app.js resources/js/bootstrap.js
git commit -m "feat(errors): global error panel wired to axios and Inertia events"
```

---

### Task 6: Full verification

- [ ] **Step 1:** Run `tests/Unit/Errors`, `tests/Feature/Errors`, `tests/Feature/ALP`, and `npm run test:js`; all green.
- [ ] **Step 2:** `grep -rn "flash.error\b" resources/js | head` — confirm pages still reading `flash.error` still work (the legacy `error` flash key is unchanged for controllers that set it).
- [ ] **Step 3:** Report to the user with screenshots. Do not merge to `main` or deploy until told.

---

## Self-Review

- Spec coverage: catalog/payload/renderer/debug gate (Tasks 1–2); store+composable, interceptors, Inertia events (3, 5); illustrations/ErrorScreen/ErrorPanel/report prefill (4–5); tests (1, 2, 3, 6); Phase 2 explicitly out of this plan; MIS open item resolved (`error-reports.manage`).
- Spec deviation noted: the spec named `stores/errorStore`; the codebase has no `stores/` dir and uses module-level state in `Composables/`, so state lives in `Composables/useErrorHandler.js`.
- Types: payload keys (`status, code, title, message, fixes, reference, retry_after?, fields?, debug?`) are identical in PHP `ErrorPayload`, JS `normalizeError`, `ErrorScreen`, and `ErrorPanel`.
