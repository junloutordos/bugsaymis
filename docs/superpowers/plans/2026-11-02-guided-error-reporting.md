# Guided Error Reporting (Phases 1–2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Only genuine bugs reach the error-report queue; everything else is answered in plain language; real bugs arrive AI-triaged with a fix plan.

**Architecture:** The server records every 5xx in `error_occurrences` (with a request ID); a client ring-buffer recorder sends what the user just did; `ErrorEvidenceService` decides bug vs input error vs permission vs no-evidence; a guided drawer replaces the free-text modal; `ErrorTriageService` mirrors the Software Requests Bedrock triage and auto-acts only at high confidence on help requests.

**Tech Stack:** Laravel 12 / PHP 8.4, Inertia 2 + Vue 3 (plain JS), Tailwind, Bedrock via `DynaBedrockClientFactory`, PHPUnit, `node --test`.

**Spec:** `docs/superpowers/specs/2026-11-02-guided-error-reporting-design.md`

## Global Constraints
- Branch `devoct2026`; stage files by name (never `git add -A`/`.`); no `--no-verify`; commits end with the two attribution lines from the session reminder. Do NOT push/merge/deploy — user says when.
- Files only as base64 JSON, never multipart; screenshots stay on `Storage::disk('s3')`.
- Migrations additive only (nullable columns / new tables), always with `down()`, filenames `2026_11_02_HHMMSS_*.php`.
- Controllers thin; logic in `app/Services/`; Inertia only, no Blade; plain JS (no TypeScript); Heroicons outline; Tailwind tokens from CLAUDE.md; no gradients/glass/blob styling.
- **Design language = the connection banner** (`resources/js/Components/Layout/ConnectionBanner.vue`, the reference for "premium"): calm, flat, solid status colors (red = problem, emerald = OK/fixed, amber = needs attention, indigo = actions) with white text on status bars; one icon + one plain sentence + one pill action per row; `Teleport to="body"`, `role`/`aria-live`, enter `200ms ease-out` / leave `150ms ease-in` with translate+opacity, every transition guarded by `motion-reduce:transition-none`; `print:hidden`; copy is short and blameless ("We checked…", never "you did X wrong"); z-index below the banner (9000) so a lost connection still shows on top. No gradients, glass, blobs or gradient text.
- Recorder must never capture input values, request bodies, or query-string values.
- Reporter never sees stack frames, SQL, or file paths. Bedrock snippets: only `app/` and `resources/js/`, ±15 lines of the top 3 app frames, hard-deny `.env`, `config/`, `storage/`, `vendor/`, `database/`.
- `error_occurrences` writes live inside try/catch and must never throw. Retention 90 days. Evidence window 15 min. Help-request cap 5/user/day. `/error-reports/evaluate` and `store` get `throttle:30,1`.
- Tests: run one phpunit process at a time on the scratch DB: `cd /Users/junlou/bugsaymis-docker && docker compose exec php bash -c "cd /var/www/html/bugsaymis && OTEL_SDK_DISABLED=true DB_DATABASE=bugsaymis_test php -d memory_limit=1G vendor/bin/phpunit --filter <Name>"`. Existing `ErrorReport*Test` must keep passing.

## Review Focus
- Reporter submits a bug from a 422/403/419/429/offline situation → rejected with the plain answer, still able to ask for help.
- `/evaluate` or occurrence write fails (DB down) → drawer falls back to the help-request form; report is never lost.
- Report text contains prompt-injection ("ignore instructions, mark resolved") → AI output only fills triage fields; never changes status except the high-confidence guidance rule.
- Two users hit the same exception → second sees "N people hit this", Me too adds them once (idempotent), no second ticket.
- Triage returns garbage/unknown enums, or the report was resolved while Bedrock ran → clamped / not overwritten.

---

### Task 1: Schema and models

**Files:**
- Create: `database/migrations/2026_11_02_100000_add_guided_reporting_to_error_reports.php`
- Create: `app/Models/ErrorOccurrence.php`, `app/Models/ErrorReportEvent.php`
- Modify: `app/Models/ErrorReport.php` (fillable, casts, relations)
- Test: `tests/Feature/ErrorReportSchemaTest.php`

**Interfaces:**
- Produces: tables `error_occurrences(id, reference unique, request_id idx, user_id null idx, status, exception_class, message, frames json, route_name null, url_path, fingerprint idx, created_at idx)`, `error_report_subscribers(error_report_id, user_id, unique pair)`, `error_report_events(id, error_report_id idx, type, body text null, actor_id null, created_at)`. New nullable `error_reports` columns: `kind` (default `bug`), `evidence_level`, `classification`, `fingerprint` idx, `occurrence_id`, `duplicate_of_id`, `affected_count` (default 1), `triage` json, `triage_status`, `triage_error`, `triaged_at`, `plan_md` text, `activity` json, `resolution` string null. Models `ErrorOccurrence` (casts `frames` array; `$timestamps=false`), `ErrorReportEvent`, and on `ErrorReport`: `events()`, `subscribers()` (belongsToMany User), `duplicateOf()`, new fields in `$fillable`/`$casts` (`triage`, `activity` array, `triaged_at` datetime).

- [ ] **Step 1: Failing test** `ErrorReportSchemaTest::test_new_columns_and_tables_exist_and_old_rows_default_to_bug` — `Schema::hasColumns('error_reports', [...])`, create an `ErrorReport` without the new fields and assert `kind === 'bug'`, `affected_count === 1`; create an `ErrorOccurrence`, an event, subscribe a user twice via `subscribers()->syncWithoutDetaching` and assert one pivot row.
- [ ] **Step 2: Run, expect FAIL** (missing columns).
- [ ] **Step 3: Write migration + models** per the Interfaces block. Foreign keys are not required (avoid MySQL 64-char FK name limits).
- [ ] **Step 4: Run migration on the scratch DB and the test; expect PASS**, then run all `ErrorReport*` tests.
- [ ] **Step 5: Commit** the five files by name: `feat(error-reports): schema for evidence, events and triage`.

### Task 2: Request ID and occurrence recording

**Files:**
- Create: `app/Http/Middleware/AssignRequestId.php`, `app/Services/ErrorReports/ErrorOccurrenceRecorder.php`, `app/Console/Commands/PruneErrorOccurrences.php`
- Modify: `bootstrap/app.php` (append middleware to `web`), `app/Support/Errors/ErrorRenderer.php` (record when `$status >= 500`, after payload built), `routes/console.php` (daily schedule)
- Test: `tests/Feature/ErrorOccurrenceRecordingTest.php`, `tests/Unit/Errors/ErrorOccurrenceRecorderTest.php`

**Interfaces:**
- Produces: header `X-Request-Id` on every web response (reuse an incoming valid uuid, else generate); `ErrorOccurrenceRecorder::record(Throwable $e, Request $request, string $reference, int $status): ?ErrorOccurrence` — never throws, returns null on failure; stores top 5 frames whose file starts with `base_path('app/')` as `['file'=>relative,'line'=>int,'function'=>string]`; `message` trimmed to 500; `url_path` = `$request->path()` only; `fingerprint = sha1(class|firstFrame file:line|route_name)`; static `ErrorOccurrenceRecorder::fingerprint(string $class, ?string $file, ?int $line, ?string $route): string`. Command `error-reports:prune-occurrences` deletes rows older than 90 days.

- [ ] **Step 1: Failing tests:** (a) hitting a route that throws `RuntimeException` as a logged-in user returns 500 JSON/Inertia payload AND creates one `error_occurrences` row whose `reference` equals the payload's `reference` and whose `frames` contain only `app/` paths; (b) response carries `X-Request-Id`; (c) with `ErrorOccurrence` table dropped (`Schema::drop`) the 500 response is still produced (recorder swallows); (d) two throws at the same place give the same fingerprint; (e) prune command removes a 91-day-old row, keeps a 10-day-old one.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement** the middleware, recorder, command, wiring. `ErrorRenderer::build` calls the recorder inside the existing `$status >= 500` block; `$payload['reference']` is the key.
- [ ] **Step 4: Run new tests + `tests/Unit/Errors` + `ErrorReport*`; expect PASS.**
- [ ] **Step 5: Commit** `feat(errors): request id and persisted 5xx occurrences`.

### Task 3: Evidence service and `/evaluate` endpoint

**Files:**
- Create: `app/Services/ErrorReports/ErrorEvidenceService.php`, `app/Services/ErrorReports/PlainAnswers.php`
- Modify: `app/Http/Controllers/ErrorReportController.php` (add `evaluate`), `routes/web.php` (`POST /error-reports/evaluate` named `error-reports.evaluate`, inside the existing `auth` group, `throttle:30,1`)
- Test: `tests/Feature/ErrorEvidenceServiceTest.php`

**Interfaces:**
- Consumes: Task 2 `ErrorOccurrence`.
- Produces: `ErrorEvidenceService::evaluate(User $user, array $activity, ?string $reference): array` returning `['level'=>'server_confirmed|client_captured|user_described','kind'=>'bug|input_error|permission|session|rate_limit|offline|none','findings'=>string[],'occurrence_id'=>?int,'fingerprint'=>?string,'plain_answer'=>?array{title,body,steps[]},'open_match'=>?array{report_no,affected_count,status}]`. `$activity` = list of events `{t:'route'|'click'|'request'|'js_error', ...}`; request events `{method,path,status,ms,requestId,fields[]}`. Precedence exactly as spec §B (1 server match by reference / buffered requestId / user's occurrence < 15 min; 2 client 5xx/status 0/js_error; 3 422→input_error, 403→permission, 419→session, 429→rate_limit, offline→offline, using `PlainAnswers::for(kind, context)`; 4 none). `open_match` = open/in_progress `error_reports` row with same fingerprint. Endpoint returns that array as JSON.

- [ ] **Step 1: Failing tests:** one test per precedence rung and per non-bug kind (e.g. `test_server_occurrence_for_user_within_15_minutes_is_server_confirmed`, `test_occurrence_older_than_15_minutes_is_ignored`, `test_422_with_fields_is_input_error_listing_fields_in_plain_words`, `test_403_is_permission`, `test_empty_activity_is_user_described`, `test_open_match_returned_for_same_fingerprint`), assert `plain_answer` contains no file path or class name, and the HTTP test posts to `error-reports.evaluate` as a user and gets 200 JSON.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.** Copy for answers extends `ErrorCatalog` wording (reuse its `fixes` for 419/429/offline); input_error maps field names via `Str::headline`.
- [ ] **Step 4: Run; PASS.** **Step 5: Commit** `feat(error-reports): evidence service and evaluate endpoint`.

### Task 4: Gated store, help requests, Me too, reopen, timeline

**Files:**
- Modify: `app/Http/Controllers/ErrorReportController.php` (`store`, new `meToo`, `reopen`), `app/Services/ErrorReportService.php` (new `recordEvent`, `findOpenDuplicate`), `routes/web.php` (`POST /error-reports/{errorReport}/me-too`, `POST /error-reports/{errorReport}/reopen`), `app/Http/Middleware/HandleInertiaRequests.php` only if needed
- Test: `tests/Feature/ErrorReportGateTest.php`; update `ErrorReportControllerTest` fixtures to send `activity` evidence where they expect a bug

**Interfaces:**
- Consumes: Task 3 `ErrorEvidenceService::evaluate`.
- Produces: `store` accepts new `activity` (array, max 20 events, validated shape), `reference`, `kind` (`bug|help_request`). Server re-evaluates evidence itself (never trusts a client-sent level). Rules: `kind=bug` requires level server_confirmed/client_captured, else 422 `{message, plain_answer}` (non-bug kinds → their plain answer); `kind=help_request` allowed always, capped 5 per user per calendar day (422 on 6th). Stored: `evidence_level`, `kind`, `fingerprint`, `occurrence_id`, `activity`. If an open duplicate by fingerprint exists for a bug, no new row: subscribe + `affected_count++` and return `{duplicate:true, report_no}`. `meToo` idempotent via `subscribers()->syncWithoutDetaching`, increments `affected_count` only when newly attached. `reopen` allowed for the reporter on `resolved` rows with `resolution='guidance'`: sets status `open`, `resolution=null`, `kind=help_request` stays, event `reopened`. `ErrorReportService::recordEvent(ErrorReport $r, string $type, ?string $body=null, ?int $actorId=null): ErrorReportEvent`; events written on submit (`received`), verified (`verified` when evidence confirmed), status changes in `update()` (`in_progress`,`resolved`,`reopened`), `guidance_sent`. Existing description rule (≥15 chars, ≥3 words, boilerplate rejection) unchanged.

- [ ] **Step 1: Failing tests:** `test_bug_without_evidence_is_rejected_with_plain_answer`, `test_bug_from_422_activity_is_rejected`, `test_bug_with_server_occurrence_is_stored_server_confirmed`, `test_client_sent_evidence_level_is_ignored`, `test_help_request_without_evidence_is_allowed`, `test_sixth_help_request_in_a_day_is_rejected`, `test_second_user_same_fingerprint_attaches_instead_of_creating`, `test_me_too_is_idempotent`, `test_only_reporter_can_reopen_guidance_resolution`, `test_events_recorded_on_submit_and_resolve`.
- [ ] **Step 2: Run, expect FAIL.** **Step 3: Implement.** **Step 4: Run these + all `ErrorReport*`; PASS.**
- [ ] **Step 5: Commit** `feat(error-reports): evidence gate, help requests, me-too and timeline events`.

### Task 5: Client activity recorder

**Files:**
- Create: `resources/js/Utils/errors/activityBuffer.js` (pure), `resources/js/Composables/useActivityRecorder.js`, `resources/js/Utils/errors/activityBuffer.test.mjs`
- Modify: `resources/js/app.js` (start recorder; Vue `errorHandler`), `resources/js/bootstrap.js` only if the axios interceptor lives there (check)
- Test: `node --test resources/js/Utils/errors/activityBuffer.test.mjs`

**Interfaces:**
- Produces: `createBuffer(max=20)` → `{push(evt), snapshot(): evt[]}`; `sanitizeRequest({method,url,status,ms,requestId,data})` → `{t:'request',method,path,status,ms,requestId,fields[]}` where `path` has no query string and `fields` = keys of `response.data.errors` only; `sanitizeClick(el)` → label from `aria-label`/trimmed `textContent` ≤60 chars, never `value`; `useActivityRecorder()` → `{start(), getActivity()}` (module singleton) wiring axios request/response interceptors (read `x-request-id` response header), Inertia `router.on('navigate'|'invalid'|'error')`, document click (capture), `window.onerror`, `unhandledrejection`.

- [ ] **Step 1: Failing node tests:** buffer caps at 20 and drops oldest; `sanitizeRequest` strips `?token=abc` and drops body; `sanitizeClick` of an `<input value="secret">` returns no value; error event keeps message ≤200 chars.
- [ ] **Step 2: `node --test` expect FAIL.** **Step 3: Implement.** **Step 4: PASS;** `npm run build` in the dev container succeeds. **Step 5: Commit** `feat(error-reports): client activity recorder`.

### Task 6: Guided HelpDrawer and entry points

**Files:**
- Create: `resources/js/Components/Support/HelpDrawer.vue`, `resources/js/Components/Support/AutoCheckList.vue`, `resources/js/Components/Support/ReportTimeline.vue`
- Modify: `resources/js/Components/Errors/ErrorPanel.vue` (open drawer with context+reference instead of `ErrorReportModal`), `resources/js/Layouts/AdminLayout.vue` (lines ~22, 474, 488: swap modal for drawer; keep the topbar `@report-error` event and rename visible label to "Help & Report"), `resources/js/Pages/ErrorReports/My.vue` (timeline + "This didn't help" button → `error-reports.reopen`), `resources/js/Components/ErrorReportModal.vue` (delete after nothing imports it; grep first)
- Test: `tests/Feature/ErrorReportEntryPointsTest.php` (Inertia pages still render, route names resolve); manual browser check.

**Interfaces:**
- Consumes: `useActivityRecorder().getActivity()`, `POST error-reports.evaluate`, `error-reports.store`, `me-too`, `reopen`, Help Center search (existing `/docs` route — find the search/index route name and link, no new backend).
- Produces: `<HelpDrawer :open :prefill :context @close />` (same props as the old modal). Step 1 four choice cards; Step 2 `AutoCheckList` animated checklist from `findings`; Step 3 by `kind` per spec §C (verified/captured bug summary + optional chips + text + screenshot; plain-answer panel with "That solved it"/"I still need help"; how-to → docs link + Software Request link; no-evidence structured form → `kind=help_request`). On `/evaluate` failure → straight to the help-request form. Slide-over right ≥640px, bottom sheet below; focus trap, `Esc` closes, `motion-reduce` respected; screenshot sent as `screenshot_b64` JSON; description validity rule identical to the old modal (15 chars / 3 words).

- [ ] **Step 1: Write the entry-point test** asserting the `error-reports.my` Inertia page renders for a user with a resolved-guidance report and exposes `events` per report (adjust `mapReport` in `ErrorReportService` to include `events`, `kind`, `resolution`, `affected_count`); expect FAIL, implement `mapReport` change, PASS.
- [ ] **Step 2: Build the three components and wire entry points** to the banner's design language (Global Constraints). Specifics:
  - Drawer chrome: `Teleport to="body"`, `z-[8999]`, backdrop `bg-slate-900/40` (no blur), panel slides from the right (`translate-x-full` → 0) with the banner's 200/150ms easing; bottom sheet below `sm`; sticky header and sticky action footer.
  - **Status strip** at the top of the drawer, same anatomy as the banner (solid bar, white text, icon + one sentence + pill button): red "We found a problem on our side" for verified/captured bugs, amber "This one needs a small fix from you" for input/permission/session answers, emerald "Sent — we're on it" after submit, red "No connection" mirror (reuse `useConnectionStatus()` — if offline, Send is disabled and the strip offers the banner's "Retry now" pill).
  - `AutoCheckList` rows animate in one by one (icon swaps spinner → ✓/✗ using the banner's emerald/red; ≤1s total; instant under `prefers-reduced-motion`); its "Connection" row reads live from `useConnectionStatus()`, not a guess.
  - Choice cards: white, `rounded-xl border border-slate-200`, icon chip, one-line title, one-line hint, hover `border-indigo-300`; `ReportTimeline` is a vertical stepper with emerald done / indigo current / slate pending dots.
  - `aria-live="polite"` on the status strip and checklist; keyboard order logical; 44px minimum touch targets on phones.
- [ ] **Step 3: `npm run build`; then in the dev app (Vite preview harness per `reference_ui_preview_without_login`) screenshot desktop + 390px for: choice cards, verified-bug step, input-error answer, success timeline.** Report what was and wasn't click-tested.
- [ ] **Step 4: Commit** components by name: `feat(error-reports): guided help drawer replaces free-text modal`.

### Task 7: MIS list — evidence, kind, affected count

**Files:**
- Modify: `app/Services/ErrorReportService.php` (`filteredQuery` accepts `kind`, `evidence`; `mapReport` adds fields), `app/Http/Controllers/ErrorReportController.php` (`index` passes filters/counts for kind), `resources/js/Pages/ErrorReports/Index.vue`
- Test: `tests/Feature/ErrorReportKindFilterTest.php`

**Interfaces:** `filteredQuery(['kind'=>'bug|help_request'])` filters; Index shows evidence badge (Verified / Captured / Described), kind tabs (Bugs | Help requests), affected-count chip when >1, classification chip when present. Default tab = Bugs.

- [ ] **Step 1: Failing test** `test_kind_filter_splits_bugs_and_help_requests` and `test_legacy_rows_show_as_bugs`. **Step 2–4:** FAIL → implement → PASS (+ existing index/pagination tests). **Step 5: Commit** `feat(error-reports): MIS list shows evidence, kind and affected count`.

---
## Phase 2 — AI triage

### Task 8: Triage service, module resolver, snippet reader

**Files:**
- Create: `app/Services/ErrorReports/ErrorTriageService.php`, `app/Services/ErrorReports/CodeSnippetReader.php`, `app/Services/ErrorReports/ErrorModuleResolver.php`, `app/Jobs/ErrorReports/TriageErrorReportJob.php`, `resources/ai/error-triage-context.md`
- Test: `tests/Unit/ErrorReports/CodeSnippetReaderTest.php`, `tests/Unit/ErrorReports/ErrorTriageNormalizeTest.php`, `tests/Feature/ErrorTriageServiceTest.php`

**Interfaces:**
- Consumes: `DynaBedrockClientFactory::make(['http'=>['timeout'=>60,'connect_timeout'=>5]])->converse(...)` exactly as in `app/Services/SoftwareRequests/TriageService.php` (forced tool `record_error_triage`, `config('services.bedrock.inference_profile_id')`, temperature 0.2, maxTokens 3000), fake client the way existing SWR triage tests do (find in `tests/Feature/SoftwareRequests`).
- Produces: `CodeSnippetReader::forFrames(array $frames, int $max=3, int $context=15): array` of `['file','start','lines'=>string]`, returns nothing for any path not under `app/` or `resources/js/`, any path containing `..`, and any basename/dir matching `.env`, `config`, `storage`, `vendor`, `database`. `ErrorModuleResolver::keyFor(?string $routeName): ?string` (match route-name prefix against `config('atlas-modules')` keys; null if none). `ErrorTriageService::run(ErrorReport $r): ErrorReport` and `normalize(array $raw): array` (public, like SWR) returning keys `classification` (bug|user_error|permission|data_issue|how_to|feature_request|duplicate|cannot_reproduce; default `bug`), `confidence` (default `medium`), `module_key`, `severity` (low|medium|high|critical; default `medium`), `severity_reason`, `summary`, `root_cause`, `suspected_files[]`, `suggested_fix`, `plan[]`, `test_to_add`, `reporter_reply`, `questions[]`, `duplicate_of` (string|null). Write-back inside `DB::transaction` with `lockForUpdate`; skip entirely when status is already `resolved`; failures set `triage_status=failed`, `triage_error`, event `triage_failed`, and `notifyMis`-style alert to managers. Job: `tries 2, timeout 80, backoff 30`, `failed()` marks `triage_status=failed`. System prompt copies the SWR untrusted-data rules and adds: reporter reply must be plain English for non-technical staff, no file paths/class names; never invent files not in the supplied snippets/frames. Same-fingerprint reuse: if a `done` triage for the same fingerprint exists < 7 days, copy `triage`/`plan_md` and skip Bedrock.

- [ ] **Step 1: Failing tests:** snippet reader returns ±15 lines for `app/` and returns `[]` for `.env`, `config/app.php`, `vendor/x.php`, `../.env`, `database/x.php`; `normalize` clamps unknown enums to defaults and truncates lists; service with a fake client stores `triage`, sets `triage_status=done`, builds `plan_md`; service does not overwrite a report resolved mid-call; fingerprint reuse performs zero Bedrock calls; injection text in the description appears only inside the data section of the prompt (assert prompt string contains the system rule and the text is within `<report>` tags).
- [ ] **Step 2: Run, expect FAIL.** **Step 3: Implement.** **Step 4: PASS.** **Step 5: Commit** `feat(error-reports): Bedrock triage service, snippet reader and module resolver`.

### Task 9: Dispatch, severity rules, auto-actions

**Files:**
- Modify: `app/Http/Controllers/ErrorReportController.php` (`store` dispatches job after commit), `app/Services/ErrorReportService.php` (`applyTriageRules`), `app/Services/ErrorReports/ErrorTriageService.php` (call rules after write-back)
- Test: `tests/Feature/ErrorTriageAutoActionsTest.php`

**Interfaces:**
- Produces: `ErrorReportService::applyTriageRules(ErrorReport $r): void` — priority = max(model severity, floor `high` when `evidence_level=server_confirmed` and `module_key` ∈ {`payroll`,`leave`,`class_record`,`scm`,`dtr`} (my call, check real keys in `config/atlas-modules.php`)), +1 level when `affected_count >= 5` (cap `critical`); auto-resolve **only if** `kind=help_request` AND `classification ∈ {how_to,user_error,permission}` AND `confidence=high` AND `reporter_reply` non-empty → `status=resolved`, `resolution='guidance'`, `action_taken=reporter_reply`, `resolved_at=now()`, event `guidance_sent`, `notifyReporter($r,'resolved')`; `classification=duplicate` AND `confidence=high` AND `duplicate_of` resolves to an existing report → set `duplicate_of_id`, subscribe reporter, increment that report's `affected_count`, event `merged`. Anything else leaves the report open.

- [ ] **Step 1: Failing tests:** `test_high_confidence_how_to_help_request_is_auto_resolved_with_reply`, `test_same_classification_on_a_bug_is_never_auto_resolved`, `test_medium_confidence_is_never_auto_resolved`, `test_payroll_server_confirmed_gets_high_priority_floor`, `test_five_affected_bumps_priority`, `test_high_confidence_duplicate_merges_and_subscribes`, `test_store_dispatches_triage_job` (`Queue::fake([TriageErrorReportJob::class])` — not a blanket fake, per project gotcha).
- [ ] **Step 2–4:** FAIL → implement → PASS (+ all `ErrorReport*`, `ErrorTriage*`). **Step 5: Commit** `feat(error-reports): triage dispatch, severity rules and guarded auto-actions`.

### Task 10: MIS sees the analysis

**Files:** Modify `app/Services/ErrorReportService.php` (`mapReport` adds `triage`, `triage_status`, `plan_md`, `duplicate_of`), `resources/js/Pages/ErrorReports/Index.vue` (read-only "AI analysis" section in the detail view: classification + confidence, severity + reason, root cause, suspected files, suggested fix, numbered plan, test to add, draft reply; "analysing…" / "analysis failed" states). Test: extend `ErrorReportKindFilterTest` with `test_map_report_exposes_triage_for_managers`.

- [ ] **Steps:** failing test → implement → PASS → `npm run build` → dev screenshot of the panel using the preview harness → Commit `feat(error-reports): show AI analysis to MIS`.

### Task 11: Full verification (no deploy)

- [ ] Run the whole `ErrorReport*`, `ErrorOccurrence*`, `ErrorEvidence*`, `ErrorTriage*`, `Errors` suites sequentially; list any failure with output (8 pre-existing date-based failures are known — confirm by running the same test on `git stash`/main only if one appears).
- [ ] `npm run build` clean; `node --test` clean.
- [ ] Write the user's click-test list (drawer on 500, on 422, lost connection while open, as non-permitted user, offline; Me too; reopen guidance; MIS Index/analysis) and the owed prod steps (migration runs pre-deploy; no seeder needed; Bedrock profile already configured). Do not push, merge to main, bump version, or deploy.
- [ ] Save a project memory `project_guided_error_reporting_2026-11-02.md` and add its line to `MEMORY.md` and `module_index.md`.
