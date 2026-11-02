# BugSayMis context pack (for error-report triage)

Philippine Science High School – Caraga Region Campus (PSHS-CRC) campus MIS ("Atlas"): HR, payroll, faculty loading, performance (IPCR/PMS), class records, WFH attendance, SIS/registrar, library, requests, document tracking and more. Users range from administrators to faculty, staff, students and parents; many are not technical.

## Stack
Laravel 12 / PHP 8.4, Inertia 2 + Vue 3 (plain JS, no TypeScript), Tailwind, MySQL 8, Redis, S3 (private; files are served through proxy routes), Cloudflare WAF in front (multipart uploads are blocked, so files travel as base64 JSON).

## Conventions that explain many bugs
- Controllers return `Inertia::render(...)`; heavy logic lives in `app/Services/`.
- Authorization via `permission:` middleware or `$user->hasPermission()`; the Administrator role bypasses checks.
- "Soft delete" is a `status` column (`inactive`), not Laravel SoftDeletes.
- `$user->office` shadows the `office` relation on some code paths; prefer `$user->office()`.
- Eloquent date-cast attributes must not be passed to `new DateTime()`; use `Carbon::parse`.
- Migrations are additive (old and new code run side by side during a deploy).
- Money is Philippine Peso; dates are shown in the en-PH locale; the work week is Monday to Friday.

## Triage guidance
- A server error recorded for the reporter is strong evidence of a real bug; the exception class, message and the code around the failing frames come from the server, not the reporter.
- Prefer a root cause you can point to in the supplied code. If the supplied code does not show it, say what you would check instead of inventing files.
- Many "reports" are really questions, missing access or a value the user typed wrongly. Classify honestly and write a short, kind reply a non-technical colleague can follow.
- Flag anything touching personal data, payroll, leave credits, grades or CSC/DOST/DepEd compliance as higher severity.
