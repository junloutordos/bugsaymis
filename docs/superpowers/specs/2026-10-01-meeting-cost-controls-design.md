# Meeting Recorder — Cost Controls, Roles, Archive

Date: 2026-10-01 · Branch: `feat/meeting-costs` (worktree `.claude/worktrees/meeting-costs`) · Builds on
`2026-09-30-meeting-recorder-design.md` and `2026-10-01-meeting-audio-design.md`.

## Intent

Transcription costs ≈ **US$0.024 per audio minute** (AWS Transcribe; ≈ ₱82/hour). Bedrock and S3 are cents. The only lever
is how many minutes are transcribed. The owner approved a four-layer control — **Gate, Budget, Confirm, Observe** — plus
an archive ("delete") function. Success: nobody outside the chosen roles can start recording; no recording or upload can
push transcription past the monthly budgets without an administrator's decision; long meetings never cost money without
an explicit confirmation; forgotten or silent recordings cost nothing; the owner can see usage and is warned at 80 % / 100 %.

## Decisions (approved by the owner 2026-10-01)

1. **Who can record/upload: selected roles only.** Create a **Secretary** role.
2. **Budgets:** campus **3 000 min/month** (≈ US$72 / ₱4 100), per user **600 min/month**, per meeting **180 min**
   (hard ceiling 240 min — Transcribe rejects longer files). All editable by an administrator.
3. **Confirm rule:** transcription **auto-starts when the meeting is ≤ 60 min**; above that the organizer must confirm.
4. **Scope:** all four phases + archive. "Delete" **archives** the meeting; nothing is hard-deleted.

## 1. Gate — permissions and roles

New permissions (module `Meetings`): `meetings.record` (start a recording, upload a recording), `meetings.usage.view`
(usage page), `meetings.settings.manage` (edit budgets; also bypasses quota checks and receives the 80/100 % alerts).
Administrator bypasses all via `isSuperAdmin()`.

Default grants (editable later in the existing role admin): `meetings.record` → **Secretary** (new role), **OCD**,
**DivisionChief**, **MIS**; `meetings.usage.view` → **MIS**, **OCD**; `meetings.settings.manage` → none (Administrator only).
Created by an **idempotent migration** (`firstOrCreate` of permissions, Secretary role and grants) so the pre-deploy migration
task applies it — no manual seeding on prod. Assigning the Secretary role to people uses the existing Users admin UI.

`MeetingPolicy::record()` becomes `hasPermission('meetings.record')`. Viewing is unchanged (organizer, listed participants,
Administrator), so anyone listed as a participant can still open the meeting. The Meetings page passes `can_record` so the
**Upload a recording** button is hidden from users without the permission (this also closes a deferred minor). Server stays
the authority (403).

## 2. Budget — settings, quota, enforcement

- Table `meeting_settings` (single row, id 1): `campus_monthly_minutes` 3000, `user_monthly_minutes` 600,
  `per_meeting_max_minutes` 180, `auto_transcribe_max_minutes` 60, `pending_purge_days` 14, `idle_minutes` 15.
  `MeetingSetting::current()` returns the row or config defaults. Edited on the Usage page.
- Ledger columns on `meetings`: `billable_minutes` (ceil of duration, set when audio is final), `charged_minutes` (set when
  transcription starts; reset to 0 if the Transcribe job fails — failed jobs are not billed), `transcribe_started_at`.
  **Usage = SUM(charged_minutes) grouped by the month of `transcribe_started_at` (app timezone).** Archiving never refunds.
- `MeetingQuotaService`: `remaining(User): {user, campus, per_meeting}`; `charge(Meeting, bool $override)` (atomic, row-locked);
  `release(Meeting)`.
- **Recording start:** allowed minutes = min(per-meeting max, user remaining, campus remaining). If ≤ 0 → 409
  `quota_exhausted` with a plain message. Otherwise the allowance is stored as `meetings.max_duration_ms` and the existing
  `max_duration` mechanism (server rejects further chunks, client stops cleanly) enforces it. Users with
  `meetings.settings.manage` / Administrator are not blocked by the user/campus quotas (still capped per meeting; still counted).
- **Upload start:** rejected with `quota_exhausted` when the user or campus has 0 minutes left; real duration is only known
  after conversion, so the per-meeting/quota decision for uploads is made in §3.
- `GET /meetings/quota` returns the caller's remaining minutes; start and upload dialogs show "X min left this month".

## 3. Confirm — transcription decision after the audio is final

`FinalizeMeetingJob` (after conversion, duration known) calls `MeetingTranscriptionGate::decide()`:

1. **Silent** — ffmpeg `volumedetect` max volume below −50 dB → status `ready`, no transcript, note "No speech was detected"
   (no cost; reuses the existing no-speech state).
2. **Longer than 240 min** (e.g. an upload) → `failed`: "Longer than 4 hours. Split it and upload the parts separately."
3. **≤ 60 min and quota available** → charge + start transcription automatically (today's behaviour).
4. **Otherwise** (> 60 min, or quota short) → new status **`pending`** (stage `awaiting_confirmation`): audio kept,
   `audio_purge_after = now + pending_purge_days`. The Show page offers **Transcribe now** with the estimate
   ("≈ 3 h 10 min · ≈ ₱260"). `POST /meetings/{id}/transcribe` (manage): re-checks quotas and the per-meeting max, charges,
   clears the purge date, dispatches `TranscribeMeetingJob`. A non-admin over quota / over the per-meeting max is refused
   with the reason ("ask an administrator"); an administrator may confirm over quota.
5. `meetings:purge-audio` handles `pending` past its date: deletes the audio, status → `failed` with
   "Not transcribed in time; the audio was deleted." (no cost was incurred).

The existing **Retry** (failed meeting with audio) goes through the same charge step (quota-checked) instead of
bypassing it.

## 4. Waste guards (client)

**Idle guard:** the recorder tracks continuous silence on the mixed level meter (not while paused). After
`idle_minutes` (15) of silence the widget asks "Still recording?"; if unanswered for 2 more minutes it stops and finishes the
recording normally (audio so far is kept; the gate in §3 then applies). Settings value is delivered via the `meetings.quota`
response.

## 5. Observe — usage page and alerts

- `GET /meetings/usage` (`meetings.usage.view`): month selector, campus used/cap bar, per-user table (minutes, meetings,
  est. cost), last 6 months. Estimates use `config('meetings.usd_per_minute')` 0.024 and `php_per_usd` 58, labelled
  "estimate". Users with `meetings.settings.manage` also see the settings form (`PATCH /meetings/settings`, validated
  ranges). Sidebar gets a "Usage & limits" child under Meetings for users with `meetings.usage.view`.
- **Alerts:** when a charge moves campus usage across 80 % or 100 % for the month, every user holding
  `meetings.settings.manage` (Administrators) gets a notification once; a unique `(period, threshold)` row in
  `meeting_usage_alerts` prevents repeats.
- Backstop (owner action, not code): an AWS Budget alarm on the Transcribe line item.

## 6. Archive ("Delete")

`meetings`: `archived_at`, `archived_by` (nullable). `POST /meetings/{id}/archive` and `/restore` (organizer or Administrator;
allowed only when status is `ready`, `failed` or `pending` — never while recording/processing). The Show page has **Delete**
with the text "This moves the meeting to the archive. It is not erased — the organizer or an Administrator can restore it."
The Meetings list hides archived meetings by default and has an **Archived** filter. Archived meetings stay openable by
participants via link; audio retention is **unchanged** (archiving does not extend or cancel the purge date — transcript and
minutes are kept as today), and charged minutes stay counted. Access log gets `archive` / `restore` actions. There is no
hard-delete endpoint.

## 7. Data model (additive, blue-green safe)

`meetings`: `billable_minutes` int null, `charged_minutes` int default 0, `transcribe_started_at` timestamp null,
`max_duration_ms` bigint null, `archived_at` timestamp null, `archived_by` fk users null. New tables `meeting_settings`,
`meeting_usage_alerts`. Permission/role migration is idempotent. Old code ignores all of it; until the new code is live the
old policy still lets everyone record (acceptable for the short overlap).

## 8. Testing

Policy by permission; quota maths (month boundaries in app tz, failed-job release, archived still counted); start-of-recording
allowance and server enforcement of `max_duration_ms`; gate decisions (silent / >4 h / auto ≤60 / pending / quota-short);
confirm endpoint (success, over quota non-admin refused, admin override, cap per meeting); pending purge; retry charges;
alerts fire once per threshold; settings validation + permissions; archive/restore rules and list filtering; JS: idle-guard
timer logic (pure function with injectable clock). Real-ffmpeg test for `volumedetect` on a silent and a tone file.
Browser (owner): idle prompt, Transcribe-now flow, usage page, archive.

## 9. Risks

- Role defaults are my proposal — change them in the role admin without a deploy.
- Silent-detection threshold (−50 dB) may flag a very quiet room; the user can re-record, and a `volumedetect` mean/max
  is logged on the meeting for tuning.
- Charged minutes are an estimate of Transcribe billing (rounded up per meeting; Transcribe bills per second with a
  15-second minimum per job) — slightly conservative by design.
- Existing pilot meetings are not back-filled into usage (small volume).

## 10. Out of scope

Per-office budgets, email digests, hard delete, cost-per-model switching, Dyna/Bedrock cost accounting, AWS Budget creation.
