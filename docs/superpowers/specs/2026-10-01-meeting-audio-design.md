# Meeting Recorder — Playback Fix, Online-Meeting Capture, Upload a Recording

Date: 2026-10-01 · Branch: `feat/meeting-audio` (worktree `.claude/worktrees/meeting-audio`) · Builds on
`2026-09-30-meeting-recorder-design.md`.

## Intent

The owner wants (1) recorded meetings to play back, (2) to record an online meeting (Zoom / Google Meet) in the
same recording as their own microphone, and (3) to upload a finished recording (mp3, wav, m4a, mp4, …) and get the
same transcript + minutes. Stereo "You vs Others" channel separation was considered and is **out of scope**.

Success: a recording made on any supported device plays and seeks in Chrome, Edge, Firefox, Safari and iOS;
a Meet/Zoom-in-browser meeting is transcribed with both sides audible; an uploaded file flows through the existing
Transcribe → minutes pipeline.

## 1. Playback failure — diagnosis

Prod access log (2026-09-30): two `GET /meetings/2/audio → 206, 2 bytes` from an iPhone (CriOS / WebKit), each
followed by no further request. iOS sent its `Range: bytes=0-1` probe, got a correct answer, and never asked for
more → WebKit rejected the media. Causes, both addressed:

- `Cache-Control: private, no-store` on the audio response (iOS media loading is known to misbehave with `no-store`).
- Raw MediaRecorder WebM has no duration/cues and poor Apple-platform support; the `currentTime = 1e101` duration
  trick in `MeetingAudioPlayer.vue` is unverified.

Not provable without a device: the fix ships with a request to re-test on the iPhone; the prod log line (second
request with a larger range) is the evidence.

## 2. Design

### 2.1 Normalise all audio to AAC (.m4a) — fixes playback, feeds upload

`FinalizeMeetingJob` already assembles ordered parts into a temp file. A new step transcodes that file:

```
ffmpeg -i in -vn -ac 1 -ar 16000 -c:a aac -b:a 48k -movflags +faststart out.m4a
```

- New `App\Services\Meetings\AudioNormalizer` (wraps Symfony `Process`, 900 s timeout, `ffprobe` for duration).
  It runs only inside queue jobs: FPM disables `proc_open`, the CLI worker does not.
- Output is verified (exit 0, ffprobe duration > 0, S3 put === true, size check) before source parts are deleted.
  `Storage::disk('s3')` has `throw=false`: every S3 result is checked.
- Stored at `meetings/{id}/audio.m4a`; `meetings.audio_format = 'm4a'`. Transcribe is started with
  `MediaFormat = 'mp4'` (m4a) instead of `'webm'`.
- **Fallback (recordings only):** if transcoding fails, keep the stitched WebM (`audio.webm`,
  `audio_format = 'webm'`) so the meeting is still processed. **Uploads** that cannot be decoded fail with
  "This file could not be read as audio."
- `duration_ms` for uploads comes from ffprobe; recordings keep the client-reported sum.
- Streamer: `Content-Type` from `audio_format` (`audio/mp4` | `audio/webm`; null = webm for legacy rows);
  `Cache-Control: private, max-age=3600`.
- `MeetingAudioPlayer.vue`: apply the `1e101` hack only for legacy webm (`audio_format !== 'm4a'`).
- `php artisan meetings:normalize-audio {meeting}` converts an existing WebM meeting (e.g. #2) in place.
- Infra: static `ffmpeg` + `ffprobe` copied into the image (`COPY --from=mwader/static-ffmpeg:<pinned>`) in the prod
  `Dockerfile` and the dev `php/Dockerfile`. **Deploy only when the owner says so.**

### 2.2 Capture the online meeting (Option A — desktop Chrome / Edge)

Start dialog gets a checkbox "Also capture the online meeting (Meet / Zoom in the browser)", shown only when
`navigator.mediaDevices.getDisplayMedia` exists **and** the browser is Chromium desktop; otherwise a one-line note
points to "Upload a recording".

`useMeetingRecorder.start({ deviceId, captureMeeting })`:

1. Get the mic stream as today.
2. If `captureMeeting`: `getDisplayMedia({ video: true, audio: true, selfBrowserSurface: 'exclude' })`. If the result
   has **no audio track** (user forgot "Share tab audio"), stop it and fail with an instruction message; the mic
   stream is released and no meeting is created.
3. Web Audio graph: `mic → gain`, `tab → gain`, both into one `MediaStreamAudioDestinationNode`
   (`channelCount = 1`, explicit) → **one** `MediaRecorder` on `destination.stream`, Opus 48 kbps when capturing
   (32 kbps otherwise). The level meter analyser taps the mix. Result: one mixed mono track, so diarization and
   Taglish multi-language keep working and the backend pipeline is unchanged.
4. The display video track is kept alive (stopping it may end the share) but unused; all display tracks are stopped
   in `releaseMedia()`.
5. If the **tab audio track ends** (user clicks "Stop sharing"): continue with mic only and show a non-fatal notice
   on the widget. If the **mic** ends: existing `endEarly` behaviour.
6. Dialog hint: "Use headphones — otherwise your microphone re-records the other participants from your speakers."

Limits stated honestly in the UI/docs: Zoom **desktop app** and phones/Firefox/Safari cannot be captured this way →
use the upload feature. macOS cannot capture whole-screen system audio, only tab audio.

### 2.3 Upload a finished recording

Entry: "Upload a recording" button on `Meetings/Index.vue` → modal with file picker + the same fields as the start
dialog (title, **date held**, venue, agenda, language mode, participants, consent attestation — Data Privacy Act).

- Accepted: `.mp3 .wav .m4a .aac .mp4 .mov .webm .ogg .flac .mkv`; video files have audio extracted (`-vn`).
  Client pre-check on extension; the server decides by ffprobe (must contain an audio stream).
- **Multiple files per meeting** (a meeting recorded in several sittings): up to 20 files, 500 MB total, 4 h total
  decoded. Files are joined into ONE audio track in **recording-time order**:
  - Client shows the picked files as an ordered list with a detected timestamp each. Detection order:
    (1) a date-time embedded in the file name (Zoom `GMT20261001-013000_Recording…`, `2026-10-01 09.30.00`,
    `YYYYMMDD_HHMMSS`), (2) the file's `lastModified`. The list is sorted ascending by it; the user may correct any
    timestamp or move a file up/down before uploading (the confirmed order is what is sent).
  - Server re-checks with ffprobe `creation_time` tag when present and, only when it disagrees with the client by
    more than 1 minute, shows a warning on the Show page (order is never silently changed).
  - Each file is normalised separately, then joined with `ffmpeg -f concat -c copy` (all outputs share identical
    codec params). No silence is inserted between files; per-file offsets are stored in `meetings.upload_files`
    (JSON: name, recorded_at, start_ms, duration_ms) and Show lists "Part 1 — name — 09:30" so a reader can tell
    where each sitting starts. `started_at` defaults to the earliest `recorded_at`.
- Transport (Cloudflare WAF): client slices the file into **3 MB** pieces, each sent as base64 in a JSON body to
  `POST meetings/{id}/upload-parts` (`seq`, `audio_base64`); ≈ 4 MB JSON, under `client_max_body_size 20M` /
  `post_max_size`. Sequential, resumable retries per piece, progress bar. Throttle `40,1`.
- Server: new meeting `source = 'upload'`, `status = 'recording'` (meaning "receiving parts") reusing
  `meeting_audio_chunks` rows (`s3_key = meetings/{id}/parts/{seq}.bin`). `seq` is global and increasing across the
  files in confirmed order; a new `file_index` column records which file a piece belongs to; `POST meetings/{id}/finish` (existing)
  claims it and dispatches `FinalizeMeetingJob`, which concatenates → `AudioNormalizer` → same path as recordings.
- `started_at` = user-entered date held; `MeetingRecordingService::start` guard "one active recording" counts only
  `source = 'recording'`; uploads have their own guard (one in-flight upload per user). `meetings.active` (orphan
  recovery of the recorder widget) filters `source = 'recording'`.
- Stale sweep already closes an abandoned upload after 10 idle minutes (parts refresh `last_chunk_at`).
- Retention, access logging, policy, participants notification: unchanged (shared with recordings).
- Show page: "Uploaded recording" badge listing the parts (`upload_files`).

### 2.4 Schema (additive migration, blue-green safe)

`meetings`: `source` varchar(10) default `'recording'`, `audio_format` varchar(10) nullable, `upload_files` json
nullable (replaces the single `source_filename`). `meeting_audio_chunks`: `file_index` smallint unsigned default 0.
Old code ignores them; `down()` drops them.

## 3. Testing

- `AudioNormalizer`: real ffmpeg on tiny fixtures (webm/opus, mp3, wav, mp4 with video, a text file → fails);
  skipped when `ffmpeg` is absent.
- `FinalizeMeetingJob`: m4a stored + verified + parts deleted; transcode failure → recording falls back to webm,
  upload fails cleanly.
- Streamer/controller: m4a mime, `max-age`, ranges unchanged.
- Upload: part validation (browser-shaped data URL, size, seq), gap/chunk-0 handling, guard isolation from recording,
  `meetings.active` ignores uploads.
- Multi-file: 3 files supplied out of order → sorted by detected timestamp; user reorder honoured; concat yields the
  summed duration and correct `upload_files` offsets; one undecodable file fails the whole upload with its name.
- JS (`node --test`): part slicing + resumable queue; filename/lastModified timestamp detection and sorting.
- Browser (manual, owner): iPhone playback of a new recording; desktop Chrome mixed mic+Meet tab recording ≥ 10 min
  with the MIS tab in the background (verifies background-tab throttling does not drop chunks); real Taglish quality.

## 4. Risks

- iOS playback cause is inferred from logs, not reproduced — mitigated by both fixes; owner re-test required.
- Background-tab throttling of the recorder while the owner sits in the Meet tab (chunking is MediaRecorder-driven,
  heartbeat is 60 s; expected fine, must be verified).
- Stopping the display video track may end the share — hence it is kept alive; verify in browser.
- `mwader/static-ffmpeg` adds ~70 MB to the image; pinned tag, scanned by ECR on push.
- Worker transcode time for a 4 h file (~minutes) fits the 900 s job timeout; upload of 500 MB ≈ 170 requests, ~4 min.

## 5. Out of scope

Stereo / channel-identified transcription, meeting bot (Recall.ai), Google Meet Drive ingestion, Document
Picture-in-Picture recording controls.
