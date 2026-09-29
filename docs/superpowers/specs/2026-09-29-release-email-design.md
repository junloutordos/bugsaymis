# Design: Email logo fix + per-release notification email

Date: 2026-09-29
Status: proposed, awaiting approval

## 1. Background

Two related requests in one session:

1. The Atlas logo is not displaying in transactional emails (reported directly by the user).
2. Every app version release should also send a "comprehensive, premium" email to all active users, matching the visual/content quality of the newly-redesigned What's New modal ([[project_whats_new_modal_redesign]] — same-day work).

Both touch the shared email layer (`resources/views/emails/layouts/base.blade.php`, one file extended by all 68 transactional email blades — see `project_email_templates.md`), so they're specced together.

## 2. Logo bug — root cause investigation

**Verified, not assumed:**
- `public/images/atlas-logo-full.png` exists, is git-tracked, not gitignored.
- `base.blade.php`'s masthead references it via absolute URL: `https://mis.crc.pshs.edu.ph/images/atlas-logo-full.png`.
- Direct `curl -I` to that exact URL returns `200 image/png`, consistently, including with spoofed User-Agent strings for Gmail's image proxy (`GoogleImageProxy`), Outlook's legacy proxy string, Apple Mail Privacy Protection's proxy string, and a blank UA. This rules out a 404, a WAF block (Cloudflare is proxied/WAF-active on this domain per `CLAUDE.md`), and a hosting/DNS issue.

**Conclusion:** the file and URL are both fine. The remaining, well-established cause for "logo doesn't render in email" with a working remote URL is client-side remote-image blocking — a default many mail clients (Outlook classic, various corporate scanners, first-contact senders in webmail) apply until the recipient explicitly allows images. This can't be fixed by making the URL "more correct"; it needs to stop being a remote fetch at render time.

## 3. Logo fix

Replace the masthead `<img>`'s remote URL with Laravel's inline CID embed, available automatically in every rendered mail view via the `$message` variable:

```blade
<img src="{{ $message->embed(public_path('images/atlas-logo-full.png')) }}" alt="Atlas — PSHS-CRC MIS" class="logo-img" height="28">
```

This is a **one-line change in `base.blade.php` only** — no changes to any of the 68 Mailable classes, since `$message` is injected into every rendered view regardless of which Mailable built it. The image now travels as part of the MIME message itself; no network fetch, no "display images" prompt, no dependency on Cloudflare/hosting at render time. Applies to all 68 templates simultaneously (the existing "one-file cascade" pattern).

No other changes needed — `atlas-logo-white.png` is unused in this layout (grep confirmed only `atlas-logo-full.png` is referenced by any actual email).

## 4. Release-notification email

### 4.1 Trigger — reuse the existing single-execution deploy point

`docker-entrypoint.sh migrate` mode already runs **exactly once per deploy**, as a standalone pre-deploy ECS one-off task, before the service flips to the new task definition (see `.github/workflows/deploy.yml` lines ~118–153). This is the only place in the whole pipeline guaranteed to execute once, not once-per-container — `app:version-sync` runs on every web container boot (including every blue/green task and every scale event) and must never carry a side effect like this.

Extend the `migrate` branch of `docker-entrypoint.sh`:

```bash
if [ "$1" = "migrate" ]; then
    php /var/www/artisan migrate --force
    MIGRATE_EXIT=$?
    if [ "$MIGRATE_EXIT" = "0" ]; then
        php /var/www/artisan app:notify-version-release || true
    fi
    exit $MIGRATE_EXIT
fi
```

- Only attempts notification if migrations actually succeeded.
- `|| true` plus the command's own internal try/catch (log + return `SUCCESS` on any exception) guarantee a mail-layer failure can **never** fail the deploy or block the traffic flip.
- No new AWS/`deploy.yml` orchestration required — this rides the existing one-off task.

### 4.2 Idempotency

New additive migration: nullable `app_versions.announced_at` timestamp (`->after('is_visible')`).

Backfill existing rows in the same migration: `announced_at = date` for every row that already exists at migration time. This means only genuinely **new** version rows created after this ships are ever eligible — no risk of the first run blasting emails for all 17 already-seeded historical versions.

`app:notify-version-release` command:

```php
$version = AppVersion::where('is_current', true)
    ->where('is_visible', true)
    ->whereNull('announced_at')
    ->first();

if (! $version) {
    return self::SUCCESS; // nothing new to announce
}

// Atomic claim — safe even under a hypothetical double-invocation.
$claimed = AppVersion::where('id', $version->id)->whereNull('announced_at')
    ->update(['announced_at' => now()]);

if ($claimed !== 1) {
    return self::SUCCESS; // lost the race (shouldn't happen in practice)
}

$hasContent = collect($version->changes ?? [])->contains(fn ($items) => ! empty($items));

if (! $hasContent) {
    $this->info("v{$version->version} has no listed changes — skipping email (still marked announced).");
    return self::SUCCESS;
}

$employees = User::employees()->where('status', '<>', 'inactive')->whereNotNull('email')->get();

foreach ($employees as $employee) {
    Mail::to($employee->email)->queue(new AppVersionReleaseMail($version, $employee));
}

$this->info("Queued release email for v{$version->version} to {$employees->count()} employees.");
```

No separate dispatched Job class is needed — the loop only enqueues mail (fast DB/Redis writes), it never performs SMTP calls itself, so it comfortably fits inside the pre-deploy task's time budget even at a few hundred recipients.

### 4.3 Queue

`AppVersionReleaseMail` implements `ShouldQueue` and calls `$this->onQueue('bulk')` in its constructor — the queue already reserved in `docker/supervisord-worker.conf` for exactly this class of work ("announcement/OED broadcast notifications... a large batch... can never head-of-line-block a fast job"), processed by the existing `queue-worker-bulk` process (`--timeout=700`, single rolling worker service, already proven exactly-once-safe for scheduled/queued work). No supervisor config changes needed.

### 4.4 Audience

Active employees only — `User::employees()->where('status', '<>', 'inactive')->whereNotNull('email')`, identical to `NoticeAudienceResolver::employees()`. Matches exactly who can already see the What's New modal / Changelog page (`AdminLayout` is staff-only); Students/Parents have no UI path to the changelog at all, so they're excluded. ~158 recipients in dev today.

### 4.5 Send threshold

Every version that becomes current *and* has at least one feature/fix/improvement listed triggers an email. A release seeded with an empty `changes` payload (pure maintenance/infra bump) is marked `announced_at` (so it's never reconsidered) but sends nothing — avoids training staff to ignore the emails.

### 4.6 Content — `AppVersionReleaseMail` + `resources/views/emails/app_version_release.blade.php`

Extends `emails.layouts.base` (same as all other emails):

- `@section('header-title')`: `What's New in v{version}`
- `@section('header-subtitle')`: the release date, formatted `F j, Y`
- Body: `Hi {{ $employee->name }},` greeting (`.greeting`, existing class) → the release's `remarks` as `.lead`
- Grouped change sections — new shared styles added once to `base.blade.php`'s `<style>` block (reusable by any future email, same "one-file cascade" spirit):
  - `.change-group` / `.change-group-title` (icon-less text label, small-caps, matches `.callout-title` sizing)
  - `.change-list` / `.change-item` with a small colored `<span>` dot — indigo/`#0867DB` for Features, slate for Fixes/Improvements, mirroring the Changelog page and modal's color language (no SVG icons/animation — most clients strip embedded SVG and CSS keyframes, so this stays static, email-safe HTML)
- `@section('actions')`: one `.btn.btn-primary` — **"See Full Changelog"** → `route('changelog.index') . '#version-' . $version->version`
- `@section('footer-note')`: `You're receiving this because you have an active Atlas account.`
- Subject: `What's New in Atlas v{version}` (plain/factual, matches existing subject conventions like "New IT Job Request Submitted" — no emoji/marketing tone)

### 4.7 Files touched

| File | Change |
|---|---|
| `resources/views/emails/layouts/base.blade.php` | Logo → CID embed; add `.change-group*` shared styles |
| `database/migrations/2026_09_29_*_add_announced_at_to_app_versions_table.php` | New, additive, backfills existing rows |
| `app/Console/Commands/NotifyVersionRelease.php` | New — `app:notify-version-release` |
| `app/Mail/AppVersionReleaseMail.php` | New — `ShouldQueue`, `onQueue('bulk')` |
| `resources/views/emails/app_version_release.blade.php` | New |
| `docker-entrypoint.sh` | Append notify call after successful migrate |

### 4.8 Explicitly out of scope

- No unsubscribe/preference mechanism (no existing precedent in any of the 68 templates; treated as a standard system notification).
- No screenshots/GIFs in the email — text + brand styling only, consistent with how the rest of this app's transactional email looks; auto-generating release screenshots per version isn't feasible without manual curation per release.
- Students/Parents are not notified (see 4.4).

## 5. Testing plan

- `php artisan view:cache` — compiles all blades, catches syntax breakage across the shared-layout change (per existing verification pattern in `project_email_templates.md`).
- New Feature test asserting: a current+visible version with empty `changes` gets `announced_at` set but zero mail sent; a version with real `changes` gets mail queued once per active employee and `announced_at` set; running the command twice never double-sends (`Mail::fake()` + assert queued count).
- Render `view('emails.app_version_release', [...])->render()` as a scalar smoke test.
- Manual: send one real test copy to the user's own inbox from dev (dev `.env` has real Gmail SMTP creds) to visually confirm the logo renders and the layout looks right, before this goes live to ~150+ staff.
