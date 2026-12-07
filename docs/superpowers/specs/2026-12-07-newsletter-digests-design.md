# Atlas Digests (Newsletter) — Design

Status: DRAFT with owner's decisions applied; awaiting owner approval. Date: 2026-12-07.

## Intent and why
Staff miss things in the MIS because they only see what they open. Atlas Digests sends each employee a personalized, premium-looking summary email at the cadence they choose (daily, weekly, monthly, quarterly, annually). It pulls them back to what needs action and gives leadership a periodic picture of the campus. "Digest" means automatic summaries of system activity, not hand-written issues.

## Goals
- Five cadences, each a configurable *digest type*; sections are reusable *blocks*.
- Personalized by role and data: a block shows only what that person can see and act on.
- Never send an empty digest.
- Users control frequency per digest type, with one-click unsubscribe (no login needed).
- Admin "Newsletter Studio": configure types, preview, send a test, pause, see delivery results.
- Premium, modern Atlas Blue email; reads well on a 390px phone and in dark mode.
- Safe rollout: first sends go to the owner only.

## Non-goals (v1)
- Parents and students (staff / employee accounts only; `User::employees()` already excludes Parent/Student).
- Hand-written newsletters / rich-text issue authoring (only a short optional "editor's note" per edition).
- Open/click tracking pixels. Counts of sent/failed/skipped only (privacy, and Gmail/Apple proxies make opens meaningless).
- Push notifications, SMS, in-app digest inbox.
- Admin-built custom blocks (blocks are code; admins only toggle and order them).

## Anti-goals (a failure even if it "works")
- A digest nobody reads because it is generic or long.
- Leaking sensitive data in the email body: no student PII, no salary or payroll figures, no leave reasons or medical info. Bodies carry counts and titles; detail is behind login via deep links.
- Double-sending, or flooding the SES relay (past 451 idle-drop failures).
- A second preference system that fights `user_notification_preferences`.

## Constraints
- Laravel 12 / Inertia / Vue 3 plain JS; no Blade pages (the email Blade is fine).
- Migrations additive only (blue-green deploy). New tables only.
- Queue: database driver, `bulk` queue; per-recipient jobs like `SendAnnouncementEmail`.
- Email layout: extend `emails/layouts/base.blade.php` (Atlas Blue; CSS inlined by `InlineEmailCss`). No gradient text, glass badges or blobs; indigo-dominant, status colors only for real status.
- Times in Asia/Manila; Philippine locale for dates and ₱ (no payroll figures anyway).
- Dev `.env` sends REAL mail: dev testing must use `MAIL_MAILER=log` or send only to the owner.
- Unsubscribe links use signed URLs (Cloudflare WAF: GET/POST JSON only, no multipart).

## Approaches considered
- **A. Fixed templates per cadence:** simplest, but duplicated query code and no admin control.
- **B. Pluggable blocks + configurable digest types (chosen):** each section written once, reused across cadences and roles; admins toggle blocks without a developer. About 30% more upfront work than A.
- **C. Admin-authored newsletters:** not a system digest; the daily cadence cannot work this way. Kept only as the optional editor's note inside B.
Owner chose B.

## Design

### Concepts
- **Digest type** (`digest_types`): key (`daily`, `weekly`, `monthly`, `quarterly`, `annual`), name, cadence, send time and day rule (Manila), ordered list of block keys, `enabled`, `audience` (employee roles filter; default all active employees), `rollout_mode` (`owner_only` | `everyone`).
- **Block** (PHP class implementing `DigestBlock`): `key()`, `label()`, `build(User $user, DigestPeriod $period): ?array` returning data or `null` when empty, plus a `view()` partial. Blocks reuse existing services where possible (`PersonalDashboardService`, approvals inbox, calendar, announcements). A block failing is logged and skipped; it never fails the whole digest.
- **Period** (`DigestPeriod` value object): daily = previous day; weekly = previous Mon–Sun; monthly = previous calendar month; quarterly and annual follow the SCHOOL YEAR (owner decision): annual = the school year that just ended (`school_years.start_date`..`end_date`); quarterly = consecutive three-month blocks counted from the school year's `start_date`, covering the quarter that just closed. Quarter blocks are my call; if the owner wants them to match the academic grading quarters, swap the period source. Weekends are skipped for daily.
- **Edition** (`digest_editions`): one row per (type, period); holds `period_start/end`, `status` (`draft|scheduled|sending|sent|skipped`), optional `editors_note`, counts. Unique (type, period_start) = idempotent dispatch.
- **Delivery** (`digest_deliveries`): one row per (edition, user): `status` (`queued|sent|failed|skipped`), `skip_reason` (`empty`, `unsubscribed`, `paused`, `suspended`, `no_email`), error text, `sent_at`, block summary (which blocks rendered). Unique (edition_id, user_id).
- **Subscription** (`digest_subscriptions`): (user, type) with `enabled`. Absent row = default on for staff. Frequency choice is "which types am I subscribed to". Unsubscribe-all stored as a row per type or one `digest_user_settings` flag (builder's call).

### Initial blocks
1. **My approvals**: counts and top few titles of items waiting on the user, link to the Approvals Inbox.
2. **Announcements**: published announcements in the period for the user's audience.
3. **Calendar and deadlines**: upcoming events and due items for the next period.
4. **My work**: user's requests and their status changes (IT, Facility, Vehicle, Gate Pass, documents), counts plus titles.
5. **HR snapshot** (own only): leave balance count and DTR submission status; no reasons.
6. **Campus snapshot** (leadership roles only, via existing `ExecutiveDashboardService` numbers): counts, no PII.
7. **What's new in Atlas**: release notes since last digest (reuses release/changelog data).
Quarterly and annual add roll-up variants (totals and trends vs previous period) of blocks 1, 4 and 6, chosen via the type's block list. Block-specific permissions are checked inside `build()`.

### Dispatch flow
1. Scheduler runs `digests:dispatch` every 15 minutes. For each enabled type whose send time has passed and whose edition for the just-closed period does not exist, it creates the edition (idempotent by unique key).
2. Resolve audience (active employees, type audience filter, `rollout_mode`: `owner_only` limits to the owner account). Skip suspended, no-email, unsubscribed.
3. For each recipient create a delivery row and dispatch `SendDigestEmail` on `bulk`, staggered (e.g. 1 job/second) to protect the SES relay.
4. The job builds blocks for that user; if all blocks are `null`, delivery = `skipped(empty)`; otherwise render and send `DigestMail`, then mark `sent`. Retries (3, backoff 60/300s) never re-send a `sent` row.
5. When all deliveries settle the edition becomes `sent` with counts. A fail-rate alert goes to the owner when more than 5% fail.

### Email
- `DigestMail` extends the same pattern as other mailables, view `emails.digest` extending `layouts.base`: masthead (Atlas logo + digest name + period), greeting, KPI strip (3–4 numbers), block cards, optional editor's note, "Manage digest preferences" and one-click unsubscribe in the footer, "View in browser" link (signed URL rendering the same content for that user), plain-text alternative.
- Subject is specific and short: "Your weekly digest · 1–7 Dec · 3 approvals waiting". Reply-to is the campus MIS address. Include `List-Unsubscribe` and `List-Unsubscribe-Post` headers.
- Verified at 390px and with dark-mode clients; no PII in the body.

### Admin: Newsletter Studio (Inertia, permission `newsletter.manage`)
- **Types list**: toggle enabled, rollout mode, send time, block order/toggle, audience filter.
- **Preview**: render the next edition for any chosen user ("view as") with desktop/phone toggle. Previewing as another user is audited and shows only counts and titles already allowed in email.
- **Send test**: to the admin's own email only.
- **Editions**: table of past editions with sent/failed/skipped counts; drill into per-recipient deliveries with reasons; resend failed.
- **Pause all**: a single kill switch (system setting).
- A separate `newsletter.view` permission can see delivery results read-only.

### Users
- In the existing Notification Preferences page, a "Digests" card: per-type switch, last received, next scheduled. A signed unsubscribe page (no login) supports unsubscribe from one type or all, with a resubscribe link.
- Digests are a new category `digest` in `config/notification_categories.php` and honor the user's email switch there (not mandatory). Do-not-disturb and quiet hours do not apply to email, matching current rules.

### Data and security
- New tables: `digest_types`, `digest_editions`, `digest_deliveries`, `digest_subscriptions` (all additive, with `down()`).
- Audit actions (with PHRASES entries): type changed, edition sent, test sent, view-as preview, pause toggled.
- Signed URL tokens for unsubscribe / view-in-browser expire after 90 days and carry only (user, type).

### Rollout
1. Foundation + blocks + email + preview, deployed with all types `owner_only`; owner receives real digests for a few days.
2. Studio and user preferences; owner review of real emails on desktop, phone and dark mode.
3. Announce to staff, switch Daily/Weekly to `everyone` first, then Monthly; Quarterly and Annual use the same pipeline and first send naturally after their period closes (owner can trigger a manual dispatch to test).
Click-tests owed after each phase, as with other modules.

### Testing
- Unit: period computation (month and quarter boundaries, year rollover, weekend skip); each block's `build()` with permission and empty cases.
- Feature: idempotent dispatch, unsubscribed / suspended / empty skips, retry never double-sends, `owner_only` mode, signed unsubscribe, preference integration.
- Mail fakes in all tests (`Mail::fake` / `Queue::fake`); private scratch DB per repo conventions.
- Visual: render at 390px and desktop; send to owner with log mailer first.

## Left to the builder
Exact block data shapes and queries per existing service; send-time defaults; stagger rate; whether unsubscribe-all is a flag or rows; Vue layout details of the Studio within the Atlas style.

## Decisions (owner, 2026-12-07)
- Send times, Manila: daily 07:00 weekdays; weekly Monday 07:00; monthly the 1st 07:30; quarterly the first day after a school-year quarter closes, 08:00; annual the day after the school year ends, 08:00 (replaces the calendar-date defaults).
- Quarterly and annual periods follow the school year, not the calendar.
- Campus snapshot block: Director, division chiefs, Administrator.
- Default subscriptions for staff: weekly, monthly, quarterly, annual on; daily off.
