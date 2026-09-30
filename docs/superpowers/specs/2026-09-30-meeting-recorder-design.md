# Meeting Recorder & Minutes — Design

Date: 2026-09-30 · Status: draft for review · Scope: Phases 1–3 (no live captions)

## 1. Intent

Any employee can start a floating, always-available recorder from any Atlas page, record a meeting's
audio, and afterwards get a speaker-labelled transcript and AI-drafted minutes that they can edit,
approve, and print as an official document.

Decisions already made by the product owner:
- **Who records:** any employee (Parent/Student accounts excluded).
- **Language:** mixed English / Filipino (Taglish).
- **Audio retention:** delete audio 90 days after minutes are approved, or 30 days after the meeting is
  ready if never approved; transcript + minutes are kept.
- **Exports:** PDF and Word (.docx) both ship in Phase 3.
- **Bedrock region:** sending transcript text (not audio) to Bedrock `us-east-1` is accepted.
- **Live captions:** not needed. Transcription runs after the meeting ends.
- **Release scope:** Phases 1–3 (recorder + storage, transcription, minutes + print).

Non-goals (YAGNI): live captions, recording online-meeting/system audio (Zoom/Meet tab capture),
mobile-native app recording, cross-meeting search/analytics, voice-print speaker identification.

## 2. Verified facts about the current stack

- `SosFloatingButton.vue` is mounted once in `AdminLayout.vue`, so it persists across Inertia navigation.
  The recorder mounts the same way. `StudentPortalLayout` is out of scope.
- Cloudflare WAF blocks `multipart/form-data`; nginx caps bodies at 20 MB; PHP nginx rate limit is
  60 req/min. → audio must be uploaded as **base64 JSON chunks**, ~30 s each (≈2 req/min, ~100–250 KB each).
- S3 bucket `crcmis-mis-storage` is private → audio is served through an authenticated proxy route.
- Bedrock (`us-east-1`, Claude) is already wired for Dyna (`DynaBedrockClientFactory`).
- Amazon Transcribe answers read-only calls from account 971422671747 in `ap-southeast-1`
  (`list-transcription-jobs` OK). **Task 0 result (2026-09-30):** `StartTranscriptionJob` is permitted
  (no SCP block). Filipino's language code is **`tl-PH`** (Tagalog); `fil-PH` is rejected. Multi-language
  identification (`en-US` + `tl-PH`) **works together with speaker diarization**; the output JSON carries
  `speaker_label` and `language_code` on every item. Synthetic-voice test only — real Taglish accuracy is
  still unmeasured (quality gate, plan Task 13). Probe resources were deleted.
- ffmpeg is **not** installed in the dev container (and is not added).
- mPDF is installed; `phpoffice/phpword` is **not** and will be added in Phase 3 for Word export.

## 3. Architecture

```
Browser (AdminLayout)                     Laravel                         AWS
┌──────────────────────┐   30s chunks    ┌─────────────────────┐
│ MeetingRecorderWidget │ ─base64 JSON──▶ │ MeetingChunkController│──▶ S3 meetings/{id}/chunks/{seq}
│  useMeetingRecorder   │ ◀── ack ─────── │  (idempotent by seq) │
│  IndexedDB retry queue│                 └─────────────────────┘
└──────────┬───────────┘  POST /finish     ┌─────────────────────┐
           └────────────────────────────▶ │ FinalizeMeetingJob   │ stitch chunks → audio.webm (S3)
                                           │ TranscribeMeetingJob │──▶ Transcribe (diarization)
                                           │  (poll w/ release()) │◀── transcript JSON
                                           │ GenerateMinutesJob   │──▶ Bedrock (Claude, tool-use JSON)
                                           └─────────┬───────────┘
                          Echo private channel ◀─────┘ status: recording→processing→ready|failed
```

Units and responsibilities:

| Unit | Purpose | Depends on |
|---|---|---|
| `useMeetingRecorder` (composable, module-level state) | MediaRecorder lifecycle, chunking, retry queue, wake lock, waveform level | browser APIs, axios |
| `MeetingRecorderWidget.vue` | Floating pill ↔ expanded panel; start dialog with consent | composable |
| `MeetingRecordingService` | Create meeting, accept chunks (idempotent), finish, integrity check | S3 |
| `MeetingTranscriptionService` | Start/poll Transcribe job, parse to segments | AWS Transcribe |
| `MeetingMinutesService` | Bedrock prompt → structured minutes | Bedrock |
| `MeetingPdfService` | Official minutes PDF | mPDF |
| `MeetingRetentionCommand` | Scheduled audio purge | S3 |
| Meeting jobs (3) | Finalize, transcribe, minutes — each independently retryable | services |

Controllers stay thin (`Meetings\MeetingController`, `Meetings\MeetingChunkController`,
`Meetings\MeetingMinutesController`), all return `Inertia::render` for pages and JSON for the
recorder/API endpoints.

## 4. Recording (Phase 1)

**Widget.** Idle: small mic pill docked on the **left** mid-edge (SOS occupies right mid-edge). Click →
start dialog: title, attendees (internal users, searchable, multi-select), optional agenda, and a
**consent attestation** ("All participants have been informed that this meeting is being recorded").
Recording: pill expands to pulsing red dot, elapsed timer, live level meter (Web Audio `AnalyserNode`),
Pause/Resume, Stop. Position is verified by screenshot against SOS/chat before finalising.

**Capture.** `MediaRecorder` (`audio/webm;codecs=opus`, ~32 kbps mono, `timeslice` 30 000 ms).
All chunks come from one recorder session so byte-concatenation yields a valid WebM. Pause/Resume uses
`recorder.pause()/resume()` (same stream). Browsers where `MediaRecorder.isTypeSupported('audio/webm;codecs=opus')`
is false get a "use a current Chrome/Edge/Firefox/Safari 18.4+" notice; no ffmpeg fallback (YAGNI).

**Reliability.**
- Each chunk: `POST meetings/{meeting}/chunks {seq, audio_base64, duration_ms}`; server upserts by
  `(meeting_id, seq)` so retries are safe.
- Unsent chunks persist in IndexedDB and retry with backoff; UI shows "N chunks pending" if offline.
- Screen Wake Lock during recording; `beforeunload` guard; if the tab is closed, the server marks
  the recording (`ended_reason = interrupted`) after 10 min without chunks and still processes what it has.
- `POST meetings/{meeting}/finish {expected_chunks}` → `FinalizeMeetingJob` verifies all seq present;
  gaps are recorded (`gaps` JSON) and shown to the user rather than silently ignored.
- Mic permission denied / no device / device unplugged are distinct, actionable UI states.

**Limits.** Hard cap 4 hours per meeting. One active recording per user.

## 5. Transcription (Phase 2)

- `FinalizeMeetingJob` downloads chunks to `sys_get_temp_dir()`, concatenates in `seq` order, uploads a
  single `meetings/{id}/audio.webm`, then dispatches `TranscribeMeetingJob`.
- Transcribe job in `ap-southeast-1`: speaker diarization (max 10), output JSON to our bucket.
  Language strategy: multi-language identification with `LanguageOptions = [en-US, tl-PH]` plus
  diarization (verified accepted by the API). If the real-Taglish quality gate (plan Task 13) fails,
  fallback is the organizer picking one primary language (`language_mode` = `en-US` | `tl-PH`) at start.
- The job **polls with `release(30)`** (no long-held worker, no EventBridge dependency); failure sets
  `status=failed` with a retry button.
- Parsed into `meeting_transcript_segments` (speaker_label, start_ms, end_ms, text, confidence).
- Bedrock cleanup pass is **not** applied to the transcript itself — the transcript stays verbatim.
- Detail page: HTML5 audio player (proxy route with HTTP Range support) synced to the transcript —
  click a segment to seek, current segment highlighted; speakers renameable ("Speaker 2" → linked to
  an attendee) with rename applied to all segments.

## 6. Minutes (Phase 3)

- `MeetingMinutesService` calls Bedrock (Converse + tool-use forcing a JSON schema): summary, agenda
  items with discussion, decisions, action items (task, owner if stated, due date if stated), next
  meeting. Every decision/action carries `source_ms` (a transcript timestamp) so reviewers can jump
  to evidence.
- Prompt rules: use only what is in the transcript; leave owner/due blank when not stated; never
  invent attendees; write in formal Philippine government-minutes register, English output, keeping
  Filipino quotations verbatim. Transcripts up to ~3 h fit one call; longer ones use a
  chunk-summarise-then-merge pass (only if Task 0 shows a real need).
- **AI-drafted banner** on the page and a "Draft — not yet approved" watermark on PDF until approved.
- Editing: all sections editable inline; "Regenerate" (confirm — overwrites unapproved edits) ;
  status `draft → approved` by the organizer (approval stamps `approved_at`, `approved_by`; further
  edits after approval create a new revision — no silent mutation).
- Action items are rows (`meeting_action_items`) with owner (user), due date, done flag.

**Print/PDF.** `MeetingPdfService` (mPDF, `tempDir = sys_get_temp_dir()`): campus letterhead (reuse the
existing office-document letterhead pattern from `ITJobRequestPdfService`/ALP), title/date/venue,
attendees present, agenda + discussion, decisions, action-items table, signature blocks (Secretary /
Presiding officer), optional transcript appendix (toggle). Navy on white, no purple/gradient
template look. Browser-print of the minutes page uses the same content.
**Word (.docx):** `MeetingDocxService` using `phpoffice/phpword` (new composer dependency, approved),
same content/sections as the PDF, generated to `sys_get_temp_dir()` and streamed, never stored.

## 7. Data model (all additive; blue-green safe)

- `meetings`: id, organizer_id (users), title, agenda, venue, language_mode, status
  (`recording|processing|ready|failed`), stage (`stitching|transcribing|minutes`), started_at, ended_at,
  ended_reason (`user_stop|interrupted`), last_chunk_at, duration_ms, chunk_count,
  gaps (json), audio_s3_key, audio_purge_after (date), consent_attested_at, transcribe_job_name,
  speaker_names (json map `spk_0` → display name), error_message, timestamps.
- `meeting_participants`: meeting_id, user_id.
- `meeting_audio_chunks`: meeting_id, seq, s3_key, bytes, duration_ms; unique (meeting_id, seq).
- `meeting_transcript_segments`: meeting_id, idx, speaker_label, start_ms, end_ms, text, confidence.
- `meeting_minutes`: meeting_id, revision, status (`draft|approved`), content (json), generated_by
  (`ai|user`), approved_by, approved_at.
- `meeting_action_items`: meeting_id, minutes_id, task, owner_id, owner_name, due_date, done_at, source_ms.
- `meeting_access_logs`: meeting_id, user_id, action (`view|audio|export`), created_at — DPA audit trail.

Keys: all S3 keys under `meetings/{id}/…`, private, `Storage::disk('s3')` only.

## 8. Permissions, privacy, security

- Authorization (no new permission strings — "any employee" is a status, not a grant): `MeetingPolicy`.
  Recording requires an employee account (`User::employees()` — excludes Parent/Student). Administrator
  (`isSuperAdmin()`) sees all meetings. This avoids a seeder that production never auto-runs.
- Visibility: organizer + listed participants + Administrator. Enforced by a policy on every route
  including the audio proxy and PDF.
- **Consent & DPA:** consent attestation is stored (`consent_attested_at`); participants get an
  in-app notification that they were listed on a recorded meeting; recording state is always visible
  in the widget. Access is audit-logged. Retention job enforces the 90-day rule (§ below).
- Retention: `audio_purge_after = approved_at + 90 days`; meetings never approved purge audio at
  ready + 30 days (owner decision). Approving later recomputes the date to approved_at + 90 days
  only if the audio still exists. Scheduled command deletes S3 audio + chunks and
  nulls `audio_s3_key`; transcript and minutes remain.
- Region note: audio and transcript stay in `ap-southeast-1` until minutes generation, where the
  **transcript text** (not audio) is sent to Bedrock in `us-east-1`. Task 0 checks whether an
  ap-region inference profile is available; otherwise this is documented in the consent notice.
- IAM: ECS task role gains `transcribe:StartTranscriptionJob|GetTranscriptionJob|DeleteTranscriptionJob`
  and S3 access to `meetings/*`. Applied through the existing infra process, not inline in code.
- Transcribe jobs are deleted after the output is ingested; job names contain only the meeting id.

## 9. Delivery plan

Task 0 (spike, no product code) — **DONE 2026-09-30**: `StartTranscriptionJob` permitted; multi-language
ID + diarization + `tl-PH` accepted; ffmpeg absent (dropped); Bedrock stays `us-east-1` (owner accepted).
Outstanding: judging accuracy on a real Taglish recording = quality gate in Phase 2 (plan Task 13).

- **Phase 1 — Recorder & storage:** migrations, permissions seeder, chunk/finish endpoints, recorder
  composable + widget, meetings list/detail shell, audio proxy, sidebar nav entry (explicit task —
  see SOS lesson), tests (service + policy + chunk idempotency; Vue verified in browser).
- **Phase 2 — Transcription:** finalize + transcribe jobs, segment parsing, transcript viewer with
  audio sync and speaker rename, status broadcasting, failure/retry handling.
- **Phase 3 — Minutes & print:** Bedrock minutes service, editor, approval/revisioning, action items,
  PDF, Word export, retention command + schedule.

Each phase ships independently and is deployed only when the owner says so. Blue-green rule: every
migration is additive; no destructive change.

## 10. Testing

- PHP: chunk idempotency and gap detection; finalize stitching order; Transcribe JSON → segments
  parser (fixture); minutes JSON schema validation and "no invention" guard on empty owner/due;
  policy matrix (organizer / participant / other employee / admin); retention command; PDF renders.
  AWS clients faked behind the service interfaces. Tests run against `bugsaymis_test` with
  `OTEL_SDK_DISABLED=true`.
- Frontend: manual click-through in Chrome (mic permission, pause/resume, navigation mid-recording,
  offline→online chunk flush, stop→processing→ready), plus screenshot check of widget placement.
- End-to-end: one real 3–5 min Taglish recording through the full pipeline in dev before any deploy.

## 11. Resolved / remaining
Resolved by owner 2026-09-30: Word export yes; unapproved audio purged 30 days after ready;
Bedrock `us-east-1` transcript text accepted.
Remaining: Task 0 outcome may require switching the transcription engine (§5).
