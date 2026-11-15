# Dyna Phase 3 — Proactive Briefing Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Dyna tells each person what needs their attention when they start the day (pending approvals, DTR due, today's calendar), without being asked, and each person can turn it off.

**Architecture:** A deterministic `DynaBriefing` service gathers "signals" from existing services (no model call, so no cost). A small web endpoint returns them; the launcher shows a dot when today's briefing is unseen, and the panel's empty state shows the briefing card. Per-user preference and "seen today" live on `dyna_user_settings`.

**Tech Stack:** Laravel 12, Vue 3, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-11-15-dyna-web-assistant-design.md` (Phase 3: proactive Dyna; per-user opt-out; reuses attention data; NOT a model call).

## Global Constraints
- Employees with Dyna access only (`dyna.access` middleware). Each signal is about the person themself or what they are already allowed to see (approvals inbox is scoped by the user; DTR and calendar are their own).
- A failing signal source must never break the briefing or the page: each collector is isolated.
- No LLM call, no new external service. Additive migration with `down()`.
- Dates in Philippine locale; greeting by Asia/Manila time. No push/email in this phase (in-app only).
- Plain JS Vue, Atlas visual language. Stage by path, branch `devoct2026`, no push/deploy.

## Review Focus
- Someone with nothing pending gets no briefing (no empty "Good morning" noise, no dot).
- Opted-out person gets no signals and no dot.
- A signal source that throws is skipped, the others still show.
- "Seen" resets each calendar day (Asia/Manila), not every 24 hours.
- A person who loses Dyna access mid-day gets nothing (middleware).
- DTR "due" wording for overdue vs due soon.

---

### Task 1: `DynaBriefing` service and preferences schema

**Files:** Create `database/migrations/2026_11_15_130000_add_briefing_columns_to_dyna_user_settings.php` (`briefing_enabled` boolean default true, `briefing_seen_on` date nullable, after `confirm_mode`), `app/Services/Atlas/Dyna/DynaBriefing.php`; modify `app/Models/Atlas/DynaUserSetting.php` (fillable + casts); test `tests/Feature/Atlas/Dyna/DynaBriefingTest.php`.

**Interfaces:**
- `DynaBriefing::for(User $user): array{greeting:string, signals:array<int,array{key:string,text:string,url:?string,label:?string}>}`
- Signals, in this order: `approvals` (`ApprovalInboxService::totalPendingCount() > 0`: "You have N item(s) waiting for your approval.", url `route('approvals.inbox')`, label "Open approvals"), `dtr` (`DtrSubmissionService::nextPeriod()` exists and `dueDate()` is within 3 days or past: "Your DTR for <Month YYYY> is due on <date>." / "…is overdue since <date>.", url `route('hr.dtr.index')` if it exists), `calendar` (`PersonalCalendarService::inRange()` for today > 0: "You have N event(s) today, starting with <title> at <time>.", url `route('calendar.index')`).
- `greeting`: "Good morning|afternoon|evening, <first name>." by Asia/Manila hour (before 12, before 18, else).
- `DynaBriefing::visibleTo(User): bool` — true when the person has not opted out, there is at least one signal, and `briefing_seen_on` is not today (Asia/Manila).

- [ ] **Step 1: Failing tests:** no signals → empty and `visibleTo` false; approvals signal text + singular/plural; DTR overdue vs due-soon wording; calendar signal; a collector that throws (mock `ApprovalInboxService` via container) is skipped and others remain; opt-out hides; `briefing_seen_on` today hides but yesterday shows; greeting by hour (`travelTo`).
- [ ] **Step 2:** Run `--filter=DynaBriefingTest` → FAIL. Implement. Run → PASS.
- [ ] **Step 3:** Commit `feat(dyna): daily briefing signals`.

### Task 2: Endpoints

**Files:** Modify `app/Http/Controllers/DynaWebController.php` (`briefing`, `briefingSeen`, `preferences`), `routes/web.php` (in the `dyna.web.` group: `GET /briefing`, `POST /briefing/seen`, `PATCH /preferences`); test `tests/Feature/Atlas/Dyna/DynaBriefingEndpointsTest.php`.

**Interfaces:** `GET /dyna/briefing` → `{visible:bool, greeting, signals[]}` (signals empty when not visible); `POST /dyna/briefing/seen` → sets `briefing_seen_on` = today, `{ok:true}`; `PATCH /dyna/preferences` `{briefing_enabled:boolean}` → `{briefing_enabled}`. Users without access get 403 (middleware).

- [ ] **Step 1: Failing tests:** non-access employee 403; visible briefing returns signals; seen then not visible; opt-out persists and hides; opting back in shows again; validation of `briefing_enabled`.
- [ ] **Step 2:** FAIL → implement → PASS. Commit `feat(dyna): briefing endpoints`.

### Task 3: UI

**Files:** Create `resources/js/Components/Dyna/DynaBriefingCard.vue`; modify `resources/js/Composables/useDynaChat.js` (module-level `briefing` ref, `loadBriefing()`, `markBriefingSeen()`, `setBriefingEnabled()`), `DynaLauncher.vue` (dot when `briefing.visible`; loads once per page session via `sessionStorage` key `dyna-briefing-<date>`), `DynaChat.vue` (card above the suggestions in the empty state; opening the panel marks it seen).

- [ ] **Step 1:** Build the card: greeting, one row per signal with its action button (`router.visit`), a quiet "Turn off daily briefing" link. Nothing renders when not visible.
- [ ] **Step 2:** Launcher dot (small indigo dot, `aria-label` mentions the briefing); loading is best-effort and silent on failure.
- [ ] **Step 3:** Build, preview with fixtures at desktop and phone width, `check:confirms`. Help article task "Your daily briefing" in `dyna-assistant`. Commit `feat(dyna): briefing card and launcher dot`.

### Task 4: Verification
- [ ] Run `tests/Feature/Atlas/Dyna`, `HelpCenterTest` (only the known pre-existing failure allowed), build, `check:confirms`. Report: nothing pushed, click-test owed (real morning login, DTR due wording against a real period).
