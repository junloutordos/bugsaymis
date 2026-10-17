# Pisay Quest — NCE Preparation Module (Design Spec)

**Date:** 2026-10-12 · **Status:** Draft for review · **Path:** `/pisay-quest` (same Laravel app)
**Target exam:** NCE 2027 — application closes 2026-11-07, exam **2027-01-30** (source: the live NCE portal config, 2026-10-11).

## 1. Purpose and success criteria

Give Pisay scholar aspirants (mostly Grade 6 pupils, ~11–12 y/o, personal Gmail accounts) a guided, gamified way to prepare for the National Competitive Examination, and give CRC a view of how well they are preparing.

Success means:
1. An aspirant can sign in with Gmail, finish onboarding in under 3 minutes, and start practicing immediately.
2. Every practice answer feeds a per-skill mastery model; the aspirant sees honest progress and a readiness score counting down to the exam.
3. Gamification (XP, streaks, quests, badges, opt-in nickname leaderboard) rewards *consistency and learning*, not speed or cramming.
4. CRC faculty can build and vet an item bank, with Bedrock drafting to cut authoring effort — nothing reaches an aspirant unvetted.
5. Child-data handling is defensible under RA 10173 (Data Privacy Act): consent, minimization, no public real names.

**Non-goals (YAGNI):** replacing the official NCE application portal; collecting LRN, report cards, ID photos or any file uploads from aspirants; payments; native mobile apps; student/staff-account integration; multi-tenant/multi-campus abstraction (see deferred Atlas multitenant plan).

## 2. Approved decisions

| # | Decision |
|---|---|
| 1 | **Hybrid content.** Original CRC-authored bank is the product. An "Official Sample Test" mode using the PSHS System reviewer ships **only after PSHSS grants written permission**; until then it is feature-flagged off and *no item is transcribed from the PDF* (transcription is itself reproduction). |
| 2 | **Authors/vetters: CRC faculty.** Bedrock drafts items; a teacher must approve each before publication. |
| 3 | **Separate External Google OAuth client** (new Google Cloud project, basic scopes only). The staff client stays Internal and untouched. |
| 4 | **Leaderboard:** nickname-only, opt-in, weekly. |
| 5 | **Data scope:** no LRN, no document uploads. |
| 6 | **Name:** Pisay Quest. |
| 7 | **Hosting:** path `/pisay-quest` in the main app (movable to a subdomain later). |

## 3. What the official portal and reviewer tell us (inputs, not requirements)

- NCE portal application fields: LRN, preferred campus, name, birth date, sex, contact, PSGC address, school + Math/Science grades, report card/ID uploads, parent eligibility questions, online-pilot consent, privacy + accuracy certification. We deliberately collect only a subset (§5.2).
- Reviewer (2024) structure — four tests, A–E choices, with answer key: **I Quantitative Ability (20)**, **II Verbal Aptitude (30)**, **III Scientific Ability (20)**, **IV Abstract Reasoning (20)**; described as a four-hour aptitude test of higher-order thinking. Many items are figure-based.
- **Unverified:** the real exam's item count per test and per-section time limits. Mock-exam parameters are therefore admin-configurable, defaulting to the reviewer's proportions, and labelled "practice simulation" — never "the real format".

## 4. Architecture

### 4.1 Isolation
- New auth guard **`aspirant`** (session driver, provider → `App\Models\PisayQuest\Aspirant`, table `pq_aspirants`). Aspirants never get a `users` row and hold no roles/permissions — consistent with the existing rule that non-staff Google identities must not become `users`.
- Routes in a dedicated group: prefix `pisay-quest`, name prefix `pq.`, middleware alias `pq.aspirant` (= `auth:aspirant` + active-status check). Staff admin routes under `pisay-quest/admin` use the normal `web` guard + `permission:pq.*`.
- Own layout `resources/js/Layouts/PisayQuestLayout.vue`; own Vue pages under `resources/js/Pages/PisayQuest/`. Controllers `App\Http\Controllers\PisayQuest\*`, services `App\Services\PisayQuest\*`, models `App\Models\PisayQuest\*`.
- **Verify in Phase 1:** `HandleInertiaRequests` shared props and any global middleware must behave when the `web` user is null but the `aspirant` guard is authenticated (no staff nav, no permission arrays, no crash). Add a test that an aspirant session gets 403/redirect on every staff route group.

### 4.2 Authentication flow
1. `GET /pisay-quest` → landing + "Continue with Google".
2. `GET /pisay-quest/auth/google` → Socialite provider built from **`config('services.pisay_quest_google')`** via `Socialite::buildProvider(GoogleProvider::class, …)` — own client id/secret/redirect, **no `hd` hint**. (`services.google` is not touched.)
3. `GET /pisay-quest/auth/google/callback` (its own route; the shared staff callback is not reused). Require `email_verified`; look up by Google `sub` (fallback email); create `pq_aspirants` row in `onboarding` status; `Auth::guard('aspirant')->login()`; regenerate session.
4. Throttle `20,1` on both routes (matches existing Google routes).
- `@crc.pshs.edu.ph` accounts are not blocked (harmless; useful for testing) but get an aspirant record only, never staff access.

### 4.3 Data model (all new tables → additive, blue-green safe)

Prefix `pq_`; no `SoftDeletes`; status columns per project convention.

| Table | Key columns |
|---|---|
| `pq_aspirants` | `google_sub` UNIQUE, `email` UNIQUE, `first_name`, `middle_name`, `last_name`, `nickname` UNIQUE, `avatar_key` (preset id), `birth_date`, `sex`, `contact_number`, `guardian_name`, `guardian_relationship`, `guardian_contact`, PSGC `region/province/city/barangay` codes + names, `school_name`, `school_city_code`, `grade_level`, `preferred_campus`, `consent_version`, `consent_at`, `leaderboard_opt_in`, `xp_total`, `level`, `streak_current`, `streak_longest`, `streak_freezes`, `last_active_date`, `status` (onboarding/active/inactive), `last_login_at` |
| `pq_skills` | `area` (quantitative/verbal/scientific/abstract), `code` UNIQUE, `name`, `description`, `sort` |
| `pq_items` | `area`, `skill_id`, `stem` (HTML + KaTeX `$…$`), `figure_key` (S3 key, nullable), `correct_label`, `explanation`, `difficulty` (1–3), `status` (draft/in_review/published/retired), `source` (original/ai_draft/official), `author_id` (users), `reviewer_id`, `reviewed_at`, `ai_model`, `times_seen`, `times_correct`, `report_count`, `version` |
| `pq_item_options` | `item_id`, `label` (A–E), `text`, `figure_key` |
| `pq_attempts` | `aspirant_id`, `mode` (diagnostic/drill/section/mock/daily/review), `area` nullable, `time_limit_sec`, `started_at`, `submitted_at`, `score`, `total`, `status` |
| `pq_attempt_items` | `attempt_id`, `item_id`, `item_version`, `chosen_label`, `is_correct`, `time_ms`, `flagged` |
| `pq_skill_mastery` | `aspirant_id`+`skill_id` UNIQUE, `mastery` (0–100), `attempts`, `correct`, `box` (1–5), `last_seen_at`, `next_review_at` |
| `pq_xp_events` | `aspirant_id`, `type`, `xp`, `ref_type/ref_id`, `created_at` (append-only ledger; `xp_total` is a cache) |
| `pq_badges` / `pq_aspirant_badges` | badge definitions seeded from code; award rows with `awarded_at` |
| `pq_quests` | `aspirant_id`, `quest_date`, `type`, `target`, `progress`, `completed_at` |
| `pq_item_reports` | `item_id`, `aspirant_id`, `reason`, `note`, `status` — the quality feedback loop |
| `pq_settings` | key/value: exam date, mock parameters, official-reviewer flag + permission reference, consent text version |

Item and attempt rows store `item_version`; editing a published item bumps `version` so historical attempts stay interpretable.

### 4.4 Figures and media
- Items and options can carry figures (essential for Abstract Reasoning). Staff upload via **base64 data URI in a JSON body** (Cloudflare WAF rule), written with `Storage::disk('s3')` under `pisay-quest/items/…`.
- Served through an authenticated proxy `GET /pisay-quest/media/{fileId}` (`fileId = 's3.' . base64url($key)`), allowing an aspirant session or a staff session; long-lived cache headers keyed by key. Never a direct S3 URL.
- Math: reuse `resources/js/Components/MathContent.vue` (DOMPurify + KaTeX) for every stem/option/explanation. Figures that are generated diagrams should be SVG where possible.

## 5. Aspirant experience

### 5.1 Navigation
Dashboard · Quest Map (practice) · Mock Exams · My Progress · Mistake Review · Leaderboard (if opted in) · Profile.

### 5.2 Onboarding (single page, 3 short steps)
1. **About you:** first/middle/last name, birth date, sex, contact number, nickname (validated + profanity-filtered, unique), avatar preset.
2. **Where you are:** PSGC address via the existing `AddressPicker.vue` (public `api/psgc/*` endpoints already unauthenticated); school name (free text) + school city (PSGC); grade level; preferred campus.
3. **Parent/guardian & consent:** guardian name, relationship, contact; privacy notice (versioned) with the checkbox "I am the parent/guardian, or my parent/guardian allows me to use Pisay Quest"; leaderboard opt-in as a *separate, default-off* checkbox.

School directory: v1 uses free-text school name + PSGC city. Importing the DepEd school masterlist for a dropdown is deferred (no such table exists today).

### 5.3 Learning loop
- **Diagnostic** (first run, ~20 items across 4 areas, untimed) seeds `pq_skill_mastery` and the first study plan.
- **Skill drill:** 5–10 items from one skill, immediate feedback + explanation, no timer. Item selection weights low-mastery skills and due review items, avoids items seen in the last 7 days, and ramps difficulty with mastery.
- **Timed section / Mock exam:** configurable section counts and time limits, answers sealed until submit, flag-for-review, full result breakdown by skill.
- **Daily challenge** (small fixed set) and **Mistake Review** (Leitner boxes: wrong → box 1, each correct moves up; due items surface automatically).
- Every item has a "Report a problem" action → `pq_item_reports`.

### 5.4 Mastery and readiness (deliberately simple, explainable)
- Per skill: `mastery` is a difficulty-weighted exponential moving average of recent correctness (window ≈ last 10 answers), shown as 0–100 with a 5-level label. Skills with < 5 attempts show "Not enough data" rather than a number.
- **Readiness score** = coverage-adjusted weighted mean of area mastery, blended with the most recent mock results once ≥ 1 mock exists. Shown with a plain-language band, never as a prediction of passing — copy must say it is a practice indicator.
- Also tracked and shown: accuracy, items answered, average time/item vs. target, weakest 3 skills, 14-day activity.

### 5.5 Gamification (rewards consistency, avoids pressure)
- **Realms** (Quest Map theming): Number Peak (Quantitative) · Word Forest (Verbal) · Lab Valley (Scientific) · Pattern Maze (Abstract). Each skill is a node; mastery fills the node.
- **XP:** +10 correct, +4 incorrect-but-reviewed (reading the explanation), +25 finishing a drill, +100 finishing a mock, +30 daily quest. **No XP for speed.** XP ledger is append-only.
- **Levels:** fixed thresholds; level-up toast.
- **Streak:** a day counts with ≥ 5 completed items. Up to 2 streak freezes, earned from the weekly quest.
- **Quests:** 3 per day (e.g., "answer 10 items", "review 5 mistakes", "improve your weakest skill").
- **Badges:** milestone-based (first diagnostic, 7-day streak, skill mastered, mock completed, 100 mistakes cleared).
- **Leaderboard:** weekly XP, opt-in only, shows nickname + preset avatar + level; top 20 plus the viewer's own rank. Admin can rename/hide a nickname. No real names, schools or locations are ever shown to other aspirants.
- No loss-aversion dark patterns (no "you'll lose everything" push, no purchasable boosts).

### 5.6 Visual direction
Premium, minimal, indigo-dominant (per project UI preferences); status colors only for real status; no gradient-text, glass badges or blob glows. Mobile-first at phone width with a 44px touch target floor. Reading level suited to Grade 6.

## 6. Faculty / admin experience (`pisay-quest/admin`, `web` guard)

- **Item bank:** list/filter by area, skill, difficulty, status, source; create/edit with live KaTeX preview; figure upload (base64 JSON); options A–E with a single correct label.
- **Review queue:** draft → in_review → published / sent back / retired. Publishing requires `pq.items.review`; an author cannot self-approve their own item.
- **AI drafting:** pick area + skill + difficulty + count → queued job calls Bedrock (follow `app/Services/SoftwareRequests/TriageService.php` / `app/Services/Meetings/MeetingLlmClient.php`; model via `config('services.bedrock')`) → items land as `status=draft, source=ai_draft` with explanation and `ai_model`. Scope: **text-based Quantitative, Verbal and Scientific items only.** Abstract Reasoning is figure-based and is authored by teachers; AI is not trusted to produce valid figure puzzles.
- **Quality loop:** an item auto-returns to `in_review` when `report_count ≥ 3`, or when it has ≥ 30 attempts and a correct rate < 15% (probable miskey). Item analytics show correct rate and mean time.
- **Cohort analytics:** active aspirants, practice volume, mastery heat-map by skill, mock score distribution, weakest skills overall. Aspirant list with privacy-limited fields.
- **Settings:** exam date, mock parameters, official-reviewer flag (cannot be enabled without recording the written-permission reference), consent-text version.
- **Permissions** (seeder required before sidebar shows them): `pq.items.manage`, `pq.items.review`, `pq.ai.generate`, `pq.aspirants.view`, `pq.analytics.view`, `pq.settings.manage`. Add a sidebar group in `resources/js/Layouts/navigation.js` (auto-sorted per existing convention).

## 7. Privacy, security and compliance

- **Minors:** versioned privacy notice + guardian consent captured and timestamped (`consent_version`, `consent_at`, guardian fields). Aspirant cannot reach practice until consent is recorded.
- **Minimization:** no LRN, no document/photo uploads, no precise location. Address kept at barangay level; contact number optional if policy prefers (decision flagged §10).
- **Self-service deletion/export** on Profile; admin deletion on request. **Retention:** anonymize inactive aspirants 6 months after the exam date (configurable), keeping aggregate item statistics.
- **Authorization:** aspirant can only read their own attempts/mastery; item `correct_label` and `explanation` are never sent to the client for an unsubmitted attempt (answers graded server-side; drill feedback returns per-answer after submission).
- **Abuse controls:** throttles on auth, answer submission and item reports; nickname moderation; server-side attempt timers (client timer is advisory).
- **No file uploads from aspirants** → no multipart/WAF exposure; all staff uploads are base64 JSON.
- **Copyright:** official reviewer content stays out of the bank until written PSHSS permission is on file; AI-drafted and faculty items are original. Do not paste official items into AI prompts as exemplars before permission.
- Audit log entries for staff publish/retire/setting changes using the existing audit mechanism.

## 8. Operations and deployment

- All migrations are new tables → backward-compatible for blue-green; `down()` provided; seeders for skills, badges and permissions.
- **Config/secrets (user action):** create the External OAuth client; add SSM `/crcmis/prod/PISAY_QUEST_GOOGLE_CLIENT_ID`, `…_CLIENT_SECRET`, `…_REDIRECT_URI` and inject through the live ECS task definition (deploy.yml clones the live task def, so new secrets must be added there once). Claude is blocked from SSM/task-def writes — supply `!` commands. Copy the secret from the downloaded client JSON, never the clipboard.
- Dev: no Google credentials in dev `.env`; verification uses mocked Socialite in tests and the existing "UI preview without login" technique for screenshots. Never forge a session.
- Consent screen: keep app name/branding minimal; adding a logo may trigger Google brand verification.
- Cloudflare WAF note: if the aspirant surge triggers rate limits, add a rule exception for `/pisay-quest/*` only after reviewing.
- Do **not** bump the app version for hotfixes during rollout (a bump re-emails all employees); the module itself ships with a normal changelog entry.

## 9. Phasing and testing

| Phase | Scope | Gate |
|---|---|---|
| 0 | Skill taxonomy, consent text, OAuth client, PSHSS permission request sent | Taxonomy + consent reviewed |
| 1 | Guard, Google flow, onboarding, consent, dashboard shell, staff-route isolation tests | Aspirant can sign in and onboard |
| 2 | Item bank + admin editor, review queue, figure proxy, drills + explanations, AI drafting, seed content | ≥ 200 vetted items (≥ 50/area) |
| 3 | Mastery, readiness, diagnostic, study plan, XP/streak/quests/badges | MVP — target live before **2026-11-07** |
| 4 | Mock exams, Mistake Review, leaderboard, cohort analytics, official-reviewer mode (if permitted) | Before ~Dec 2026 |

Testing: PHPUnit feature tests for guard isolation, consent gate, grading (no answer leakage), mastery/XP/streak math, review-queue transitions and the quality auto-return rule; Vue components checked in browser via the preview technique. Respect shared `bugsaymis_test` contention (no DDL in tests, poll before retrying).

## 10. Risks and open items

1. **Faculty vetting capacity is the critical path.** 200 vetted items by early November needs real teacher hours; AI drafting reduces authoring, not review. *Needs a named CID owner.*
2. **Unverified exam facts** (item counts/time limits) — mock defaults are assumptions; confirm with the Admissions Office or the published exam guide.
3. **PSHSS permission** may be refused or slow — design does not depend on it.
4. **Google test-user/consent behavior** for an External app with basic scopes: confirm in the console that no verification gate blocks general Gmail sign-in before launch.
5. **Under-13 Gmail accounts:** many Grade 6 pupils will use a parent's account; consent copy should address this.
6. **Shared Inertia props / global middleware** must be audited for the aspirant guard (§4.1).
7. **Contact number** — keep required or make optional (collected for guardian follow-up only)? Default: optional.
8. **School directory** import deferred; free-text school gives noisy analytics — acceptable for v1.
