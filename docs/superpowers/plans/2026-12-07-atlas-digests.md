# Atlas Digests Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Send each staff member a personalized, premium email digest (daily, weekly, monthly, quarterly, annual) built from reusable section blocks, with admin Studio and per-user preferences.

**Architecture:** Digest types (DB rows) list block keys. A scheduler command creates one idempotent edition per (type, period), then queues one `bulk` job per recipient; the job builds blocks for that user, skips if all empty, renders one shared Atlas Blue Blade email. Preferences extend the existing notification-preference system.

**Tech Stack:** Laravel 12, PHP 8.4, Inertia 2 + Vue 3 (plain JS), Tailwind 3, MySQL 8, database queue, SES relay.

**Spec:** `docs/superpowers/specs/2026-12-07-newsletter-digests-design.md`

## Global Constraints
- Staff only: recipients come from `User::employees()` (scope in `app/Models/User.php:490`) with `status <> 'inactive'`, and are further gated by `isSelfServiceEligible()`.
- Migrations additive only (new tables), file format `YYYY_MM_DD_HHMMSS_description.php`, always a `down()`.
- Queue name `bulk`; jobs `tries=3`, `backoff [60,300]`, `timeout=120` (same as `app/Jobs/SendAnnouncementEmail.php`).
- Times Asia/Manila. Send times: daily 07:00 weekdays; weekly Monday 07:00; monthly 1st 07:30; quarterly first day after a school-year quarter closes 08:00; annual day after school year ends 08:00.
- Periods: daily = previous day; weekly = previous Mon–Sun; monthly = previous calendar month; annual = school year just ended (`school_years.start_date`..`end_date`); quarterly = consecutive 3-month blocks counted from the school year's `start_date`.
- Email bodies: counts and titles only. No student PII, no salary/payroll figures, no leave reasons.
- Default subscriptions: weekly, monthly, quarterly, annual on; daily off. Absent subscription row = that default.
- Every type starts `rollout_mode = owner_only` (recipient set is only the owner account, configured by `config('digests.owner_email')`, env `DIGEST_OWNER_EMAIL`).
- Never send an empty digest (all blocks `null` => delivery `skipped`, `skip_reason = 'empty'`).
- Campus snapshot block: Director, division chiefs (users that are `Division::division_chief_id`), Administrator.
- No Blade pages except the email view; Studio and preferences are Inertia + Vue (`<script setup>`, JS, no TypeScript). No multipart requests.
- Tests: `Mail::fake()` / `Queue::fake()` always; run phpunit one process at a time on the private scratch DB (see memory `test_run_recipe`). Dev `.env` sends real mail, so never send without the fake or `MAIL_MAILER=log`.
- Stage commits by file path; never `git add -A`. Do not deploy.

## Review Focus
- User with zero data in every block: delivery is `skipped(empty)`, no mail queued.
- Same edition dispatched twice (scheduler overlap or manual re-run): no second edition, no second email per user.
- Job retry after a successful send: no duplicate email (delivery already `sent`).
- A block throws: other blocks still render; digest still sends if any block has data.
- Year/quarter boundaries: week spanning New Year, 31 Dec to 1 Jan monthly close, school year not yet defined or ended earlier than expected (no crash, edition simply not created).
- Suspended, inactive, no-email, or unsubscribed user never receives mail; unsubscribe link with tampered signature returns 403 and changes nothing.

---

## File Structure
Create:
- `config/digests.php` — owner email, stagger seconds, type defaults, block registry.
- `database/migrations/2026_12_08_100000_create_digest_tables.php` — four tables.
- `database/seeders/DigestSeeder.php` — five default `digest_types`.
- `database/seeders/NewsletterPermissionSeeder.php` — `newsletter.manage`, `newsletter.view`.
- `app/Models/Digest/{DigestType,DigestEdition,DigestDelivery,DigestSubscription}.php`.
- `app/Services/Digest/DigestPeriod.php`, `PeriodResolver.php`, `Blocks/DigestBlock.php` (interface) + one class per block, `BlockRegistry.php`, `DigestAudience.php`, `DigestComposer.php`, `DigestDispatcher.php`, `DigestUnsubscribeLinks.php`.
- `app/Jobs/SendDigestEmail.php`, `app/Mail/DigestMail.php`, `app/Console/Commands/DispatchDigests.php`.
- `resources/views/emails/digest.blade.php`, `resources/views/emails/digest/blocks/*.blade.php`, `digest.txt.blade.php` (plain text).
- `app/Http/Controllers/Administration/NewsletterController.php`, `app/Http/Controllers/DigestPreferenceController.php`, `app/Http/Controllers/DigestPublicController.php`.
- `resources/js/Pages/Administration/Newsletter/{Index,Edition}.vue`, `resources/js/Pages/Digest/Unsubscribe.vue` (public, uses a minimal layout), preferences card inside `resources/js/Pages/Profile/Notifications.vue`.
- Tests under `tests/Feature/Digests/` and `tests/Unit/Digests/`.
Modify: `config/notification_categories.php` (add `digest`), `routes/console.php`, `routes/administration.php`, `routes/web.php`, `app/Services/AuditLogger`-related PHRASES in `app/Services/AuditLogPresenter.php`, `app/Services/Notifications/NotificationPreferenceService.php` (only if `forUser` needs digest data; prefer separate controller).

---

### Task 1: Schema, models, config, permissions
**Files:** Create migration, 4 models, `config/digests.php`, both seeders; Test `tests/Feature/Digests/SchemaTest.php`.

**Produces:**
- `digest_types`: `id`, `key` string unique (`daily|weekly|monthly|quarterly|annual`), `name`, `cadence` string, `blocks` json (ordered block keys), `audience_roles` json nullable, `rollout_mode` string default `owner_only`, `enabled` bool default true, `default_on` bool, timestamps.
- `digest_editions`: `id`, `digest_type_id` FK, `period_start` date, `period_end` date, `label` string, `status` string (`draft|scheduled|sending|sent|skipped`), `editors_note` text nullable, `sent_count`, `failed_count`, `skipped_count` unsigned int default 0, `dispatched_at` nullable; unique(`digest_type_id`,`period_start`).
- `digest_deliveries`: `id`, `edition_id` FK cascade, `user_id` FK cascade, `status` (`queued|sent|failed|skipped`), `skip_reason` nullable string, `error` text nullable, `blocks_rendered` json nullable, `sent_at` nullable; unique(`edition_id`,`user_id`).
- `digest_subscriptions`: `id`, `user_id` FK cascade, `digest_type_id` FK cascade, `enabled` bool; unique(`user_id`,`digest_type_id`). A separate `digest_user_settings` is NOT created; "unsubscribe all" writes `enabled=false` rows for every type (the builder's call from the spec).
- Models with relations `type`, `edition`, `deliveries`, `user`, and `DigestType::isSubscribed(User $u): bool` (row if present, else `default_on`).
- Config `digests.owner_email`, `digests.stagger_seconds` (default 1), `digests.fail_alert_ratio` (0.05).
- Seeder defaults: daily blocks `[approvals, announcements, calendar]` default_on false; weekly `[approvals, my_work, announcements, calendar, hr_snapshot, whats_new]`; monthly adds `campus_snapshot`; quarterly and annual use the monthly set plus roll-up flag via the block options key `period_scale`. Block keys: `approvals`, `announcements`, `calendar`, `my_work`, `hr_snapshot`, `campus_snapshot`, `whats_new`.

- [ ] **Step 1: Write failing `SchemaTest`**: `test_migration_creates_tables_and_unique_keys` (inserting two editions with same type+period_start throws `QueryException`; two deliveries same edition+user throws); `test_is_subscribed_uses_default_when_no_row` (weekly `default_on` true => true; daily false => false; row `enabled=false` on weekly => false).
- [ ] **Step 2:** Run `php artisan test --filter=SchemaTest` (via the container recipe in CLAUDE.md); expect FAIL.
- [ ] **Step 3:** Implement migration, models, config, seeders. Permissions seeder follows `database/seeders/StatusPermissionSeeder.php`; grant both permissions to Administrator only.
- [ ] **Step 4:** Run the test; expect PASS. Run the migration on dev DB per CLAUDE.md.
- [ ] **Step 5:** Commit `feat(digest): schema, models and permissions`.

### Task 2: Period resolution
**Files:** Create `app/Services/Digest/DigestPeriod.php`, `PeriodResolver.php`; Test `tests/Unit/Digests/PeriodResolverTest.php`.

**Produces:**
- `final class DigestPeriod { public function __construct(public CarbonImmutable $start, public CarbonImmutable $end, public string $label) }` (inclusive dates, Manila).
- `PeriodResolver::closedPeriod(string $typeKey, CarbonImmutable $now): ?DigestPeriod` — the period that most recently closed as of `$now`, or `null` when none applies (weekend for daily; no school year found for quarterly/annual).
- `PeriodResolver::isDue(string $typeKey, CarbonImmutable $now): bool` — `$now` is at or after the send time for that closed period.

- [ ] **Step 1: Failing tests** (names and assertions): `test_daily_skips_weekend` (Sat/Sun `closedPeriod` => null; rule: Monday's daily covers the previous Friday, Tue–Fri cover the previous day; assert Monday => Friday); `test_weekly_is_previous_monday_to_sunday`; `test_weekly_across_new_year` (Mon 2027-01-04 => 2026-12-28..2027-01-03); `test_monthly_closes_previous_month` (2027-01-01 => Dec 2026; 2026-03-01 => Feb 2026); `test_annual_is_school_year_that_ended` (school year 2025-08-04..2026-05-29 seeded; on 2026-05-30 => that range, label "SY 2025-2026"); `test_annual_null_when_no_school_year_ended`; `test_quarterly_blocks_from_school_year_start` (start 2025-08-04: Q1 closes 2025-11-03, Q2 2026-02-03, Q3 2026-05-03; Q4 is the remainder to `end_date`; assert period boundaries and that `isDue` is false before 08:00 and true at 08:00 on the following day); `test_is_due_respects_send_times`.
- [ ] **Step 2:** Run test; expect FAIL.
- [ ] **Step 3:** Implement with `SchoolYear` (`app/Models/FacultyLoading/SchoolYear.php`, `start_date`/`end_date` casts). Resolve all arithmetic in `Asia/Manila`.
- [ ] **Step 4:** Run; expect PASS.
- [ ] **Step 5:** Commit `feat(digest): period resolver`.

### Task 3: Block interface and registry
**Files:** Create `app/Services/Digest/Blocks/DigestBlock.php`, `app/Services/Digest/BlockRegistry.php`; Test `tests/Unit/Digests/BlockRegistryTest.php`.

**Produces:**
```php
interface DigestBlock {
    public function key(): string;
    public function label(): string;
    public function view(): string; // blade partial name under emails.digest.blocks
    /** @return array<string,mixed>|null null = nothing to show */
    public function build(User $user, DigestPeriod $period, string $typeKey): ?array;
}
```
`BlockRegistry::get(string $key): DigestBlock`, `BlockRegistry::all(): array<string,DigestBlock>` (registered in `config/digests.php` `blocks` map key => class), `BlockRegistry::buildFor(DigestType $type, User $user, DigestPeriod $period): array<int,array{key:string,label:string,view:string,data:array}>` — runs each block in the type's order, catching `Throwable` per block (report via `report($e)` and continue), dropping `null`.

- [ ] **Step 1: Failing tests:** `test_build_for_drops_null_blocks`, `test_throwing_block_is_skipped_and_others_render`, `test_unknown_key_is_ignored` (use fake block classes bound in the registry via config in the test).
- [ ] **Step 2:** Run; FAIL. **Step 3:** Implement. **Step 4:** Run; PASS.
- [ ] **Step 5:** Commit `feat(digest): block interface and registry`.

### Task 4: Content blocks
**Files:** Create one class per block under `app/Services/Digest/Blocks/`: `ApprovalsBlock`, `AnnouncementsBlock`, `CalendarBlock`, `MyWorkBlock`, `HrSnapshotBlock`, `CampusSnapshotBlock`, `WhatsNewBlock`; Tests `tests/Feature/Digests/Blocks/*Test.php` (one per block).

**Interfaces:** Consumes `DigestBlock`. Each returns data arrays shaped `['count' => int, 'items' => [['title' => string, 'meta' => ?string, 'url' => string]], 'cta_url' => string]` (items capped at 5), except `campus_snapshot` which returns `['kpis' => [['label','value']]]` and `hr_snapshot` returning `['leave_balance_note' => ?string, 'dtr_status' => ?string]` without reasons. Every URL is an absolute named-route URL via `route()`. When `period_scale` is `quarterly|annual` (derived from `$typeKey`), blocks `approvals`, `my_work`, `campus_snapshot` return roll-up totals for the period (completed/total and change vs previous period) instead of just the "waiting" list.

Data sources the implementer must read first and reuse, not duplicate: `app/Services/ApprovalInboxService.php` (approvals), `app/Models/Administration/Announcement.php` + `NoticeAudienceResolver` (announcement audience for the user), `app/Services/Calendar/` (user's events), `app/Services/PersonalDashboardService.php::payload()` (my work and HR snapshot numbers), `app/Services/ExecutiveDashboardService.php` (campus numbers), `AppVersion` release data used by `AppVersionReleaseMail` (what's new, no private notes). Campus snapshot `build()` returns `null` unless the user is Administrator, Director, or a division chief.

- [ ] **Step 1: Failing tests per block:** `returns_null_when_nothing`, `returns_items_for_user_scope` (data created only for another user must not appear), plus: approvals `test_counts_only_items_waiting_on_user`; announcements `test_respects_audience`; hr_snapshot `test_never_contains_leave_reason` (assert no key named `reason` and a seeded reason string is absent from `json_encode($data)`); campus_snapshot `test_null_for_regular_staff`, `test_returns_kpis_for_division_chief`; my_work `test_no_student_names` (seeded student name absent from output).
- [ ] **Step 2:** Run each; FAIL. **Step 3:** Implement blocks. **Step 4:** Run; PASS. **Step 5:** Commit per block group `feat(digest): content blocks`.

### Task 5: Audience, composer and delivery decisions
**Files:** Create `DigestAudience.php`, `DigestComposer.php`; Test `tests/Feature/Digests/AudienceTest.php`, `ComposerTest.php`.

**Produces:**
- `DigestAudience::recipients(DigestType $type): Collection<User>` — active employees (`User::employees()`, `status <> 'inactive'`, has non-empty `email`, not suspended per `UserSuspensionService`/`User` suspension flag — implementer verifies the suspension attribute), filtered by `audience_roles` when set, subscribed per `DigestType::isSubscribed`, and when `rollout_mode = owner_only` only the user whose email equals `config('digests.owner_email')`. Also returns skip reasons: `DigestAudience::classify(DigestType $type, User $u): ?string` returns `null` (eligible) or one of `unsubscribed|suspended|no_email|not_in_audience|owner_only`.
- `DigestComposer::compose(DigestEdition $edition, User $user): ?array` — returns `null` when all blocks empty, else `['subject' => string, 'kpis' => array, 'blocks' => array, 'editors_note' => ?string, 'period_label' => string]`. Subject format: `"Your weekly digest · {period label} · {headline}"` where headline is the top count (e.g. `3 approvals waiting`) or omitted. KPI strip: up to 4 `count` values from approvals/my_work/announcements/calendar.

- [ ] **Step 1: Failing tests:** `test_owner_only_mode_returns_just_owner`, `test_everyone_mode_excludes_inactive_suspended_and_students` (Student/Parent accounts never returned), `test_unsubscribed_user_excluded`, `test_compose_returns_null_when_all_blocks_empty`, `test_compose_subject_contains_period_label`.
- [ ] **Step 2:** FAIL. **Step 3:** Implement. **Step 4:** PASS. **Step 5:** Commit `feat(digest): audience and composer`.

### Task 6: Email template and mailable
**Files:** Create `app/Mail/DigestMail.php`, `resources/views/emails/digest.blade.php`, `digest.txt.blade.php`, `emails/digest/blocks/{approvals,announcements,calendar,my_work,hr_snapshot,campus_snapshot,whats_new}.blade.php`; Test `tests/Feature/Digests/DigestMailTest.php`.

**Interfaces:** Consumes the composer array. `DigestMail::__construct(public User $user, public DigestDelivery $delivery, public array $content, public string $unsubscribeUrl, public string $browserUrl)`; `build()` sets `subject`, view `emails.digest` and text view `emails.digest-text`, headers `List-Unsubscribe: <$unsubscribeUrl>` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click`.
Template extends `emails.layouts.base` (see `resources/views/emails/announcement.blade.php` for usage of sections, `InlineEmailCss`, `EmbedAtlasLogo`). Structure: hero with digest name + period eyebrow, greeting, optional editor's note card, KPI strip (up to 4 cells, table-based, stacks at max-width 480px), one card per block with a heading, up to 5 rows, and a single CTA button each, footer with "Manage digest preferences" (`route('profile.notifications')`), unsubscribe link, "View in browser" link. Indigo-dominant, no gradient text.

- [ ] **Step 1: Failing tests:** `test_renders_blocks_and_kpis` (assert see text of titles, KPI values), `test_contains_unsubscribe_and_browser_links_and_list_unsubscribe_header`, `test_no_forbidden_content` (a seeded salary figure, leave reason, student name never in `render()`), `test_plain_text_part_exists`.
- [ ] **Step 2:** FAIL. **Step 3:** Implement. **Step 4:** PASS.
- [ ] **Step 5:** Visual check: render with fixture data to a file, screenshot at 390px and 640px via the dev browser recipe (`reference_ui_preview_without_login`). Commit `feat(digest): email template`.

### Task 7: Signed links and public routes
**Files:** Create `app/Services/Digest/DigestUnsubscribeLinks.php`, `app/Http/Controllers/DigestPublicController.php`, `resources/js/Pages/Digest/Unsubscribe.vue`; Modify `routes/web.php`; Test `tests/Feature/Digests/UnsubscribeTest.php`.

**Produces:**
- `DigestUnsubscribeLinks::unsubscribeUrl(User $u, DigestType $t): string` and `::browserUrl(DigestDelivery $d): string` — `URL::temporarySignedRoute` valid 90 days, params `user`, `type` (or `delivery`).
- Routes (no auth, `signed` middleware): `GET digest/unsubscribe/{user}/{type}` (`digest.unsubscribe.show`, page with "Unsubscribe from X", "from all digests", and resubscribe), `POST digest/unsubscribe/{user}/{type}` (`digest.unsubscribe.store`, JSON, handles List-Unsubscribe-Post one-click), `GET digest/view/{delivery}` (`digest.view`, renders same content as the mail for that delivery by recomputing blocks; 404 if delivery missing).
- "All digests" writes `enabled=false` subscription rows for every type; resubscribe sets `enabled=true`.

- [ ] **Step 1: Failing tests:** `test_valid_link_unsubscribes`, `test_tampered_signature_is_403_and_changes_nothing`, `test_expired_link_403`, `test_unsubscribe_all_covers_every_type`, `test_post_one_click_works_without_auth`.
- [ ] **Step 2:** FAIL. **Step 3:** Implement. **Step 4:** PASS. **Step 5:** Commit `feat(digest): signed unsubscribe and browser view`.

### Task 8: Send job and dispatcher
**Files:** Create `app/Jobs/SendDigestEmail.php`, `app/Services/Digest/DigestDispatcher.php`, `app/Console/Commands/DispatchDigests.php`; Modify `routes/console.php`; Test `tests/Feature/Digests/DispatchTest.php`, `SendDigestEmailTest.php`.

**Produces:**
- `DigestDispatcher::dispatchDue(?CarbonImmutable $now = null): array<int,DigestEdition>` — for each enabled type where `PeriodResolver::isDue` is true and `closedPeriod` is non-null: `firstOrCreate` edition (status `scheduled`), skip when edition `dispatched_at` set; else create delivery rows (`queued`, or `skipped` with reason from `DigestAudience::classify`), dispatch `SendDigestEmail` for queued rows with `->delay(now()->addSeconds($i * config('digests.stagger_seconds')))`, set edition `sending`, `dispatched_at`.
- `DigestDispatcher::dispatchEdition(DigestEdition $e, bool $force = false)` (used by the Studio "send now" later).
- `SendDigestEmail::__construct(public int $deliveryId)`, `onQueue('bulk')`, `handle(DigestComposer, DigestUnsubscribeLinks)`: no-op if delivery `sent`; compose; `null` => `skipped(empty)`; else `Mail::to($user->email)->send(new DigestMail(...))`, mark `sent`, `sent_at`; exceptions mark `failed` with `error` and rethrow for retry; final `failed()` hook records the failure. After each outcome call `DigestDispatcher::refreshCounts($edition)` which recounts and sets edition `sent` when no `queued` remains.
- Command `digests:dispatch` calls `dispatchDue()`; schedule `->everyFifteenMinutes()->withoutOverlapping(10)` in `routes/console.php`.
- Fail alert: when `failed / total > config('digests.fail_alert_ratio')` on completion, email the owner (`config('digests.owner_email')`) a plain note via an existing notification pattern (simple `Mail::raw`).

- [ ] **Step 1: Failing tests:** `test_dispatch_creates_one_edition_and_is_idempotent` (run twice, one edition, one job per recipient), `test_dispatch_not_due_creates_nothing`, `test_unsubscribed_gets_skipped_delivery_with_reason`, `test_job_sends_and_marks_sent`, `test_job_retry_after_sent_does_not_resend` (`Mail::assertSent` count 1), `test_empty_digest_is_skipped_not_sent`, `test_failure_marks_failed_and_counts`, `test_edition_becomes_sent_when_all_settled`.
- [ ] **Step 2:** FAIL. **Step 3:** Implement. **Step 4:** PASS. **Step 5:** Commit `feat(digest): dispatcher, job and schedule`.

### Task 9: Notification category and user preferences
**Files:** Modify `config/notification_categories.php` (add `digest`: label "Digests", description "Daily to annual summary emails.", `mandatory` false); Create `app/Http/Controllers/DigestPreferenceController.php`; Modify `resources/js/Pages/Profile/Notifications.vue` and `routes/web.php` near line 2114; Test `tests/Feature/Digests/PreferencesTest.php`.

**Produces:** `GET profile/notifications/digests` (`profile.digests`, JSON: per type `{key,name,cadence,subscribed,last_received_at,next_send_at}`), `PUT profile/notifications/digests` (`profile.digests.update`, body `{subscriptions:[{key, enabled}]}`) — `abort_unless(Prefs::appliesTo($user), 403)` like `NotificationSettingsController`. `DigestAudience::classify` also honors `NotificationPreferenceService::shouldDeliver($user, 'digest', 'email')`; when false => `unsubscribed`. Vue: "Digests" card with a switch per type, helper text "Last received" / "Next", mobile-first at 390px, Tailwind conventions from CLAUDE.md.

- [ ] **Step 1: Failing tests:** `test_user_toggles_subscription`, `test_non_employee_gets_403`, `test_email_switch_off_in_digest_category_skips_user`.
- [ ] **Step 2:** FAIL. **Step 3:** Implement. **Step 4:** PASS. **Step 5:** Browser check at 390px on dev; commit `feat(digest): user digest preferences`.

### Task 10: Newsletter Studio (admin)
**Files:** Create `app/Http/Controllers/Administration/NewsletterController.php`, `resources/js/Pages/Administration/Newsletter/Index.vue`, `Edition.vue`; Modify `routes/administration.php`, `app/Services/AuditLogPresenter.php` (PHRASES for `digest.type_updated`, `digest.test_sent`, `digest.preview_as`, `digest.paused`, `digest.edition_sent`); Test `tests/Feature/Digests/StudioTest.php`.

**Produces (routes under `middleware('permission:newsletter.manage')`, read-only ones also `newsletter.view`):**
- `GET newsletter` (`newsletter.index`): types, last 20 editions with counts, pause state.
- `PUT newsletter/types/{type}` (`newsletter.types.update`): `enabled`, `rollout_mode` (`owner_only|everyone`), `blocks` (ordered keys validated against registry), `audience_roles`.
- `POST newsletter/types/{type}/preview` (`newsletter.preview`): body `{user_id}`; returns rendered HTML (compose + render `emails.digest`) and audits `digest.preview_as`. Output is exactly the same content a recipient would get.
- `POST newsletter/types/{type}/test` (`newsletter.test`): sends to the authenticated admin only, audit `digest.test_sent`.
- `GET newsletter/editions/{edition}` (`newsletter.editions.show`): per-recipient deliveries with statuses and reasons; `POST newsletter/editions/{edition}/resend-failed`; `PUT newsletter/editions/{edition}` to set `editors_note` while edition status is `draft|scheduled`.
- `POST newsletter/pause` (`newsletter.pause`): toggles system setting `digests.paused` (add definition to `config/system-settings.php`); `dispatchDue` returns early when paused.
Vue: Atlas style, desktop table + device-toggle preview (iframe `srcdoc` at 390px or 640px width), 390px-ready.

- [ ] **Step 1: Failing tests:** `test_requires_permission` (403 without), `test_update_type_validates_block_keys`, `test_preview_as_is_audited_and_matches_recipient_content`, `test_test_send_goes_only_to_admin`, `test_pause_stops_dispatch`, `test_editors_note_editable_only_before_dispatch`.
- [ ] **Step 2:** FAIL. **Step 3:** Implement. **Step 4:** PASS. **Step 5:** Browser check desktop + 390px; commit `feat(digest): newsletter studio`.

### Task 11: End-to-end verification and handoff
**Files:** Test `tests/Feature/Digests/EndToEndTest.php`.

- [ ] **Step 1:** Test `test_weekly_digest_end_to_end`: seed an employee with an approval waiting and an announcement, set time to Monday 07:00 Manila, run `digests:dispatch` with `Queue`/`Mail` real sync driver and `Mail::fake()`, assert one `DigestMail` with the approval title, delivery `sent`, edition `sent`, a second run sends nothing.
- [ ] **Step 2:** Run the full `tests/Feature/Digests` and `tests/Unit/Digests` suites, one process at a time; expect all PASS.
- [ ] **Step 3:** Using `MAIL_MAILER=log` on dev, run `php artisan digests:dispatch` after forcing a due edition, open the logged HTML, and screenshot at 390px and desktop; attach to the hand-off.
- [ ] **Step 4:** Report to the owner: phase 1–2 (Tasks 1–8) ready to deploy with all types `owner_only`, click-tests owed (real SMTP self-test, dark mode check in Gmail/Apple Mail), then Studio and preferences. Do not push or deploy until told.

---

## Self-review
- Spec coverage: types/blocks/period/edition/delivery/subscription → T1–T3, T5; blocks → T4; dispatch/idempotence/stagger/alert → T8; email/footers/headers → T6–T7; Studio → T10; user prefs and category → T9; rollout owner_only → T1/T5; privacy → T4/T6 tests; testing section → every task; pause switch → T10; audit → T10.
- Type consistency: `DigestPeriod`, `PeriodResolver::closedPeriod/isDue`, `DigestBlock::build`, `BlockRegistry::buildFor`, `DigestAudience::classify/recipients`, `DigestComposer::compose`, `DigestDispatcher::dispatchDue/dispatchEdition/refreshCounts` are used with identical names throughout.
- Spec gaps deliberately left to implementer: exact queries per block, suspension attribute name, the Vue layout detail.
