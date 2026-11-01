# Guided Error Reporting with Evidence Gate and AI Triage — Design

Date: 2026-11-02 · Status: approved by Junlou (chat, 2026-11-02) · Scope: Phase 1 + 2 (Phases 3–4 outlined)

## Intent and why
The in-page "Report an Error" modal is a free-text form. Users file reports for input mistakes, missing permissions and "how do I" questions, so MIS spends time on tickets that contain no bug and no detail. The server never records the exceptions users see (the `ERR-yymmdd-XXXXX` reference is only written to the log), so a report cannot be checked against reality. Goal: only genuine bugs reach the bug queue, everything else is answered or routed automatically in plain language, and real bugs arrive already triaged with a suggested fix and plan — the way Software Requests already do.

## Goals
- A report can be filed as a **bug** only when there is evidence (server-recorded exception, captured client error, failed 5xx/network request).
- Non-bug situations (validation, 403, 419, 429, offline, how-to, missing access) get a plain-language answer instead of a ticket.
- Duplicates are grouped by fingerprint; users tap "Me too" instead of filing again.
- Each bug report is AI-triaged (classification, severity, root-cause hypothesis, suggested files, fix plan, test to add, reply draft) via Bedrock, mirroring `TriageService` for Software Requests.
- Premium, simple UI for non-technical users: slide-over drawer (bottom sheet on phones), big choice cards, live auto-check checklist, status timeline.

## Non-goals
- AI never changes code, data, or status of anything except its own triage fields and (high confidence guidance only) the auto-reply.
- No Filipino/Bisaya UI in Phases 1–2 (English first; Phase 4).
- No annotated/auto screenshots (Phase 4). Existing user-uploaded screenshot stays.
- No Claude Code pickup queue for bugs (Phase 3).
- No change to the 4xx handling already decided in the unified error experience (4xx stay with each page's own UI).

## Anti-goals (failure even if it "works")
- A real bug user is blocked with no path to MIS. Every flow ends with a way to reach MIS.
- Typed values / PII captured by the recorder or sent to Bedrock beyond the stated limits.
- Reporter-visible stack traces, SQL, file paths.
- A prompt-injected report steering the AI.

## Decisions (user-approved)
1. Reports with no evidence are allowed as a **Help Request** lane (low priority, AI-first), not hard-blocked.
2. ~30 lines of `app/` source around the top failing frames may be sent to Bedrock (never `.env`, `config/`, `storage/`, `vendor/`).
3. The AI may auto-answer and close high-confidence guidance cases; reporter gets a one-tap "This didn't help" reopen.
4. English only first.

## Design

### A. Evidence capture
- **Request ID:** middleware sets `X-Request-Id` (uuid) on every web request/response, shares it via `Log::withContext`.
- **`error_occurrences` table** (new): `id, reference (unique, ERR-yymmdd-XXXXX), request_id, user_id null, status, exception_class, message (trimmed 500), frames json (top 5 app frames: file, line, function; app/ only), route_name, url_path (no query values), fingerprint (sha1 of class|file:line|route_name), created_at (indexed with user_id)`. Written by `ErrorRenderer` for 5xx only, in try/catch (must never throw; skipped if DB is the failure). Retention: 90 days, pruned by a scheduled command.
- **Client recorder** (`Composables/useActivityRecorder.js`, started once in `app.js`): ring buffer of 20 events — route changes, click target label (aria-label/visible text trimmed 60 chars, never input values), request `{method, path, status, ms, requestId, validationFields[]}` via axios + Inertia events, `window.onerror`, `unhandledrejection`, Vue `app.config.errorHandler`. No payload bodies, no query values, no form values. Sent only when the user submits.

### B. Evidence evaluation (`ErrorEvidenceService`)
Input: recorder buffer, optional `reference`, user, now. Output `{level, kind, findings[], occurrence_id?, plain_answer?}`.
Order of precedence:
1. `reference` or any buffered `requestId` matches an `error_occurrences` row, **or** an occurrence exists for this `user_id` within the last 15 minutes → `server_confirmed` (verified bug).
2. Buffer contains a 5xx/status-0 request or JS error/unhandled rejection → `client_captured`.
3. Buffer contains 422 → `kind=input_error`, `plain_answer` lists the field messages in plain words. 403 → `permission` (shows needed access via a lookup of the route's permission and who grants it, falling back to "ask your Division Chief / HR"). 419 → "session expired, reload". 429 → "too many tries, wait a minute". Offline → "connection lost".
4. Otherwise `user_described` (no evidence).
Gate: `bug` submission accepted only for `server_confirmed` / `client_captured`. `user_described` is accepted only as `help_request`. `input_error`/`permission`/419/429/offline cannot be filed as a bug (server returns 422 with the plain answer); the drawer still offers "I still need help" → help request.

### C. Guided drawer (`Components/Support/HelpDrawer.vue`, replaces modal entry points)
Step 1 cards: "I got an error / the page broke", "I don't know how to do something", "I can't see a page or button", "My data is wrong". Step 2 runs the auto-check (animated checklist of the findings above, ≤1s, via `POST /error-reports/evaluate`). Step 3 by outcome:
- Verified/captured bug → summary of what was found + optional "what were you trying to do" (chips + text, optional) + optional screenshot → Send. If a fingerprint match is open: show "N people hit this — ERR-… is being worked on" with **Me too** (adds reporter to `error_report_subscribers`, increments `affected_count`).
- Input/permission/session/etc. → the plain-language answer + "That solved it" / "I still need help".
- How-to → Help Center search results (existing `/docs` guides) + AI answer (Phase 2); fallback "Request a feature" link to Software Requests.
- No evidence → structured form (what did you click, what did you expect, what happened; description rule unchanged: ≥15 chars, ≥3 words) → Help Request.
Success state shows reference + status timeline. `ErrorPanel` "Report this" opens the drawer with the panel's context/reference (replaces the modal). Mobile: bottom sheet. Existing token styles (indigo, Atlas blue), Heroicons, `motion-reduce` honored; follow `feedback_ui_design_no_ai_slop` (no gradients/glass).
Fail-safe: if `/evaluate` fails, drawer falls back to the no-evidence help-request form (never blocks).

### D. Data model (additive, blue-green safe)
`error_reports` new nullable columns: `evidence_level` (server_confirmed|client_captured|user_described), `kind` (bug|help_request) default bug for old rows, `classification`, `fingerprint` (indexed), `occurrence_id`, `duplicate_of_id`, `affected_count` default 1, `triage` json, `triage_status`, `triage_error`, `triaged_at`, `plan_md`, `activity` json (recorder buffer). New tables: `error_occurrences`, `error_report_subscribers (error_report_id, user_id)`, `error_report_events (id, error_report_id, type, body, actor_id null, created_at)` for the timeline. Old code ignores all of it.

### E. AI triage (Phase 2)
- `TriageErrorReportJob` (tries 2, timeout 80, backoff 30 — same queue constraints as SWR) → `ErrorTriageService::run()` with `DynaBedrockClientFactory`, forced tool `record_error_triage`, temperature 0.2, `lockForUpdate` re-read before write-back, skip if status already `resolved`.
- Dispatch on every stored report **and** for each help request.
- Prompt context: system prompt (untrusted-data rule copied from SWR), `resources/ai/error-triage-context.md` (module overview + module-key list from `config/atlas-modules.php`), report fields, evidence findings, occurrence (class, message, trimmed frames), code snippets (±15 lines for the top 3 app frames; path allow-list `app/`, `resources/js/`; hard-denies `.env`, `config/`, `storage/`, `vendor/`, `database/`), reporter role, up to 5 recent same-fingerprint/same-module reports.
- Tool schema: `classification` (bug|user_error|permission|data_issue|how_to|feature_request|duplicate|cannot_reproduce), `confidence` low|medium|high, `module_key`, `severity` low|medium|high|critical with `severity_reason`, `summary`, `root_cause`, `suspected_files[]`, `suggested_fix`, `plan[]`, `test_to_add`, `reporter_reply` (plain English, no jargon), `questions[]`, `duplicate_of` (report_no|null). `normalize()` clamps like `TriageService::normalize`.
- Server-side post-rules (not model-trusted): priority = max(model severity, module floor — payroll/grades/leave/class-record ≥ high when `server_confirmed`) and bumped one level when `affected_count ≥ 5`.
- **Auto-actions:** `how_to|user_error|permission` at `high` confidence on a `help_request` → send `reporter_reply` as the resolution (`status=resolved`, `resolution=guidance`, event + in-app/email via existing `notifyReporter`), with reopen. `duplicate` at high confidence → set `duplicate_of_id`, subscribe reporter, bump `affected_count`. Everything else → stays open for MIS with the analysis shown. Triage failure → `triage_status=failed`, MIS notified (same pattern as SWR); report is never lost.
- Cost control: reuse triage for same-fingerprint reports (copy plan, skip Bedrock when a done triage with same fingerprint exists < 7 days); per-user cap 5 help requests/day.

### F. Reporter experience
`My.vue` shows the timeline (Received → Verified → Being fixed → Fixed) from `error_report_events` and "This didn't help" on guidance resolutions. Existing reporter mails reused.

### G. MIS side (minimal in Phases 1–2)
`ErrorReports/Index.vue`: add evidence badge, kind filter (Bugs / Help requests), affected count, classification chip. Detail shows AI analysis read-only. Full review UX = Phase 3.

## Constraints
Laravel 12/Inertia/Vue plain JS; JSON + base64 only (no multipart); S3 `disk('s3')` for screenshots (unchanged); mPDF untouched; migrations additive; permissions: reuse `error-reports.manage`; evaluate/store endpoints auth-only like today with `throttle:30,1`.

## Left to the builder
Exact copy for plain-language answers (catalogue keyed by `ErrorCatalog` codes — extend it, don't duplicate), card icons, how the route→permission lookup is implemented, test fixtures. Builder calls (marked as mine): occurrence retention 90 days; 15-minute window; 5/day help-request cap; module severity floor list.

## Testing
PHPUnit: evidence precedence, gate rejects bug without evidence, occurrence written on 500 and never throws, fingerprint grouping + Me too, triage normalize, lock/skip-if-resolved, auto-resolve only at high confidence on help requests, severity post-rules, snippet allow/deny list, prompt-injection text treated as data. Node `--test` for recorder (no values captured). Existing `ErrorReport*Test` must keep passing. Browser click-test owed (dev login is Google-only).

## Phasing
P1 evidence + gate + drawer + dedupe (no AI) · P2 AI triage + auto-actions · P3 MIS review UI, metrics, Claude Code pickup · P4 Filipino toggle, annotated screenshots, Help Center cross-links.
