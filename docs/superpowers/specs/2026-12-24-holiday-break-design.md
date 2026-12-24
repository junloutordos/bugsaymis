# Holiday break greeting: design and plan

Approved by Junlou on 2026-12-24.

**Why:** Atlas should greet people for Christmas and ask them to rest until Monday 28 December 2026, without a
maintenance 503 and without the status monitor recording downtime.

## Behaviour
- After sign-in (and two-step sign-in), staff on the web and Student Portal users get a greeting page (HTTP 200) for
  every signed-in page while the break is on. It ends by itself at `holiday.ends_at` (default 2026-12-28 00:00 Manila).
- Administrators and allowed users see it once per session with **Continue to Atlas**, then work as usual. A small
  "Holiday break is on" bar stays visible to them. "View as" sessions are never interrupted.
- Never gated: `/login`, `/health`, all `api/*` (AtlasGo), public pages, kiosks, biometrics, SOS, sign-out, MFA.
- Dark mode in Atlas shows the evergreen design, light mode the white one. The Student Portal has no dark mode, so white.
- While on, these scheduled jobs are skipped: approval emails, digests, DTR reminders and the other work reminders.
  DTR auto-lock also stays off through the first working day after the break.
- Ships switched off. No version bump. System Settings > Holiday break: turn on, end now, dates, message, allowed users.

## Approaches
1. **Gate after sign-in (picked):** modelled on `EnsurePolicyAccepted`; personal greeting, stops open sessions too.
2. Maintenance mode: 503, blocks AtlasGo and kiosks.
3. Block at the login page: no greeting by name, people already signed in keep working.

## Plan
1. `App\Services\HolidayBreak` (`active()`, `endsAt()`, `canSkip(User)`, `pausesDtrLock()`), settings group `holiday`.
2. `EnforceHolidayBreak` middleware (after `EnsureMfa`), `HolidayBreakController` (show, continue), routes, shared prop.
3. Scheduler skips in `routes/console.php`.
4. `Pages/Holiday/Greeting.vue`, art in `public/images/holiday/`, admin bar, settings tab.
5. Tests in `tests/Feature/HolidayBreak/HolidayBreakTest.php`, all CI checks, screenshots.

## Review focus (each has a test)
- A break switched on with no end, or an end in the past, must not lock anyone out.
- XHR/JSON calls from an already open page get a readable 403, not HTML.
- Two-step sign-in still comes first; the greeting never replaces it.
- After the break ends, reloading the greeting opens Atlas.
- SOS can be raised from the greeting by staff and students.
