# Meeting Audio (Playback Fix, Online-Meeting Capture, Multi-file Upload) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make recorded meetings play on every device, let a desktop Chrome/Edge user record the Meet/Zoom-web tab together with their microphone, and let users upload one or several finished recordings (joined in recording-time order) into the existing transcript + minutes pipeline.

**Architecture:** All audio (live recording or uploaded) is normalised to one mono AAC `.m4a` by the queue worker through a new `AudioNormalizer` (ffmpeg/ffprobe via Symfony `Process`). Uploads reuse the chunk table (`file_index` column) and `FinalizeMeetingJob`; the Finalize job gains a per-file normalise + concat branch. Tab capture mixes mic + tab audio in Web Audio into ONE `MediaRecorder`, so the backend is unchanged.

**Tech Stack:** Laravel 12 / PHP 8.4, Symfony Process, ffmpeg (static build), AWS S3 + Transcribe, Vue 3 `<script setup>` + Inertia, `node --test` for JS, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-10-01-meeting-audio-design.md` (read it first; this plan implements it).

## Global Constraints

- Branch/worktree: `feat/meeting-audio` at `.claude/worktrees/meeting-audio`. Run every command from that directory. **Do not deploy, push, or merge** — the owner decides.
- Files are NEVER sent as multipart: base64 JSON only (Cloudflare WAF blocks multipart). Pieces are **3 MB raw** (`3 * 1024 * 1024`), server accepts ≤ **4 MiB** decoded per piece.
- S3: `Storage::disk('s3')` only; it is configured `'throw' => false` — every `put/get/delete/size` result must be checked (`put(...) !== true`, `get` is string, etc.). Never delete source parts before the output is verified.
- Upload limits: **20 files, 500 MB total (524 288 000 bytes), 4 h decoded**. Accepted extensions: `.mp3 .wav .m4a .aac .mp4 .mov .webm .ogg .flac .mkv`.
- m4a output: `ffmpeg -nostdin -y -v error -i IN -vn -ac 1 -c:a aac -b:a 48k -movflags +faststart -f mp4 OUT`. Transcribe `MediaFormat`: `mp4` for m4a, `webm` for legacy.
- `ffmpeg`/`proc_open` run only inside queue jobs or artisan commands (FPM `disable_functions` includes `proc_open`; web requests must never call the normaliser).
- Audio response header: `Cache-Control: private, max-age=3600` (NOT `no-store`).
- Migrations are additive and resumable (`Schema::hasColumn` guards) with a `down()`.
- Timestamps sent by the browser are ISO-8601 UTC; convert with `->setTimezone(config('app.timezone'))` before saving (Eloquent does not convert a Carbon's timezone on save).
- Vue: plain JS, `<script setup>`, Tailwind conventions from CLAUDE.md, Heroicons outline, Philippine locale (`en-PH`) for dates. Stage files by name — never `git add -A` / `.`.
- Commit trailer on every commit:
  `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>` and `Claude-Session: https://claude.ai/code/session_011fpsCurcLHkfSXo2LJKpW8`.
- Test command (container mounts the main checkout, so the worktree path is nested; own test schema avoids contention with other sessions; `env` prefix keeps the variables on the php process):
  `cd /Users/junlou/bugsaymis-docker && docker compose exec -T php bash -c "cd /var/www/html/bugsaymis/.claude/worktrees/meeting-audio && env OTEL_SDK_DISABLED=true DB_DATABASE=bugsaymis_test_meetings php artisan test <args>"` — abbreviated below as `ARTISAN_TEST <args>`.
- JS tests: `npm run test:js` from the worktree (uses `node --test`).

## Review Focus

1. A file with an allowed extension but non-audio content (a `.txt` renamed `.mp3`): upload must fail the meeting immediately, naming the file, with NO retry loop (Task 6).
2. Two files whose detected timestamps are identical or whose names contain no date: order must be stable (by modified time, then natural name order) and user-adjustable (Task 7).
3. User clicks the browser share dialog but forgets "Also share tab audio": no meeting is created, mic and display streams are released, and a clear instruction is shown (Task 9).
4. User clicks "Stop sharing" mid-meeting: recording continues with the mic and a notice appears; it must not end the recording (Task 9).
5. Upload abandoned half-way (tab closed): the stale sweep fails it as "incomplete" and never stitches a partial file; legacy/null `source` rows behave as recordings (Task 5).

---

### Task 0: Worktree setup and baseline

**Files:** none committed.

- [ ] **Step 1: Make the worktree runnable**

```bash
cd /Users/junlou/bugsaymis-docker/src/bugsaymis/.claude/worktrees/meeting-audio
cp -R ../../../vendor vendor          # a COPY: a symlink would autoload the main checkout's app/ instead of this worktree's
cp ../../../.env .env
ln -s ../../../node_modules node_modules
mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/framework/testing storage/logs bootstrap/cache
cd /Users/junlou/bugsaymis-docker && docker compose exec -T mysql mysql -uroot -proot -e 'CREATE DATABASE IF NOT EXISTS bugsaymis_test_meetings'
```

- [ ] **Step 2: Baseline run of the meetings tests**

Run: `ARTISAN_TEST tests/Feature/Meetings` (first run migrates the fresh schema, ~2 min) and `npm run test:js`.
Expected: all PASS. If a file is missing (e.g. a `storage/` subfolder), create it and rerun. Record any pre-existing failures here before changing code.

- [ ] **Step 3: Check `ffmpeg` in the dev container**

Run: `cd /Users/junlou/bugsaymis-docker && docker compose exec -T php ffmpeg -version | head -1`
If missing, install it for this session only: `docker compose exec -T php bash -c "apt-get update && apt-get install -y ffmpeg"` (lost on container recreate; the permanent change is Task 2's Dockerfile edit). ffmpeg-dependent tests skip themselves when it is absent, so do not skip this step if you want them to run.

---

### Task 1: Schema and model additions

**Files:**
- Create: `database/migrations/2026_10_01_090000_add_meeting_audio_source_columns.php`
- Modify: `app/Models/Meetings/Meeting.php`, `app/Models/Meetings/MeetingAudioChunk.php`
- Test: `tests/Feature/Meetings/MeetingAudioColumnsTest.php`

**Interfaces:**
- Produces: `meetings.source` (`'recording'|'upload'`, default `'recording'`), `meetings.audio_format` (`'m4a'|'webm'|null`), `meetings.upload_files` (JSON list of `{index,name,size,recorded_at,creation_time?,start_ms?,duration_ms?}`), `meeting_audio_chunks.file_index` (default 0). `Meeting::audioMime(): string`, `Meeting::isUpload(): bool`, `Meeting::uploadOrderDiffers(): bool`.

- [ ] **Step 1: Write the failing test**

```php
<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeetingAudioColumnsTest extends TestCase
{
    use RefreshDatabase;

    private function meeting(array $extra = []): Meeting
    {
        return Meeting::create(array_merge([
            'organizer_id' => User::factory()->create()->id, 'title' => 'T', 'started_at' => now(),
        ], $extra));
    }

    public function test_defaults_to_a_recording_with_legacy_webm_mime(): void
    {
        $m = $this->meeting()->fresh();
        $this->assertSame('recording', $m->source);
        $this->assertFalse($m->isUpload());
        $this->assertNull($m->audio_format);
        $this->assertSame('audio/webm', $m->audioMime());
    }

    public function test_m4a_mime_and_upload_files_cast(): void
    {
        $m = $this->meeting(['source' => 'upload', 'audio_format' => 'm4a', 'upload_files' => [['index' => 0, 'name' => 'a.mp3']]])->fresh();
        $this->assertTrue($m->isUpload());
        $this->assertSame('audio/mp4', $m->audioMime());
        $this->assertSame('a.mp3', $m->upload_files[0]['name']);
    }

    public function test_upload_order_differs_only_when_every_file_has_a_creation_time_and_order_disagrees(): void
    {
        $m = $this->meeting(['source' => 'upload', 'upload_files' => [
            ['index' => 0, 'creation_time' => '2026-10-01T10:00:00+00:00'],
            ['index' => 1, 'creation_time' => '2026-10-01T09:00:00+00:00'],
        ]]);
        $this->assertTrue($m->uploadOrderDiffers());

        $m->upload_files = [['index' => 0, 'creation_time' => '2026-10-01T09:00:00+00:00'], ['index' => 1, 'creation_time' => '2026-10-01T10:00:00+00:00']];
        $this->assertFalse($m->uploadOrderDiffers());

        $m->upload_files = [['index' => 0, 'creation_time' => '2026-10-01T10:00:00+00:00'], ['index' => 1, 'creation_time' => null]];
        $this->assertFalse($m->uploadOrderDiffers());
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `ARTISAN_TEST tests/Feature/Meetings/MeetingAudioColumnsTest.php`
Expected: FAIL (unknown column `source` / undefined method).

- [ ] **Step 3: Migration**

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Each column is guarded separately so a partially-applied run can resume.
    public function up(): void
    {
        if (! Schema::hasColumn('meetings', 'source')) {
            Schema::table('meetings', fn (Blueprint $t) => $t->string('source', 10)->default('recording')->after('language_mode'));
        }
        if (! Schema::hasColumn('meetings', 'audio_format')) {
            Schema::table('meetings', fn (Blueprint $t) => $t->string('audio_format', 10)->nullable()->after('audio_s3_key'));
        }
        if (! Schema::hasColumn('meetings', 'upload_files')) {
            Schema::table('meetings', fn (Blueprint $t) => $t->json('upload_files')->nullable()->after('audio_format'));
        }
        if (! Schema::hasColumn('meeting_audio_chunks', 'file_index')) {
            Schema::table('meeting_audio_chunks', fn (Blueprint $t) => $t->unsignedSmallInteger('file_index')->default(0)->after('seq'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('meeting_audio_chunks', 'file_index')) {
            Schema::table('meeting_audio_chunks', fn (Blueprint $t) => $t->dropColumn('file_index'));
        }
        foreach (['upload_files', 'audio_format', 'source'] as $col) {
            if (Schema::hasColumn('meetings', $col)) {
                Schema::table('meetings', fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
```

- [ ] **Step 4: Model changes**

In `Meeting.php`: add `'source', 'audio_format', 'upload_files'` to `$fillable`, `'upload_files' => 'array'` to `$casts`, and these methods (place after `unapprovedPurgeDate()`):

```php
    public function isUpload(): bool
    {
        return $this->source === 'upload';
    }

    /** Rows created before normalisation have a null format and hold raw MediaRecorder WebM. */
    public function audioMime(): string
    {
        return $this->audio_format === 'm4a' ? 'audio/mp4' : 'audio/webm';
    }

    /**
     * True when every uploaded file carries an embedded creation time and sorting by it would give a different
     * order from the one the uploader confirmed. Advisory only — the order is never changed silently.
     */
    public function uploadOrderDiffers(): bool
    {
        $files = collect($this->upload_files ?? []);
        if ($files->count() < 2 || $files->contains(fn ($f) => empty($f['creation_time']))) {
            return false;
        }
        $byTime = $files->sortBy(fn ($f) => strtotime($f['creation_time']))->pluck('index')->values()->all();

        return $byTime !== $files->pluck('index')->values()->all();
    }
```

In `MeetingAudioChunk.php`: `$fillable = ['meeting_id', 'seq', 'file_index', 's3_key', 'bytes', 'duration_ms'];`

- [ ] **Step 5: Run the test, then the whole meetings suite**

Run: `ARTISAN_TEST tests/Feature/Meetings` — Expected: all PASS (migration runs via RefreshDatabase).

- [ ] **Step 6: Commit**

```bash
git add database/migrations/2026_10_01_090000_add_meeting_audio_source_columns.php app/Models/Meetings/Meeting.php app/Models/Meetings/MeetingAudioChunk.php tests/Feature/Meetings/MeetingAudioColumnsTest.php
git commit -m "feat(meetings): source/audio_format/upload_files columns for normalised audio and uploads"
```

---

### Task 2: AudioNormalizer service and ffmpeg in the images

**Files:**
- Create: `app/Services/Meetings/AudioNormalizer.php`, `app/Services/Meetings/AudioNormalizeException.php`, `tests/Support/FakeAudioNormalizer.php`
- Modify: `Dockerfile` (prod; after the `COPY --from=composer` line)
- Test: `tests/Feature/Meetings/AudioNormalizerTest.php`
- Outside the repo (not committed): `/Users/junlou/bugsaymis-docker/php/Dockerfile` (dev image)

**Interfaces:**
- Produces (all on `App\Services\Meetings\AudioNormalizer`, resolvable with `app()`):
  - `available(): bool`
  - `normalize(string $inPath, string $outPath): int` — writes m4a to `$outPath`, returns duration in ms (>0) or throws `AudioNormalizeException`.
  - `concat(array $m4aPaths, string $outPath): int` — joins identical-codec m4a files, returns total duration ms.
  - `creationTime(string $path): ?\Carbon\CarbonImmutable` — embedded `creation_time` tag or null.
- `Tests\Support\FakeAudioNormalizer` (extends the real class, deterministic, no ffmpeg): `normalize` throws `AudioNormalizeException` when the input content starts with `BAD`; otherwise writes `M4A(<content>)` and returns `strlen(content) * 1000` ms; `concat` writes the contents joined with `+` and returns the sum of the recorded durations; `creationTimes` (public array `path-content => ISO string`) drives `creationTime()` keyed by the input file's content; `available()` returns `$this->isAvailable` (public bool, default true).

- [ ] **Step 1: Fake and failing tests**

`tests/Support/FakeAudioNormalizer.php`:

```php
<?php

namespace Tests\Support;

use App\Services\Meetings\AudioNormalizeException;
use App\Services\Meetings\AudioNormalizer;
use Carbon\CarbonImmutable;

class FakeAudioNormalizer extends AudioNormalizer
{
    public bool $isAvailable = true;
    /** @var array<string,string> input content => ISO creation time */
    public array $creationTimes = [];
    /** @var array<string,int> output path => ms */
    private array $durations = [];

    public function available(): bool
    {
        return $this->isAvailable;
    }

    public function normalize(string $inPath, string $outPath): int
    {
        $content = (string) file_get_contents($inPath);
        if (str_starts_with($content, 'BAD')) {
            throw new AudioNormalizeException('not audio');
        }
        file_put_contents($outPath, "M4A({$content})");

        return $this->durations[$outPath] = strlen($content) * 1000;
    }

    public function concat(array $m4aPaths, string $outPath): int
    {
        file_put_contents($outPath, implode('+', array_map('file_get_contents', $m4aPaths)));

        return $this->durations[$outPath] = array_sum(array_map(fn ($p) => $this->durations[$p] ?? 0, $m4aPaths));
    }

    public function creationTime(string $path): ?CarbonImmutable
    {
        $iso = $this->creationTimes[(string) file_get_contents($path)] ?? null;

        return $iso ? CarbonImmutable::parse($iso) : null;
    }
}
```

`tests/Feature/Meetings/AudioNormalizerTest.php` (real ffmpeg; skipped when absent):

```php
<?php

namespace Tests\Feature\Meetings;

use App\Services\Meetings\AudioNormalizeException;
use App\Services\Meetings\AudioNormalizer;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AudioNormalizerTest extends TestCase
{
    private AudioNormalizer $n;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->n = new AudioNormalizer();
        if (! $this->n->available()) {
            $this->markTestSkipped('ffmpeg is not installed in this environment.');
        }
        $this->dir = sys_get_temp_dir().'/norm'.uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            array_map('unlink', glob($this->dir.'/*'));
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function make(string $name, array $args): string
    {
        $path = "{$this->dir}/{$name}";
        $p = new Process(array_merge(['ffmpeg', '-nostdin', '-y', '-v', 'error'], $args, [$path]));
        $p->run();
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return $path;
    }

    private function tone(string $name, string $codec, float $seconds = 2): string
    {
        return $this->make($name, ['-f', 'lavfi', '-i', "sine=frequency=440:duration={$seconds}", '-c:a', $codec]);
    }

    public function test_normalises_webm_mp3_wav_and_mp4_with_video(): void
    {
        $cases = [
            $this->tone('a.webm', 'libopus'),
            $this->tone('a.mp3', 'libmp3lame'),
            $this->tone('a.wav', 'pcm_s16le'),
            $this->make('a.mp4', ['-f', 'lavfi', '-i', 'color=c=black:s=64x64:d=2', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=2', '-c:v', 'mpeg4', '-c:a', 'aac', '-shortest']),
        ];
        foreach ($cases as $in) {
            $out = "{$this->dir}/out-".basename($in).'.m4a';
            $ms = $this->n->normalize($in, $out);
            $this->assertEqualsWithDelta(2000, $ms, 300, basename($in));
            $this->assertGreaterThan(0, filesize($out));
        }
    }

    public function test_rejects_non_audio(): void
    {
        $txt = "{$this->dir}/fake.mp3";
        file_put_contents($txt, 'this is not audio');
        $this->expectException(AudioNormalizeException::class);
        $this->n->normalize($txt, "{$this->dir}/o.m4a");
    }

    public function test_concat_sums_durations(): void
    {
        $a = "{$this->dir}/a.m4a";
        $b = "{$this->dir}/b.m4a";
        $this->n->normalize($this->tone('a.wav', 'pcm_s16le', 2), $a);
        $this->n->normalize($this->tone('b.wav', 'pcm_s16le', 3), $b);
        $ms = $this->n->concat([$a, $b], "{$this->dir}/joined.m4a");
        $this->assertEqualsWithDelta(5000, $ms, 400);
    }

    public function test_creation_time_is_null_when_the_tag_is_absent(): void
    {
        $this->assertNull($this->n->creationTime($this->tone('a.wav', 'pcm_s16le')));
    }
}
```

- [ ] **Step 2: Run to verify it fails** — `ARTISAN_TEST tests/Feature/Meetings/AudioNormalizerTest.php` → FAIL (class not found).

- [ ] **Step 3: Implement**

`AudioNormalizeException.php`:

```php
<?php

namespace App\Services\Meetings;

class AudioNormalizeException extends \RuntimeException {}
```

`AudioNormalizer.php`:

```php
<?php

namespace App\Services\Meetings;

use Carbon\CarbonImmutable;
use Symfony\Component\Process\Process;

/** ffmpeg/ffprobe wrapper. Queue/CLI only: FPM disables proc_open. */
class AudioNormalizer
{
    private const TIMEOUT = 900;

    public function __construct(private string $ffmpeg = 'ffmpeg', private string $ffprobe = 'ffprobe') {}

    public function available(): bool
    {
        try {
            $p = new Process([$this->ffmpeg, '-version']);
            $p->run();

            return $p->isSuccessful();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function normalize(string $inPath, string $outPath): int
    {
        $this->run([$this->ffmpeg, '-nostdin', '-y', '-v', 'error', '-i', $inPath, '-vn', '-ac', '1', '-c:a', 'aac',
            '-b:a', '48k', '-movflags', '+faststart', '-f', 'mp4', $outPath]);

        return $this->durationMs($outPath);
    }

    public function concat(array $m4aPaths, string $outPath): int
    {
        $list = tempnam(sys_get_temp_dir(), 'cat');
        try {
            file_put_contents($list, implode("\n", array_map(
                fn ($p) => "file '".str_replace("'", "'\\''", $p)."'", $m4aPaths
            ))."\n");
            $this->run([$this->ffmpeg, '-nostdin', '-y', '-v', 'error', '-f', 'concat', '-safe', '0', '-i', $list,
                '-c', 'copy', '-movflags', '+faststart', '-f', 'mp4', $outPath]);
        } finally {
            @unlink($list);
        }

        return $this->durationMs($outPath);
    }

    public function creationTime(string $path): ?CarbonImmutable
    {
        try {
            $tag = $this->probe($path)['format']['tags']['creation_time'] ?? null;

            return $tag ? CarbonImmutable::parse($tag) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function durationMs(string $path): int
    {
        $seconds = (float) ($this->probe($path)['format']['duration'] ?? 0);
        if ($seconds <= 0) {
            throw new AudioNormalizeException('The converted audio has no duration.');
        }

        return (int) round($seconds * 1000);
    }

    private function probe(string $path): array
    {
        $out = $this->run([$this->ffprobe, '-v', 'error', '-print_format', 'json', '-show_format', $path]);

        return json_decode($out, true) ?: [];
    }

    private function run(array $command): string
    {
        $p = new Process($command);
        $p->setTimeout(self::TIMEOUT);
        try {
            $p->run();
        } catch (\Throwable $e) {
            throw new AudioNormalizeException($e->getMessage(), 0, $e);
        }
        if (! $p->isSuccessful()) {
            throw new AudioNormalizeException(trim($p->getErrorOutput()) ?: 'ffmpeg failed.');
        }

        return $p->getOutput();
    }
}
```

- [ ] **Step 4: Run tests** — `ARTISAN_TEST tests/Feature/Meetings/AudioNormalizerTest.php` → PASS (or 4 skipped if ffmpeg absent; if skipped, do Task 0 Step 3 and rerun — the normaliser must be proven against real ffmpeg before moving on).

- [ ] **Step 5: Put ffmpeg in the images**

Verify the tag exists: `docker manifest inspect mwader/static-ffmpeg:7.1 >/dev/null && echo ok` (pick another published tag if not). In the repo `Dockerfile`, directly after `COPY --from=composer:latest /usr/bin/composer /usr/bin/composer` add:

```dockerfile
# Static ffmpeg/ffprobe for meeting audio normalisation (queue worker only; FPM has proc_open disabled).
COPY --from=mwader/static-ffmpeg:7.1 /ffmpeg /ffprobe /usr/local/bin/
```

Add the same `COPY --from=...` line to `/Users/junlou/bugsaymis-docker/php/Dockerfile` (dev image; outside this repo, so not part of the commit — tell the owner it needs `docker compose build php` to become permanent).

- [ ] **Step 6: Commit**

```bash
git add app/Services/Meetings/AudioNormalizer.php app/Services/Meetings/AudioNormalizeException.php tests/Support/FakeAudioNormalizer.php tests/Feature/Meetings/AudioNormalizerTest.php Dockerfile
git commit -m "feat(meetings): AudioNormalizer (ffmpeg → mono AAC m4a) and ffmpeg in the prod image"
```

---

### Task 3: Finalize recordings to m4a, Transcribe MediaFormat

**Files:**
- Modify: `app/Jobs/Meetings/FinalizeMeetingJob.php`, `app/Services/Meetings/MeetingTranscriptionService.php:20-27`
- Test: `tests/Feature/Meetings/FinalizeMeetingJobTest.php` (add tests), `tests/Feature/Meetings/MeetingTranscriptionTest.php` (add test)

**Interfaces:**
- Consumes: `AudioNormalizer` (Task 2) resolved through `app(AudioNormalizer::class)`; `Tests\Support\FakeAudioNormalizer`.
- Produces: after Finalize, `meetings.audio_s3_key = meetings/{id}/audio.m4a` + `audio_format='m4a'` when normalisation succeeds; otherwise `audio.webm` + `audio_format='webm'`. Protected helper structure in the job that Task 6 extends: `handle()` → assembles each file group into a temp file (`$assembled[fileIndex] = path`) → `buildRecording()` / (Task 6) `buildUpload()` → verified upload to S3.

- [ ] **Step 1: Failing tests**

Append to `FinalizeMeetingJobTest` (add `use Tests\Support\FakeAudioNormalizer;` and `use App\Services\Meetings\AudioNormalizer;`):

```php
    public function test_recording_is_normalised_to_m4a_when_ffmpeg_works(): void
    {
        $this->app->instance(AudioNormalizer::class, new FakeAudioNormalizer());
        $m = $this->processingMeeting([0 => 'AAA', 1 => 'BBB']);

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame("meetings/{$m->id}/audio.m4a", $m->audio_s3_key);
        $this->assertSame('m4a', $m->audio_format);
        $this->assertSame('M4A(AAABBB)', Storage::disk('s3')->get($m->audio_s3_key));
        $this->assertSame(0, $m->chunks()->count());
    }

    public function test_recording_falls_back_to_the_raw_webm_when_ffmpeg_is_unavailable(): void
    {
        $fake = new FakeAudioNormalizer();
        $fake->isAvailable = false;
        $this->app->instance(AudioNormalizer::class, $fake);
        $m = $this->processingMeeting([0 => 'AAA', 1 => 'BBB']);

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame("meetings/{$m->id}/audio.webm", $m->audio_s3_key);
        $this->assertSame('webm', $m->audio_format);
        $this->assertSame('AAABBB', Storage::disk('s3')->get($m->audio_s3_key));
    }

    public function test_recording_falls_back_to_webm_when_the_conversion_fails(): void
    {
        $this->app->instance(AudioNormalizer::class, new FakeAudioNormalizer());
        $m = $this->processingMeeting([0 => 'BAD-bytes']);

        (new FinalizeMeetingJob($m->id))->handle();

        $this->assertSame('webm', $m->fresh()->audio_format);
    }
```

The pre-existing `test_stitches_chunks_in_seq_order_and_cleans_up` keeps passing through the fallback (no ffmpeg or conversion of `AAABBBCCC` fails) and must not be edited except: it should additionally assert `$this->assertSame('webm', $m->audio_format);` — add that line.

Append to `MeetingTranscriptionTest`:

```php
    public function test_media_format_follows_the_stored_audio_format(): void
    {
        $seen = [];
        $client = Mockery::mock(TranscribeServiceClient::class);
        $client->shouldReceive('startTranscriptionJob')->twice()->andReturnUsing(function ($p) use (&$seen) {
            $seen[] = $p['MediaFormat'];

            return new Result([]);
        });
        $svc = $this->service($client);
        $u = User::factory()->create();

        foreach (['m4a' => 'mp4', null => 'webm'] as $format => $expected) {
            $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'T', 'started_at' => now(),
                'audio_s3_key' => 'meetings/1/audio', 'audio_format' => $format ?: null]);
            $svc->start($m);
        }

        $this->assertSame(['mp4', 'webm'], $seen);
    }
```

- [ ] **Step 2: Run** — `ARTISAN_TEST tests/Feature/Meetings/FinalizeMeetingJobTest.php tests/Feature/Meetings/MeetingTranscriptionTest.php` → new tests FAIL.

- [ ] **Step 3: Rewrite `FinalizeMeetingJob::handle()`**

Replace the body of the `try` block (keep the lock, the guard `if (! $meeting || ...) return;`, `failed()`, `$tries/$timeout`). Add imports: `App\Services\Meetings\AudioNormalizeException`, `App\Services\Meetings\AudioNormalizer`, `Illuminate\Support\Facades\Log`. New code:

```php
    /** @var string[] temp files removed in finally */
    private array $temps = [];

    public function handle(): void
    {
        $lock = Cache::lock("meeting-finalize:{$this->meetingId}", $this->timeout + 60);
        if (! $lock->get()) {
            return;
        }

        try {
            $meeting = Meeting::find($this->meetingId);
            if (! $meeting || $meeting->status !== Meeting::STATUS_PROCESSING || $meeting->audio_s3_key) {
                return;
            }

            // s3 is configured with 'throw' => false: a failed read/write returns null/false instead of
            // throwing. Treat both as errors, and delete the source chunks only after the assembled file is
            // verified — otherwise a transient S3 hiccup would destroy the only copy of the meeting.
            $disk = Storage::disk('s3');
            $chunks = $meeting->chunks()->orderBy('seq')->get();
            $assembled = $this->assemble($disk, $meeting, $chunks);

            $normalizer = app(AudioNormalizer::class);
            [$finalPath, $format, $durationMs, $uploadFiles] = $meeting->isUpload()
                ? $this->buildUpload($meeting, $assembled, $normalizer)
                : $this->buildRecording($assembled[0], $normalizer);

            $key = "meetings/{$meeting->id}/audio.{$format}";
            $in = fopen($finalPath, 'rb');
            $stored = $disk->put($key, $in);
            fclose($in);
            clearstatcache(true, $finalPath);
            if ($stored !== true || $disk->size($key) !== filesize($finalPath)) {
                throw new \RuntimeException("Could not upload the assembled audio for meeting {$meeting->id}.");
            }

            foreach ($chunks as $chunk) {
                $disk->delete($chunk->s3_key);
            }
            $meeting->chunks()->delete();

            $update = ['audio_s3_key' => $key, 'audio_format' => $format, 'stage' => 'transcribing'];
            if ($durationMs !== null) {
                $update['duration_ms'] = $durationMs;
            }
            if ($uploadFiles !== null) {
                $update['upload_files'] = $uploadFiles;
            }
            $meeting->update($update);
            TranscribeMeetingJob::dispatch($meeting->id);
            MeetingStatusChanged::safely($meeting->fresh());
        } catch (UnreadableUpload $e) {
            $this->failUpload($e->getMessage());
        } finally {
            foreach ($this->temps as $t) {
                @unlink($t);
            }
            $lock->release();
        }
    }

    /** @return array<int,string> file_index => temp path of the concatenated raw pieces */
    private function assemble($disk, Meeting $meeting, $chunks): array
    {
        $assembled = [];
        foreach ($chunks->groupBy('file_index')->sortKeys() as $index => $group) {
            $path = $this->temps[] = tempnam(sys_get_temp_dir(), 'mtg');
            $out = fopen($path, 'wb');
            foreach ($group as $chunk) {
                $data = $disk->get($chunk->s3_key);
                if (! is_string($data)) {
                    fclose($out);
                    throw new \RuntimeException("Could not read audio chunk {$chunk->seq} for meeting {$meeting->id}.");
                }
                fwrite($out, $data);
            }
            fclose($out);
            $assembled[(int) $index] = $path;
        }

        return $assembled;
    }

    /** @return array{0:string,1:string,2:?int,3:?array} path, format, duration (null = keep client value), upload files */
    private function buildRecording(string $raw, AudioNormalizer $normalizer): array
    {
        if ($normalizer->available()) {
            try {
                $out = $this->temps[] = tempnam(sys_get_temp_dir(), 'm4a');
                $ms = $normalizer->normalize($raw, $out);

                return [$out, 'm4a', null, null];
            } catch (AudioNormalizeException $e) {
                Log::warning("Meeting {$this->meetingId}: m4a conversion failed, keeping raw WebM: {$e->getMessage()}");
            }
        }

        return [$raw, 'webm', null, null];
    }

    // Replaced in Task 6. Until then an upload cannot exist, so this is never reached.
    private function buildUpload(Meeting $meeting, array $assembled, AudioNormalizer $normalizer): array
    {
        throw new \LogicException('Upload finalisation is added in Task 6.');
    }

    private function failUpload(string $message): void
    {
        Meeting::whereKey($this->meetingId)->update([
            'status' => Meeting::STATUS_FAILED, 'stage' => null, 'error_message' => $message,
            'audio_purge_after' => Meeting::unapprovedPurgeDate(), 'updated_at' => now(),
        ]);
        $meeting = Meeting::find($this->meetingId);
        if ($meeting) {
            MeetingStatusChanged::safely($meeting);
        }
    }
```

and at the bottom of the same file (outside the class) add `class UnreadableUpload extends \RuntimeException {}` — or, cleaner, create `app/Services/Meetings/UnreadableUpload.php` with that class and import it. **Use the separate file.** Remove the now-unused `$tmp` logic of the old body. (The unused `$ms` in `buildRecording` is fine; drop the variable assignment and just call `$normalizer->normalize(...)`.)

`MeetingTranscriptionService::start`: change `'MediaFormat' => 'webm',` to `'MediaFormat' => $meeting->audio_format === 'm4a' ? 'mp4' : 'webm',`.

- [ ] **Step 4: Run** — `ARTISAN_TEST tests/Feature/Meetings` → all PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Jobs/Meetings/FinalizeMeetingJob.php app/Services/Meetings/UnreadableUpload.php app/Services/Meetings/MeetingTranscriptionService.php tests/Feature/Meetings/FinalizeMeetingJobTest.php tests/Feature/Meetings/MeetingTranscriptionTest.php
git commit -m "feat(meetings): normalise recordings to m4a on finalise; Transcribe MediaFormat follows the stored format"
```

---

### Task 4: Serve audio correctly; fix the player; normalise existing meetings

**Files:**
- Modify: `app/Services/Meetings/MeetingAudioStreamer.php:13-25`, `app/Http/Controllers/Meetings/MeetingAudioController.php:22`, `app/Http/Controllers/Meetings/MeetingController.php` (`show` props), `resources/js/Components/Meetings/MeetingAudioPlayer.vue`, `resources/js/Pages/Meetings/Show.vue:72`
- Create: `app/Console/Commands/NormalizeMeetingAudio.php`
- Test: `tests/Feature/Meetings/MeetingAudioProxyTest.php` (add), `tests/Feature/Meetings/NormalizeMeetingAudioCommandTest.php`

**Interfaces:**
- Consumes: `Meeting::audioMime()`, `FakeAudioNormalizer`.
- Produces: `artisan meetings:normalize-audio {meeting}`; Show page prop `meeting.audio_format` (`'m4a'|'webm'|null`).

- [ ] **Step 1: Failing tests**

Add to `MeetingAudioProxyTest`:

```php
    public function test_m4a_meetings_are_served_as_audio_mp4_and_are_cacheable(): void
    {
        $u = User::factory()->create();
        Storage::fake('s3');
        Storage::disk('s3')->put('meetings/9/audio.m4a', '0123456789');
        $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'T', 'status' => 'ready', 'started_at' => now(),
            'audio_s3_key' => 'meetings/9/audio.m4a', 'audio_format' => 'm4a']);

        $r = $this->actingAs($u)->get(route('meetings.audio', $m->id));

        $r->assertOk()->assertHeader('Content-Type', 'audio/mp4');
        $this->assertStringContainsString('max-age=3600', $r->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('no-store', $r->headers->get('Cache-Control'));
    }
```

`NormalizeMeetingAudioCommandTest`:

```php
<?php

namespace Tests\Feature\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Meetings\AudioNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioNormalizer;
use Tests\TestCase;

class NormalizeMeetingAudioCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_converts_a_legacy_webm_meeting_in_place(): void
    {
        Storage::fake('s3');
        $this->app->instance(AudioNormalizer::class, new FakeAudioNormalizer());
        Storage::disk('s3')->put('meetings/5/audio.webm', 'WEBM');
        $m = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'ready',
            'started_at' => now(), 'audio_s3_key' => 'meetings/5/audio.webm']);

        $this->artisan('meetings:normalize-audio', ['meeting' => $m->id])->assertSuccessful();

        $m->refresh();
        $this->assertSame("meetings/{$m->id}/audio.m4a", $m->audio_s3_key);
        $this->assertSame('m4a', $m->audio_format);
        $this->assertSame('M4A(WEBM)', Storage::disk('s3')->get($m->audio_s3_key));
        Storage::disk('s3')->assertMissing('meetings/5/audio.webm');
    }

    public function test_keeps_the_original_when_conversion_fails(): void
    {
        Storage::fake('s3');
        $this->app->instance(AudioNormalizer::class, new FakeAudioNormalizer());
        Storage::disk('s3')->put('meetings/6/audio.webm', 'BAD');
        $m = Meeting::create(['organizer_id' => User::factory()->create()->id, 'title' => 'T', 'status' => 'ready',
            'started_at' => now(), 'audio_s3_key' => 'meetings/6/audio.webm']);

        $this->artisan('meetings:normalize-audio', ['meeting' => $m->id])->assertFailed();

        $this->assertSame('meetings/6/audio.webm', $m->fresh()->audio_s3_key);
        Storage::disk('s3')->assertExists('meetings/6/audio.webm');
    }
}
```

- [ ] **Step 2: Run** — `ARTISAN_TEST tests/Feature/Meetings/MeetingAudioProxyTest.php tests/Feature/Meetings/NormalizeMeetingAudioCommandTest.php` → FAIL.

- [ ] **Step 3: Implement**

`MeetingAudioStreamer`: change `'Cache-Control' => 'private, no-store',` to `'Cache-Control' => 'private, max-age=3600',`.

`MeetingAudioController`: `return $streamer->respond($meeting->audio_s3_key, $range, $meeting->audioMime());`

`MeetingController::show`: next to `'has_audio' => ...` add `'audio_format' => $meeting->audio_format,`.

`MeetingAudioPlayer.vue`: add prop `format: { type: String, default: null }` and change `fixDuration` first line to `if (!a || props.format === 'm4a' || a.duration !== Infinity) return`; update the top comment to "Legacy raw-WebM recordings have no duration…". In `Show.vue` line 72 add `:format="meeting.audio_format"` to `<MeetingAudioPlayer …>`.

`NormalizeMeetingAudio.php`:

```php
<?php

namespace App\Console\Commands;

use App\Models\Meetings\Meeting;
use App\Services\Meetings\AudioNormalizeException;
use App\Services\Meetings\AudioNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class NormalizeMeetingAudio extends Command
{
    protected $signature = 'meetings:normalize-audio {meeting : Meeting id}';
    protected $description = 'Convert a legacy raw-WebM meeting recording to m4a so it plays on every device';

    public function handle(AudioNormalizer $normalizer): int
    {
        $m = Meeting::findOrFail($this->argument('meeting'));
        if (! $m->audio_s3_key || $m->audio_format === 'm4a') {
            $this->error('Nothing to convert: no stored audio or already m4a.');

            return self::FAILURE;
        }

        $disk = Storage::disk('s3');
        $raw = $disk->get($m->audio_s3_key);
        if (! is_string($raw)) {
            $this->error('Could not read the stored audio.');

            return self::FAILURE;
        }

        $in = tempnam(sys_get_temp_dir(), 'mtg');
        $out = tempnam(sys_get_temp_dir(), 'm4a');
        try {
            file_put_contents($in, $raw);
            $normalizer->normalize($in, $out);
            $key = "meetings/{$m->id}/audio.m4a";
            $fh = fopen($out, 'rb');
            $ok = $disk->put($key, $fh) === true;
            fclose($fh);
            clearstatcache(true, $out);
            if (! $ok || $disk->size($key) !== filesize($out)) {
                $this->error('Could not store the converted audio; the original was kept.');

                return self::FAILURE;
            }
            $old = $m->audio_s3_key;
            $m->update(['audio_s3_key' => $key, 'audio_format' => 'm4a']);
            $disk->delete($old);
            $this->info("Meeting #{$m->id} converted to m4a.");

            return self::SUCCESS;
        } catch (AudioNormalizeException $e) {
            $this->error('Conversion failed, the original was kept: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            @unlink($in);
            @unlink($out);
        }
    }
}
```

- [ ] **Step 4: Run** — `ARTISAN_TEST tests/Feature/Meetings` → PASS; `npm run test:js` → PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Services/Meetings/MeetingAudioStreamer.php app/Http/Controllers/Meetings/MeetingAudioController.php app/Http/Controllers/Meetings/MeetingController.php app/Console/Commands/NormalizeMeetingAudio.php resources/js/Components/Meetings/MeetingAudioPlayer.vue resources/js/Pages/Meetings/Show.vue tests/Feature/Meetings/MeetingAudioProxyTest.php tests/Feature/Meetings/NormalizeMeetingAudioCommandTest.php
git commit -m "fix(meetings): serve audio with its real mime type and a cacheable header; m4a-aware player; normalize-audio command"
```

---

### Task 5: Upload backend (service, endpoints, guards)

**Files:**
- Create: `app/Services/Meetings/MeetingUploadService.php`, `app/Http/Controllers/Meetings/MeetingUploadController.php`
- Modify: `app/Services/Meetings/MeetingRecordingService.php` (guard, shared helpers, `finish` upload policy), `app/Http/Controllers/Meetings/MeetingController.php:32-40` (`active`), `routes/meetings.php`
- Test: `tests/Feature/Meetings/MeetingUploadHttpTest.php`

**Interfaces:**
- Produces (routes): `POST /meetings/uploads` → `meetings.uploads.store` (body: `title, agenda?, venue?, language_mode?, participant_ids?, held_at?, consent, files[{name,size,recorded_at}]` → `201 {id}`); `POST /meetings/{meeting}/upload-parts` → `meetings.upload-parts.store` (body `file_index, seq, audio_base64` → `{ok:true}`); finishing uses the existing `POST /meetings/{meeting}/finish` with `expected_chunks` = total part count.
- Produces (PHP): `MeetingUploadService::start(User, array): Meeting`, `::storePart(Meeting, int $fileIndex, int $seq, string $audioBase64): void` (throws `MeetingRecordingException` with reasons `active_exists`, `not_recording`, `invalid_part`, `invalid_audio`, `too_large`, `storage_failed`); `MeetingRecordingService::decodeBase64(string): ?string` (static) and `::attachParticipants(Meeting, User, array $ids): void`.

- [ ] **Step 1: Failing tests** — `MeetingUploadHttpTest`:

```php
<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\FinalizeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MeetingUploadHttpTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $extra = []): array
    {
        return array_merge([
            'title' => 'Quarterly review', 'consent' => true,
            'files' => [
                ['name' => 'part1.mp3', 'size' => 6, 'recorded_at' => '2026-10-01T01:00:00Z'],
                ['name' => 'part2.m4a', 'size' => 3, 'recorded_at' => '2026-10-01T03:00:00Z'],
            ],
        ], $extra);
    }

    private function part(int $fileIndex, int $seq, string $bytes = 'xyz'): array
    {
        return ['file_index' => $fileIndex, 'seq' => $seq, 'audio_base64' => 'data:audio/mpeg;base64,'.base64_encode($bytes)];
    }

    public function test_start_creates_an_upload_meeting_with_the_confirmed_file_order(): void
    {
        $u = User::factory()->create();
        $id = $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->assertCreated()->json('id');

        $m = Meeting::findOrFail($id);
        $this->assertSame('upload', $m->source);
        $this->assertSame('recording', $m->status);
        $this->assertSame(['part1.mp3', 'part2.m4a'], array_column($m->upload_files, 'name'));
        $this->assertSame([0, 1], array_column($m->upload_files, 'index'));
        // started_at = earliest recorded_at, stored in the app timezone
        $this->assertSame('2026-10-01 01:00:00', $m->started_at->copy()->utc()->format('Y-m-d H:i:s'));
        $this->assertTrue($m->participants()->where('user_id', $u->id)->exists());
    }

    public function test_validation_rejects_bad_files(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload(['files' => []]))->assertStatus(422);
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload(['consent' => false]))->assertStatus(422);
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload(['files' => [['name' => 'notes.txt', 'size' => 5, 'recorded_at' => '2026-10-01T01:00:00Z']]]))->assertStatus(422);
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload(['files' => [['name' => 'a.mp3', 'size' => 0, 'recorded_at' => '2026-10-01T01:00:00Z']]]))->assertStatus(422);
        $tooMany = array_fill(0, 21, ['name' => 'a.mp3', 'size' => 5, 'recorded_at' => '2026-10-01T01:00:00Z']);
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload(['files' => $tooMany]))->assertStatus(422);
    }

    public function test_total_size_over_500mb_is_rejected(): void
    {
        $files = [
            ['name' => 'a.wav', 'size' => 300_000_000, 'recorded_at' => '2026-10-01T01:00:00Z'],
            ['name' => 'b.wav', 'size' => 300_000_000, 'recorded_at' => '2026-10-01T02:00:00Z'],
        ];
        $this->actingAs(User::factory()->create())->postJson(route('meetings.uploads.store'), $this->payload(['files' => $files]))
            ->assertStatus(422)->assertJsonPath('code', 'too_large');
    }

    public function test_second_inflight_upload_is_blocked_but_a_recording_is_independent(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->assertCreated();
        $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->assertStatus(409)->assertJsonPath('code', 'active_exists');
        // a live recording is still allowed, and the recorder's orphan check ignores uploads
        $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'Live', 'consent' => true])->assertCreated();
        $this->actingAs($u)->getJson(route('meetings.active'))->assertJsonPath('meeting.title', 'Live');
    }

    public function test_upload_parts_then_finish_dispatches_finalisation(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $u = User::factory()->create();
        $id = $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->json('id');

        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(0, 0, 'aaa'))->assertOk();
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(0, 1, 'bbb'))->assertOk();
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(1, 2, 'ccc'))->assertOk();
        $this->actingAs($u)->postJson(route('meetings.finish', $id), ['expected_chunks' => 3])->assertOk()->assertJsonPath('status', 'processing');

        $m = Meeting::find($id);
        $this->assertSame([0, 0, 1], $m->chunks()->orderBy('seq')->pluck('file_index')->all());
        Storage::disk('s3')->assertExists("meetings/{$id}/parts/000002.bin");
        Queue::assertPushed(FinalizeMeetingJob::class);
    }

    public function test_part_validation_and_ownership(): void
    {
        Storage::fake('s3');
        $u = User::factory()->create();
        $id = $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->json('id');

        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(5, 0))->assertStatus(422)->assertJsonPath('code', 'invalid_part');
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), ['file_index' => 0, 'seq' => 0, 'audio_base64' => '!!!'])->assertStatus(422)->assertJsonPath('code', 'invalid_audio');
        $big = $this->part(0, 0, str_repeat('a', 4 * 1024 * 1024 + 1));
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $big)->assertStatus(422);
        $this->actingAs(User::factory()->create())->postJson(route('meetings.upload-parts.store', $id), $this->part(0, 0))->assertForbidden();
    }

    public function test_recording_chunks_cannot_be_posted_to_the_upload_endpoint(): void
    {
        Storage::fake('s3');
        $u = User::factory()->create();
        $rec = $this->actingAs($u)->postJson(route('meetings.store'), ['title' => 'Live', 'consent' => true])->json('id');
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $rec), $this->part(0, 0))->assertStatus(409);
    }

    public function test_incomplete_upload_is_failed_not_stitched(): void
    {
        Storage::fake('s3');
        Queue::fake();
        $u = User::factory()->create();
        $id = $this->actingAs($u)->postJson(route('meetings.uploads.store'), $this->payload())->json('id');
        // file 1 never arrives
        $this->actingAs($u)->postJson(route('meetings.upload-parts.store', $id), $this->part(0, 0))->assertOk();
        $this->actingAs($u)->postJson(route('meetings.finish', $id), ['expected_chunks' => 2])->assertOk();

        $m = Meeting::find($id);
        $this->assertSame('failed', $m->status);
        $this->assertStringContainsString('incomplete', $m->error_message);
        Queue::assertNotPushed(FinalizeMeetingJob::class);
    }
}
```

- [ ] **Step 2: Run** — `ARTISAN_TEST tests/Feature/Meetings/MeetingUploadHttpTest.php` → FAIL (route not defined).

- [ ] **Step 3: Shared helpers and guard in `MeetingRecordingService`**

1. In `start()` change the guard query to `Meeting::where('organizer_id', $organizer->id)->where('source', 'recording')->where('status', Meeting::STATUS_RECORDING)->exists()`.
2. Extract the participants block + notification from `start()` into a public method and call it:

```php
    public function attachParticipants(Meeting $meeting, User $organizer, array $participantIds): void
    {
        $ids = collect($participantIds)->push($organizer->id)->unique()->values();
        foreach ($ids as $id) {
            MeetingParticipant::create(['meeting_id' => $meeting->id, 'user_id' => $id]);
        }

        // Data Privacy Act: everyone listed is told they are on a recorded meeting.
        User::whereIn('id', $meeting->participants()->where('user_id', '!=', $organizer->id)->pluck('user_id'))
            ->get()
            ->each(fn (User $u) => $u->notify(new RequestStatusNotification(
                'Meeting Recording',
                $meeting->title,
                'You were listed as a participant in a recorded meeting',
                url("/meetings/{$meeting->id}"),
            )));
    }
```

   `start()` keeps creating the meeting inside `DB::transaction`, including the participant rows, exactly as today — so inside the transaction call `$this->attachParticipantRows(...)`? Simplest faithful refactor: leave `start()`'s transaction and notification code untouched and instead **duplicate nothing** by having the new `MeetingUploadService` call `attachParticipants()` after its own transaction creates the meeting. `attachParticipants()` therefore is used only by the upload service; do not modify `start()`'s participant code (avoid regressions in working code). Keep only the guard change in `start()`.
3. Add and use a shared decoder:

```php
    public static function decodeBase64(string $audioBase64): ?string
    {
        $binary = base64_decode(preg_replace('#^data:[^,]*?;base64,#', '', $audioBase64), true);

        return ($binary === false || $binary === '') ? null : $binary;
    }
```

   and in `storeChunk` replace the first `$binary = ...` line with `$binary = self::decodeBase64($audioBase64);` and the condition with `if ($binary === null || strlen($binary) > self::MAX_CHUNK_BYTES) {`.
4. In `finish()`, directly after `$gaps = …;` insert:

```php
        if ($meeting->source === 'upload') {
            $filesWithParts = $meeting->chunks()->distinct()->count('file_index');
            if ($gaps !== [] || $filesWithParts !== count($meeting->upload_files ?? [])) {
                return $this->fail($meeting, $reason, 'The upload was incomplete, so nothing was processed. Please upload the files again.', $gaps ?: null);
            }
        }
```

`MeetingController::active`: add `->where('source', 'recording')` to the query.

- [ ] **Step 4: `MeetingUploadService`**

```php
<?php

namespace App\Services\Meetings;

use App\Models\Meetings\Meeting;
use App\Models\Meetings\MeetingAudioChunk;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MeetingUploadService
{
    public const MAX_TOTAL_BYTES = 524_288_000;   // 500 MB
    public const MAX_PART_BYTES = 4_194_304;      // 4 MiB decoded; the client sends 3 MiB pieces

    public function __construct(private MeetingRecordingService $recording) {}

    public function start(User $organizer, array $data): Meeting
    {
        if (Meeting::where('organizer_id', $organizer->id)->where('source', 'upload')->where('status', Meeting::STATUS_RECORDING)->exists()) {
            throw new MeetingRecordingException('active_exists', 'You already have an upload in progress. Wait for it to finish, or try again in 10 minutes.');
        }

        $tz = config('app.timezone');
        $files = collect($data['files'])->values()->map(fn ($f, $i) => [
            'index' => $i,
            'name' => $f['name'],
            'size' => (int) $f['size'],
            'recorded_at' => Carbon::parse($f['recorded_at'])->setTimezone($tz)->toIso8601String(),
        ]);

        if ($files->sum('size') > self::MAX_TOTAL_BYTES) {
            throw new MeetingRecordingException('too_large', 'The files are larger than 500 MB in total.');
        }

        $startedAt = ! empty($data['held_at'])
            ? Carbon::parse($data['held_at'])->setTimezone($tz)
            : $files->map(fn ($f) => Carbon::parse($f['recorded_at']))->min();

        $meeting = DB::transaction(fn () => Meeting::create([
            'organizer_id' => $organizer->id,
            'title' => $data['title'],
            'agenda' => $data['agenda'] ?? null,
            'venue' => $data['venue'] ?? null,
            'language_mode' => $data['language_mode'] ?? 'multi',
            'source' => 'upload',
            'upload_files' => $files->all(),
            'status' => Meeting::STATUS_RECORDING,   // "receiving parts"
            'started_at' => $startedAt,
            'last_chunk_at' => now(),
            'consent_attested_at' => now(),
        ]));

        $this->recording->attachParticipants($meeting, $organizer, $data['participant_ids'] ?? []);

        return $meeting;
    }

    public function storePart(Meeting $meeting, int $fileIndex, int $seq, string $audioBase64): void
    {
        if ($meeting->source !== 'upload' || $meeting->status !== Meeting::STATUS_RECORDING) {
            throw new MeetingRecordingException('not_recording', 'This upload is no longer accepting files.');
        }
        if ($fileIndex >= count($meeting->upload_files ?? [])) {
            throw new MeetingRecordingException('invalid_part', 'That file is not part of this upload.');
        }

        $binary = MeetingRecordingService::decodeBase64($audioBase64);
        if ($binary === null || strlen($binary) > self::MAX_PART_BYTES) {
            throw new MeetingRecordingException('invalid_audio', 'The file piece is invalid or too large.');
        }

        $already = (int) $meeting->chunks()->where('seq', '!=', $seq)->sum('bytes');
        if ($already + strlen($binary) > self::MAX_TOTAL_BYTES) {
            throw new MeetingRecordingException('too_large', 'The files are larger than 500 MB in total.');
        }

        $key = sprintf('meetings/%d/parts/%06d.bin', $meeting->id, $seq);
        if (Storage::disk('s3')->put($key, $binary) !== true) {   // s3 has throw=false
            throw new MeetingRecordingException('storage_failed', 'The file piece could not be saved. Please retry.');
        }

        MeetingAudioChunk::updateOrCreate(
            ['meeting_id' => $meeting->id, 'seq' => $seq],
            ['file_index' => $fileIndex, 's3_key' => $key, 'bytes' => strlen($binary), 'duration_ms' => 0],
        );
        $meeting->update(['last_chunk_at' => now(), 'chunk_count' => $meeting->chunks()->count()]);
    }
}
```

- [ ] **Step 5: Controller and routes**

`MeetingUploadController`:

```php
<?php

namespace App\Http\Controllers\Meetings;

use App\Http\Controllers\Controller;
use App\Models\Meetings\Meeting;
use App\Services\Meetings\MeetingRecordingException;
use App\Services\Meetings\MeetingUploadService;
use Illuminate\Http\Request;

class MeetingUploadController extends Controller
{
    private const EXT = '/\.(mp3|wav|m4a|aac|mp4|mov|webm|ogg|flac|mkv)$/i';

    public function store(Request $request, MeetingUploadService $service)
    {
        $this->authorize('record', Meeting::class);

        $data = $request->validate([
            'title' => 'required|string|max:200',
            'agenda' => 'nullable|string|max:5000',
            'venue' => 'nullable|string|max:200',
            'language_mode' => 'nullable|in:multi,en-US,tl-PH',
            'held_at' => 'nullable|date',
            'participant_ids' => 'nullable|array|max:100',
            'participant_ids.*' => 'integer|exists:users,id',
            'consent' => 'accepted',
            'files' => 'required|array|min:1|max:20',
            'files.*.name' => ['required', 'string', 'max:255', 'regex:'.self::EXT],
            'files.*.size' => 'required|integer|min:1|max:'.MeetingUploadService::MAX_TOTAL_BYTES,
            'files.*.recorded_at' => 'required|date',
        ]);

        try {
            $meeting = $service->start($request->user(), $data);
        } catch (MeetingRecordingException $e) {
            return $this->error($e);
        }

        return response()->json(['id' => $meeting->id], 201);
    }

    public function storePart(Request $request, Meeting $meeting, MeetingUploadService $service)
    {
        $this->authorize('manage', $meeting);

        $data = $request->validate([
            'file_index' => 'required|integer|min:0|max:19',
            'seq' => 'required|integer|min:0|max:100000',
            'audio_base64' => 'required|string|max:6000000',
        ]);

        try {
            $service->storePart($meeting, $data['file_index'], $data['seq'], $data['audio_base64']);
        } catch (MeetingRecordingException $e) {
            return $this->error($e);
        }

        return response()->json(['ok' => true]);
    }

    private function error(MeetingRecordingException $e)
    {
        $status = match ($e->reason) {
            'not_recording', 'active_exists' => 409,
            'storage_failed' => 503,          // transient: the client retries
            default => 422,
        };

        return response()->json(['message' => $e->getMessage(), 'code' => $e->reason], $status);
    }
}
```

`routes/meetings.php`: add `use App\Http\Controllers\Meetings\MeetingUploadController;`; inside the group, after `Route::post('/', …store)`: `Route::post('/uploads', [MeetingUploadController::class, 'store'])->name('uploads.store');` and inside the `{meeting}` group after the `chunks` route: `Route::post('/upload-parts', [MeetingUploadController::class, 'storePart'])->middleware('throttle:40,1,meeting-upload-parts')->name('upload-parts.store');`

- [ ] **Step 6: Run** — `ARTISAN_TEST tests/Feature/Meetings` → all PASS (existing recording tests prove the refactor did not regress).

- [ ] **Step 7: Commit**

```bash
git add app/Services/Meetings/MeetingUploadService.php app/Http/Controllers/Meetings/MeetingUploadController.php app/Services/Meetings/MeetingRecordingService.php app/Http/Controllers/Meetings/MeetingController.php routes/meetings.php tests/Feature/Meetings/MeetingUploadHttpTest.php
git commit -m "feat(meetings): multi-file recording upload endpoints (base64 pieces, per-file index, incomplete-upload guard)"
```

---

### Task 6: Finalise uploads — per-file normalise, concat, offsets

**Files:**
- Modify: `app/Jobs/Meetings/FinalizeMeetingJob.php` (replace the `buildUpload` stub)
- Test: `tests/Feature/Meetings/FinalizeUploadTest.php`

**Interfaces:**
- Consumes: `AudioNormalizer::normalize/concat/creationTime`, `UnreadableUpload`, `$assembled` (file_index → raw temp path) from Task 3, `meetings.upload_files`.
- Produces: upload meetings end with `audio.m4a`, `audio_format='m4a'`, `duration_ms` = total, `upload_files[i].start_ms/duration_ms/creation_time`.

- [ ] **Step 1: Failing tests**

```php
<?php

namespace Tests\Feature\Meetings;

use App\Jobs\Meetings\FinalizeMeetingJob;
use App\Jobs\Meetings\TranscribeMeetingJob;
use App\Models\Meetings\Meeting;
use App\Models\User;
use App\Services\Meetings\AudioNormalizer;
use App\Services\Meetings\MeetingRecordingService;
use App\Services\Meetings\MeetingUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioNormalizer;
use Tests\TestCase;

class FinalizeUploadTest extends TestCase
{
    use RefreshDatabase;

    private FakeAudioNormalizer $fake;

    /** @param array<int,array<int,string>> $files file_index => [piece contents…] */
    private function processingUpload(array $files): Meeting
    {
        Storage::fake('s3');
        Queue::fake();
        $this->fake = new FakeAudioNormalizer();
        $this->app->instance(AudioNormalizer::class, $this->fake);

        $u = User::factory()->create();
        $upload = app(MeetingUploadService::class);
        $m = $upload->start($u, [
            'title' => 'Multi', 'consent' => true,
            'files' => collect($files)->map(fn ($pieces, $i) => ['name' => "f{$i}.mp3", 'size' => 10, 'recorded_at' => '2026-10-01T0'.$i.':00:00Z'])->values()->all(),
        ]);
        $seq = 0;
        foreach ($files as $index => $pieces) {
            foreach ($pieces as $bytes) {
                $upload->storePart($m, $index, $seq++, base64_encode($bytes));
            }
        }

        return app(MeetingRecordingService::class)->finish($m, $seq);
    }

    public function test_files_are_normalised_then_joined_in_file_order_with_offsets(): void
    {
        $m = $this->processingUpload([0 => ['AA', 'AA'], 1 => ['BBBBBB'], 2 => ['CC']]);

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertSame('processing', $m->status);
        $this->assertSame('m4a', $m->audio_format);
        $this->assertSame("meetings/{$m->id}/audio.m4a", $m->audio_s3_key);
        $this->assertSame('M4A(AAAA)+M4A(BBBBBB)+M4A(CC)', Storage::disk('s3')->get($m->audio_s3_key));
        $this->assertSame(12000, $m->duration_ms);
        $this->assertSame([0, 4000, 10000], array_column($m->upload_files, 'start_ms'));
        $this->assertSame([4000, 6000, 2000], array_column($m->upload_files, 'duration_ms'));
        $this->assertSame(0, $m->chunks()->count());
        Queue::assertPushed(TranscribeMeetingJob::class);
    }

    public function test_single_file_upload_is_not_concatenated(): void
    {
        $m = $this->processingUpload([0 => ['AAAA']]);

        (new FinalizeMeetingJob($m->id))->handle();

        $this->assertSame('M4A(AAAA)', Storage::disk('s3')->get($m->fresh()->audio_s3_key));
    }

    public function test_unreadable_file_fails_the_meeting_by_name_without_retrying(): void
    {
        $m = $this->processingUpload([0 => ['AAAA'], 1 => ['BAD-not-audio']]);

        (new FinalizeMeetingJob($m->id))->handle();   // must NOT throw (no retry loop)

        $m->refresh();
        $this->assertSame('failed', $m->status);
        $this->assertStringContainsString('f1.mp3', $m->error_message);
        $this->assertNull($m->audio_s3_key);
        $this->assertNotNull($m->audio_purge_after);
        Queue::assertNotPushed(TranscribeMeetingJob::class);
    }

    public function test_upload_without_ffmpeg_throws_so_the_queue_retries(): void
    {
        $m = $this->processingUpload([0 => ['AAAA']]);
        $this->fake->isAvailable = false;

        $this->expectException(\RuntimeException::class);
        (new FinalizeMeetingJob($m->id))->handle();
    }

    public function test_embedded_creation_times_are_stored_for_the_order_warning(): void
    {
        $m = $this->processingUpload([0 => ['AAAA'], 1 => ['BBBB']]);
        $this->fake->creationTimes = ['AAAA' => '2026-10-01T10:00:00+00:00', 'BBBB' => '2026-10-01T09:00:00+00:00'];

        (new FinalizeMeetingJob($m->id))->handle();

        $m->refresh();
        $this->assertTrue($m->uploadOrderDiffers());
    }
}
```

- [ ] **Step 2: Run** — `ARTISAN_TEST tests/Feature/Meetings/FinalizeUploadTest.php` → FAIL (`LogicException`).

- [ ] **Step 3: Implement** — replace the `buildUpload` stub:

```php
    /** @return array{0:string,1:string,2:int,3:array} */
    private function buildUpload(Meeting $meeting, array $assembled, AudioNormalizer $normalizer): array
    {
        if (! $normalizer->available()) {
            // Not the user's fault: let the queue retry (and surface in failed_jobs) instead of failing the meeting.
            throw new \RuntimeException('ffmpeg is not available on this worker.');
        }

        $files = $meeting->upload_files ?? [];
        $outputs = [];
        $offset = 0;
        foreach ($assembled as $index => $raw) {
            $name = $files[$index]['name'] ?? "file {$index}";
            $creation = $normalizer->creationTime($raw);   // read from the original, before conversion drops tags
            try {
                $out = $this->temps[] = tempnam(sys_get_temp_dir(), 'm4a');
                $ms = $normalizer->normalize($raw, $out);
            } catch (AudioNormalizeException $e) {
                throw new UnreadableUpload("“{$name}” could not be read as audio. Check the file and upload again.", 0, $e);
            }
            $files[$index] = array_merge($files[$index] ?? [], [
                'start_ms' => $offset,
                'duration_ms' => $ms,
                'creation_time' => $creation?->toIso8601String(),
            ]);
            $offset += $ms;
            $outputs[] = $out;
        }

        if (count($outputs) === 1) {
            return [$outputs[0], 'm4a', $offset, array_values($files)];
        }

        $joined = $this->temps[] = tempnam(sys_get_temp_dir(), 'm4a');
        try {
            $total = $normalizer->concat($outputs, $joined);
        } catch (AudioNormalizeException $e) {
            throw new \RuntimeException('Could not join the uploaded files: '.$e->getMessage(), 0, $e);
        }

        return [$joined, 'm4a', $total, array_values($files)];
    }
```

Note `$files` keys are the `index` values (0..n-1), so `array_values` preserves order. Also add `use App\Services\Meetings\UnreadableUpload;` to the job.

- [ ] **Step 4: Run** — `ARTISAN_TEST tests/Feature/Meetings` → PASS. If ffmpeg is installed, also add (manually, one-off) a sanity run: create two tiny wavs with ffmpeg lavfi, run them through `AudioNormalizer::concat` (already covered by `AudioNormalizerTest::test_concat_sums_durations`).

- [ ] **Step 5: Commit**

```bash
git add app/Jobs/Meetings/FinalizeMeetingJob.php tests/Feature/Meetings/FinalizeUploadTest.php
git commit -m "feat(meetings): finalise multi-file uploads — per-file m4a, concat in order, offsets, named failure for unreadable files"
```

---

### Task 7: Client-side file ordering and part upload logic (pure JS)

**Files:**
- Create: `resources/js/Composables/meetings/uploadOrder.js`, `resources/js/Composables/meetings/uploadParts.js`
- Test: `tests/js/meetingUploadOrder.test.mjs`, `tests/js/meetingUploadParts.test.mjs`

**Interfaces:**
- Produces (`uploadOrder.js`): `detectRecordedAt(name: string, lastModified: number): { at: Date, source: 'filename'|'modified' }`; `buildEntries(files: File[]): Entry[]` where `Entry = { id: string, file: File, name: string, size: number, at: Date, source: string }` sorted ascending by `at`, then natural name order; `sortEntries(entries): Entry[]`; `moveEntry(entries, from, to): Entry[]`; `toManifest(entries): {name, size, recorded_at: string}[]` (ISO UTC); `toLocalInput(date): string` (`YYYY-MM-DDTHH:mm`); `fromLocalInput(str): Date`.
- Produces (`uploadParts.js`): `PART_BYTES = 3 * 1024 * 1024`; `planParts(sizes: number[]): {fileIndex, seq, start, end}[]`; `isTransient(err): boolean`; `uploadParts({ parts, send, onProgress, sleep, now, minIntervalMs = 1600, retryDelays = [2000, 5000, 10000] }): Promise<void>` where `send(part)` performs one request and throws the axios error on failure.

- [ ] **Step 1: Failing tests**

`tests/js/meetingUploadOrder.test.mjs`:

```js
import test from 'node:test'
import assert from 'node:assert/strict'
import { detectRecordedAt, buildEntries, moveEntry, toManifest, toLocalInput, fromLocalInput } from '../../resources/js/Composables/meetings/uploadOrder.js'

const f = (name, lastModified, size = 10) => ({ name, lastModified, size })

test('Zoom cloud names are GMT (UTC)', () => {
  const r = detectRecordedAt('GMT20261001-013000_Recording_1280x720.mp4', 0)
  assert.equal(r.source, 'filename')
  assert.equal(r.at.toISOString(), '2026-10-01T01:30:00.000Z')
})

test('local Zoom folder style and compact style are read as local time', () => {
  const a = detectRecordedAt('2026-10-01 09.30.00 Faculty meeting.m4a', 0)
  const b = detectRecordedAt('REC_20261001_093000.wav', 0)
  assert.equal(a.source, 'filename')
  assert.equal(a.at.getTime(), new Date(2026, 9, 1, 9, 30, 0).getTime())
  assert.equal(b.at.getTime(), new Date(2026, 9, 1, 9, 30, 0).getTime())
})

test('impossible dates fall back to lastModified', () => {
  const r = detectRecordedAt('20261301_256099.mp3', 1_700_000_000_000)
  assert.equal(r.source, 'modified')
  assert.equal(r.at.getTime(), 1_700_000_000_000)
})

test('entries are sorted by detected time regardless of pick order', () => {
  const entries = buildEntries([
    f('later.mp3', Date.UTC(2026, 9, 1, 5)),
    f('GMT20261001-010000_Recording.mp4', 0),
    f('middle.mp3', Date.UTC(2026, 9, 1, 3)),
  ])
  assert.deepEqual(entries.map((e) => e.name), ['GMT20261001-010000_Recording.mp4', 'middle.mp3', 'later.mp3'])
})

test('ties are broken by natural name order, not pick order', () => {
  const t = Date.UTC(2026, 9, 1, 3)
  const entries = buildEntries([f('part10.mp3', t), f('part2.mp3', t), f('part1.mp3', t)])
  assert.deepEqual(entries.map((e) => e.name), ['part1.mp3', 'part2.mp3', 'part10.mp3'])
})

test('moveEntry reorders without mutating the input, toManifest emits ISO UTC', () => {
  const entries = buildEntries([f('a.mp3', Date.UTC(2026, 9, 1, 1)), f('b.mp3', Date.UTC(2026, 9, 1, 2))])
  const moved = moveEntry(entries, 1, 0)
  assert.deepEqual(moved.map((e) => e.name), ['b.mp3', 'a.mp3'])
  assert.deepEqual(entries.map((e) => e.name), ['a.mp3', 'b.mp3'])
  assert.deepEqual(toManifest(entries)[0], { name: 'a.mp3', size: 10, recorded_at: '2026-10-01T01:00:00.000Z' })
})

test('datetime-local round trip', () => {
  const d = new Date(2026, 9, 1, 9, 5, 0)
  assert.equal(toLocalInput(d), '2026-10-01T09:05')
  assert.equal(fromLocalInput('2026-10-01T09:05').getTime(), d.getTime())
})
```

`tests/js/meetingUploadParts.test.mjs`:

```js
import test from 'node:test'
import assert from 'node:assert/strict'
import { PART_BYTES, planParts, isTransient, uploadParts } from '../../resources/js/Composables/meetings/uploadParts.js'

test('planParts slices every file and numbers seq globally in file order', () => {
  const parts = planParts([PART_BYTES + 5, 10])
  assert.deepEqual(parts, [
    { fileIndex: 0, seq: 0, start: 0, end: PART_BYTES },
    { fileIndex: 0, seq: 1, start: PART_BYTES, end: PART_BYTES + 5 },
    { fileIndex: 1, seq: 2, start: 0, end: 10 },
  ])
})

test('isTransient classifies axios errors', () => {
  assert.equal(isTransient({}), true)
  assert.equal(isTransient({ response: { status: 503 } }), true)
  assert.equal(isTransient({ response: { status: 429 } }), true)
  assert.equal(isTransient({ response: { status: 422 } }), false)
  assert.equal(isTransient({ response: { status: 409 } }), false)
})

const opts = (over) => ({ sleep: async () => {}, now: () => 0, minIntervalMs: 0, ...over })

test('sends parts strictly in order and reports progress', async () => {
  const sent = []
  const progress = []
  await uploadParts(opts({
    parts: [{ seq: 0 }, { seq: 1 }, { seq: 2 }],
    send: async (p) => { sent.push(p.seq) },
    onProgress: (p) => progress.push(p.done),
  }))
  assert.deepEqual(sent, [0, 1, 2])
  assert.deepEqual(progress, [1, 2, 3])
})

test('retries transient failures then succeeds', async () => {
  let fails = 2
  const sent = []
  await uploadParts(opts({ parts: [{ seq: 0 }], send: async (p) => { if (fails-- > 0) throw { response: { status: 503 } }; sent.push(p.seq) } }))
  assert.deepEqual(sent, [0])
})

test('gives up after the retry budget and throws the last error', async () => {
  await assert.rejects(uploadParts(opts({ parts: [{ seq: 0 }], retryDelays: [1, 1], send: async () => { throw { response: { status: 503 } } } })), (e) => e.response.status === 503)
})

test('permanent errors are not retried', async () => {
  let calls = 0
  await assert.rejects(uploadParts(opts({ parts: [{ seq: 0 }], send: async () => { calls++; throw { response: { status: 422 } } } })))
  assert.equal(calls, 1)
})

test('paces requests to the minimum interval', async () => {
  let t = 0
  const waits = []
  await uploadParts({ parts: [{ seq: 0 }, { seq: 1 }], send: async () => { t += 100 }, now: () => t, sleep: async (ms) => { waits.push(ms); t += ms }, minIntervalMs: 1600 })
  assert.deepEqual(waits, [1500])   // one wait between the two parts, none after the last
})
```

- [ ] **Step 2: Run** — `npm run test:js` → new tests FAIL (modules missing).

- [ ] **Step 3: Implement**

`uploadOrder.js`:

```js
// Pure helpers for ordering several recordings of one meeting by when they were recorded.

const ZOOM_GMT = /GMT(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})/
const GENERIC = /(\d{4})[-_.]?(\d{2})[-_.]?(\d{2})[ T_.-]+(\d{2})[-_.:]?(\d{2})[-_.:]?(\d{2})/

const valid = (y, mo, d, h, mi, s, date) =>
  y >= 2000 && y <= 2100 && mo >= 1 && mo <= 12 && h < 24 && mi < 60 && s < 60 &&
  date.getMonth?.() !== undefined && !Number.isNaN(date.getTime())

export function detectRecordedAt(name, lastModified) {
  const z = ZOOM_GMT.exec(name)
  if (z) {
    const [y, mo, d, h, mi, s] = z.slice(1).map(Number)
    const at = new Date(Date.UTC(y, mo - 1, d, h, mi, s))
    if (valid(y, mo, d, h, mi, s, at) && at.getUTCDate() === d) return { at, source: 'filename' }
  }
  const g = GENERIC.exec(name)
  if (g) {
    const [y, mo, d, h, mi, s] = g.slice(1).map(Number)
    const at = new Date(y, mo - 1, d, h, mi, s)
    if (valid(y, mo, d, h, mi, s, at) && at.getDate() === d && at.getMonth() === mo - 1) return { at, source: 'filename' }
  }
  return { at: new Date(lastModified), source: 'modified' }
}

const naturalCompare = (a, b) => a.localeCompare(b, 'en', { numeric: true, sensitivity: 'base' })

export function sortEntries(entries) {
  return [...entries].sort((a, b) => a.at.getTime() - b.at.getTime() || naturalCompare(a.name, b.name))
}

let nextId = 0
export function buildEntries(files) {
  return sortEntries(Array.from(files).map((file) => {
    const { at, source } = detectRecordedAt(file.name, file.lastModified)
    return { id: `f${nextId++}`, file, name: file.name, size: file.size, at, source }
  }))
}

export function moveEntry(entries, from, to) {
  if (to < 0 || to >= entries.length || from === to) return [...entries]
  const copy = [...entries]
  const [item] = copy.splice(from, 1)
  copy.splice(to, 0, item)
  return copy
}

export const toManifest = (entries) => entries.map((e) => ({ name: e.name, size: e.size, recorded_at: e.at.toISOString() }))

const p2 = (n) => String(n).padStart(2, '0')
export const toLocalInput = (d) => `${d.getFullYear()}-${p2(d.getMonth() + 1)}-${p2(d.getDate())}T${p2(d.getHours())}:${p2(d.getMinutes())}`
export const fromLocalInput = (s) => new Date(s)
```

Note: `valid()` has an odd `date.getMonth?.()` clause — drop it: `!Number.isNaN(date.getTime())` alone. (Write the final file without that clause.)

`uploadParts.js`:

```js
export const PART_BYTES = 3 * 1024 * 1024

export function planParts(sizes) {
  const parts = []
  let seq = 0
  sizes.forEach((size, fileIndex) => {
    for (let start = 0; start < size; start += PART_BYTES) {
      parts.push({ fileIndex, seq: seq++, start, end: Math.min(start + PART_BYTES, size) })
    }
  })
  return parts
}

export function isTransient(err) {
  const s = err?.response?.status
  return !s || s >= 500 || [401, 408, 419, 429].includes(s)
}

const defaultSleep = (ms) => new Promise((r) => setTimeout(r, ms))

export async function uploadParts({
  parts, send, onProgress, sleep = defaultSleep, now = () => Date.now(), minIntervalMs = 1600, retryDelays = [2000, 5000, 10000],
}) {
  let done = 0
  for (const part of parts) {
    const startedAt = now()
    for (let attempt = 0; ; attempt++) {
      try {
        await send(part)
        break
      } catch (e) {
        if (!isTransient(e) || attempt >= retryDelays.length) throw e
        await sleep(retryDelays[attempt])
      }
    }
    done++
    onProgress?.({ done, total: parts.length })
    // stay well under the server's 40 parts/minute throttle and nginx's per-IP limit
    const wait = minIntervalMs - (now() - startedAt)
    if (done < parts.length && wait > 0) await sleep(wait)
  }
}
```

- [ ] **Step 4: Run** — `npm run test:js` → all PASS.

- [ ] **Step 5: Commit**

```bash
git add resources/js/Composables/meetings/uploadOrder.js resources/js/Composables/meetings/uploadParts.js tests/js/meetingUploadOrder.test.mjs tests/js/meetingUploadParts.test.mjs
git commit -m "feat(meetings): client file ordering by recording time and paced resumable part upload"
```

---

### Task 8: Upload UI (modal, Index button, Show page)

**Files:**
- Create: `resources/js/Components/Meetings/MeetingUploadModal.vue`
- Modify: `resources/js/Pages/Meetings/Index.vue`, `resources/js/Pages/Meetings/Show.vue`, `app/Http/Controllers/Meetings/MeetingController.php` (`show` props)
- Test: `tests/Feature/Meetings/MeetingHttpTest.php` (add a prop test); manual browser check.

**Interfaces:**
- Consumes: routes `meetings.uploads.store`, `meetings.upload-parts.store`, `meetings.finish`, `meetings.participants.search`, `uploadOrder.js`, `uploadParts.js`.
- Produces: Show props `meeting.source`, `meeting.upload_files`, `meeting.upload_order_warning`.

- [ ] **Step 1: Failing test** (append to `MeetingHttpTest`):

```php
    public function test_show_exposes_upload_parts_and_order_warning(): void
    {
        $u = User::factory()->create();
        $m = Meeting::create(['organizer_id' => $u->id, 'title' => 'U', 'status' => 'ready', 'started_at' => now(), 'source' => 'upload',
            'upload_files' => [
                ['index' => 0, 'name' => 'a.mp3', 'creation_time' => '2026-10-01T10:00:00+00:00', 'start_ms' => 0, 'duration_ms' => 1000],
                ['index' => 1, 'name' => 'b.mp3', 'creation_time' => '2026-10-01T09:00:00+00:00', 'start_ms' => 1000, 'duration_ms' => 1000],
            ]]);
        $m->participants()->create(['user_id' => $u->id]);

        $this->actingAs($u)->get(route('meetings.show', $m->id))
            ->assertInertia(fn ($page) => $page->where('meeting.source', 'upload')
                ->where('meeting.upload_order_warning', true)
                ->where('meeting.upload_files.1.name', 'b.mp3'));
    }
```

(If the file does not already `use Inertia\Testing\AssertableInertia`-style helpers, the `assertInertia` macro is available on the test response in this Laravel/Inertia setup; run the test to confirm — other tests in the suite show the pattern. If not, assert with `->viewData('page')`.)

- [ ] **Step 2: Run** → FAIL. **Step 3: Controller props** — in `MeetingController::show` meeting array add:

```php
                'source' => $meeting->source,
                'upload_files' => $meeting->upload_files ?? [],
                'upload_order_warning' => $meeting->uploadOrderDiffers(),
```

- [ ] **Step 4: `MeetingUploadModal.vue`**

Build it with the same structure/classes as `MeetingStartModal.vue` (same `AppModal`, `input`/`label` class constants, consent checkbox text changed to: "I confirm that all participants were informed that this meeting was recorded, and I am allowed to upload it."). Script essentials:

```vue
<script setup>
import { ref, computed, watch } from 'vue'
import axios from 'axios'
import { router } from '@inertiajs/vue3'
import AppModal from '@/Components/AppModal.vue'
import { ArrowUpIcon, ArrowDownIcon, XMarkIcon, ShieldCheckIcon, DocumentArrowUpIcon } from '@heroicons/vue/24/outline'
import { buildEntries, sortEntries, moveEntry, toManifest, toLocalInput, fromLocalInput } from '@/Composables/meetings/uploadOrder'
import { planParts, uploadParts } from '@/Composables/meetings/uploadParts'

const props = defineProps({ show: Boolean })
const emit = defineEmits(['close'])

const MAX_FILES = 20
const MAX_TOTAL = 524_288_000
const EXT = /\.(mp3|wav|m4a|aac|mp4|mov|webm|ogg|flac|mkv)$/i

const title = ref(''); const venue = ref(''); const agenda = ref('')
const languageMode = ref('multi'); const consent = ref(false)
const entries = ref([])
const fileError = ref('')
const query = ref(''); const results = ref([]); const chosen = ref([])
const busy = ref(false); const progress = ref({ done: 0, total: 0 }); const error = ref('')
let searchTimer = null

const totalBytes = computed(() => entries.value.reduce((n, e) => n + e.size, 0))
const pct = computed(() => (progress.value.total ? Math.round((progress.value.done / progress.value.total) * 100) : 0))
const fmtSize = (b) => (b >= 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`)
const fmtAt = (d) => d.toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })

watch(() => props.show, (v) => {
  if (v) { title.value = ''; venue.value = ''; agenda.value = ''; languageMode.value = 'multi'; consent.value = false; entries.value = []; fileError.value = ''; query.value = ''; results.value = []; chosen.value = []; error.value = ''; busy.value = false; progress.value = { done: 0, total: 0 } }
})

function onPick(ev) {
  fileError.value = ''
  const picked = Array.from(ev.target.files || [])
  ev.target.value = ''
  const bad = picked.filter((f) => !EXT.test(f.name))
  const empty = picked.filter((f) => f.size === 0)
  const ok = picked.filter((f) => EXT.test(f.name) && f.size > 0)
  if (bad.length) fileError.value = `Unsupported file type: ${bad.map((f) => f.name).join(', ')}.`
  else if (empty.length) fileError.value = `Empty file: ${empty.map((f) => f.name).join(', ')}.`
  const merged = buildEntries([...entries.value.map((e) => e.file), ...ok])
  // keep timestamps the user already corrected for files that were picked earlier
  const prev = new Map(entries.value.map((e) => [e.file, e]))
  entries.value = sortEntries(merged.map((e) => (prev.has(e.file) ? { ...e, at: prev.get(e.file).at, source: prev.get(e.file).source } : e)))
  if (entries.value.length > MAX_FILES) { fileError.value = `You can upload up to ${MAX_FILES} files at once.`; entries.value = entries.value.slice(0, MAX_FILES) }
  if (totalBytes.value > MAX_TOTAL) fileError.value = 'The files are larger than 500 MB in total. Upload them as separate meetings or compress them first.'
}
const move = (i, d) => { entries.value = moveEntry(entries.value, i, i + d) }
const removeAt = (i) => { entries.value = entries.value.filter((_, k) => k !== i) }
const setAt = (e, v) => { if (v) { e.at = fromLocalInput(v); e.source = 'edited' } }
const sortByTime = () => { entries.value = sortEntries(entries.value) }

// participant search: same endpoint and behaviour as MeetingStartModal
watch(query, (q) => {
  clearTimeout(searchTimer)
  if (q.trim().length < 2) { results.value = []; return }
  searchTimer = setTimeout(async () => {
    const { data } = await axios.get(route('meetings.participants.search'), { params: { q } })
    results.value = data.filter((u) => !chosen.value.some((c) => c.id === u.id))
  }, 250)
})
const add = (u) => { chosen.value.push(u); results.value = results.value.filter((r) => r.id !== u.id); query.value = '' }
const remove = (id) => { chosen.value = chosen.value.filter((c) => c.id !== id) }

const canSubmit = computed(() => title.value.trim() && consent.value && entries.value.length && totalBytes.value <= MAX_TOTAL && !busy.value)

const blobToDataUri = (blob) => new Promise((resolve, reject) => {
  const r = new FileReader()
  r.onload = () => resolve(r.result)
  r.onerror = () => reject(r.error)
  r.readAsDataURL(blob)
})

async function submit() {
  if (!canSubmit.value) return
  busy.value = true; error.value = ''
  let id
  try {
    const { data } = await axios.post(route('meetings.uploads.store'), {
      title: title.value.trim(), venue: venue.value.trim() || null, agenda: agenda.value.trim() || null,
      language_mode: languageMode.value, participant_ids: chosen.value.map((c) => c.id), consent: true,
      files: toManifest(entries.value),
    })
    id = data.id
  } catch (e) {
    error.value = e.response?.data?.message || 'Could not start the upload.'
    busy.value = false
    return
  }

  const files = entries.value.map((e) => e.file)
  const parts = planParts(files.map((f) => f.size))
  progress.value = { done: 0, total: parts.length }
  try {
    await uploadParts({
      parts,
      onProgress: (p) => { progress.value = p },
      send: async (part) => {
        const audio_base64 = await blobToDataUri(files[part.fileIndex].slice(part.start, part.end))
        await axios.post(route('meetings.upload-parts.store', id), { file_index: part.fileIndex, seq: part.seq, audio_base64 })
      },
    })
    await axios.post(route('meetings.finish', id), { expected_chunks: parts.length })
  } catch (e) {
    error.value = e.response?.data?.message || 'The upload was interrupted. Please try again.'
    busy.value = false
    return
  }
  emit('close')
  router.visit(route('meetings.show', id))
}

const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const label = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'
</script>
```

Template: `<AppModal :show="show" title="Upload a recording" subtitle="Get a transcript and draft minutes from audio you already have." size="lg" @close="!busy && emit('close')">` containing: title input; venue + language grid; agenda; a file picker block (`<label>` styled dashed box with `DocumentArrowUpIcon`, hidden `<input type="file" multiple accept=".mp3,.wav,.m4a,.aac,.mp4,.mov,.webm,.ogg,.flac,.mkv,audio/*,video/mp4" @change="onPick">`, helper text "Recorded in several parts? Select them all — they are joined in the order of the recording time."); the ordered list (`<ol>` where each `<li>` shows index, name, size, a `datetime-local` input bound via `:value="toLocalInput(e.at)" @change="setAt(e, $event.target.value)"`, a small "from file name" / "from file date" / "edited" hint per `e.source`, up/down/remove icon buttons, and a "Sort by time" text button shown when `entries.length > 1`); `fileError` and `error` banners (`rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700`); participants picker markup copied from `MeetingStartModal.vue` (chosen chips + search input + results list); consent label; while `busy` a progress bar (`<div class="h-2 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-indigo-600" :style="{ width: pct + '%' }"/></div>` with text `Uploading… {{ pct }}% — keep this tab open`); footer Cancel (disabled while busy) and submit `bg-indigo-600 … disabled:opacity-50` labelled `busy ? 'Uploading…' : 'Upload & process'`. Add `beforeunload` protection while busy: in `watch(busy)` add/remove a `window` listener that calls `e.preventDefault(); e.returnValue = ''`.

- [ ] **Step 5: `Index.vue`** — import the modal and `ArrowUpTrayIcon`; add `const showUpload = ref(false)`; in the toolbar `div` (after the status `<select>`) add:

```vue
        <button type="button" class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="showUpload = true">
          <ArrowUpTrayIcon class="h-4 w-4" /> Upload a recording
        </button>
```

and `<MeetingUploadModal :show="showUpload" @close="showUpload = false" />` before `</div>` of the page root. Hide the button for users who cannot record is unnecessary (server authorizes; the page is already auth-only).

- [ ] **Step 6: `Show.vue`** — below the gaps banner add:

```vue
      <div v-if="meeting.upload_order_warning" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">The recording dates stored inside some files suggest a different order from the one you chose. Check that the parts below are in the right order; re-upload if not.</div>
```

and inside the recording card (after the player paragraph) a parts list when `meeting.source === 'upload' && meeting.upload_files.length > 1`:

```vue
        <ol v-if="meeting.source === 'upload' && meeting.upload_files.length > 1" class="mt-3 space-y-1 text-xs text-slate-600">
          <li v-for="f in meeting.upload_files" :key="f.index">
            <button type="button" class="text-indigo-700 hover:underline" @click="seek(f.start_ms || 0)">Part {{ f.index + 1 }}</button>
            — {{ f.name }} · {{ new Date(f.recorded_at).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) }}
          </li>
        </ol>
```

plus a small badge "Uploaded recording" in the header area (find the title row and add `<span v-if="meeting.source === 'upload'" class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium text-slate-700">Uploaded recording</span>`).

- [ ] **Step 7: Verify** — `ARTISAN_TEST tests/Feature/Meetings` → PASS; `npm run test:js` → PASS; `npx vite build` in the worktree → succeeds (do not stage `public/build`). Manual (record in the final report, do not claim it was done unless it was): open `/meetings`, pick three files out of order and check they reorder, edit a timestamp, upload tiny files, confirm Show lists parts.

- [ ] **Step 8: Commit**

```bash
git add resources/js/Components/Meetings/MeetingUploadModal.vue resources/js/Pages/Meetings/Index.vue resources/js/Pages/Meetings/Show.vue app/Http/Controllers/Meetings/MeetingController.php tests/Feature/Meetings/MeetingHttpTest.php
git commit -m "feat(meetings): Upload a recording modal (multi-file, ordered by recording time) and parts on the meeting page"
```

---

### Task 9: Capture the online meeting (mic + tab audio mixed)

**Files:**
- Create: `resources/js/Composables/meetings/captureMix.js`, `tests/js/meetingCaptureMix.test.mjs`
- Modify: `resources/js/Composables/meetings/useMeetingRecorder.js`, `resources/js/Components/Meetings/MeetingStartModal.vue`, `resources/js/Components/Meetings/MeetingRecorderWidget.vue`

**Interfaces:**
- Produces (`captureMix.js`): `canCaptureTabAudio(nav?: Navigator): boolean` (Chromium desktop with `getDisplayMedia`); `mixStreams(ctx: AudioContext, micStream, tabStream): MediaStream` (one mono stream); `tabMessage(err): string`.
- Produces (recorder): `start({ deviceId, captureMeeting, ...details })`; new exported ref `tabNotice` (string, non-fatal notice).
- Start modal emits `start` with `captureMeeting: boolean`.

- [ ] **Step 1: Failing tests** — `tests/js/meetingCaptureMix.test.mjs`:

```js
import test from 'node:test'
import assert from 'node:assert/strict'
import { canCaptureTabAudio, mixStreams, tabMessage } from '../../resources/js/Composables/meetings/captureMix.js'

const nav = (ua, api = true) => ({ userAgent: ua, mediaDevices: api ? { getDisplayMedia() {} } : {} })
const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36'
const EDGE = `${CHROME} Edg/130.0.0.0`
const FIREFOX = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:130.0) Gecko/20100101 Firefox/130.0'
const SAFARI = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.4 Safari/605.1.15'
const ANDROID = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36'
const IOS_CHROME = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/130.0 Mobile/15E148 Safari/604.1'

test('only desktop Chromium browsers with getDisplayMedia can capture tab audio', () => {
  assert.equal(canCaptureTabAudio(nav(CHROME)), true)
  assert.equal(canCaptureTabAudio(nav(EDGE)), true)
  assert.equal(canCaptureTabAudio(nav(FIREFOX)), false)
  assert.equal(canCaptureTabAudio(nav(SAFARI)), false)
  assert.equal(canCaptureTabAudio(nav(ANDROID)), false)
  assert.equal(canCaptureTabAudio(nav(IOS_CHROME)), false)
  assert.equal(canCaptureTabAudio(nav(CHROME, false)), false)
})

test('mixStreams feeds both sources into one mono destination', () => {
  const connections = []
  const node = (name) => ({ name, connect: (to) => connections.push([name, to.name]), gain: { value: 0 } })
  const dest = { name: 'dest', stream: { id: 'mixed' }, channelCount: 2, channelCountMode: 'max' }
  const ctx = {
    createMediaStreamDestination: () => dest,
    createMediaStreamSource: (s) => node(`src:${s.id}`),
    createGain: () => node('gain'),
  }
  const out = mixStreams(ctx, { id: 'mic' }, { id: 'tab' })
  assert.equal(out.id, 'mixed')
  assert.equal(dest.channelCount, 1)
  assert.equal(dest.channelCountMode, 'explicit')
  assert.deepEqual(connections.filter(([a]) => a.startsWith('src')).map(([a]) => a), ['src:mic', 'src:tab'])
  assert.equal(connections.filter(([, b]) => b === 'dest').length, 2)
})

test('tabMessage explains a cancelled or blocked share', () => {
  assert.match(tabMessage({ name: 'NotAllowedError' }), /cancel|allow/i)
  assert.match(tabMessage({}), /could not/i)
})
```

- [ ] **Step 2: Run** — `npm run test:js` → FAIL (module missing).

- [ ] **Step 3: `captureMix.js`**

```js
// Pure helpers for recording the online meeting (a browser tab's audio) together with the microphone.

// Tab-audio capture exists only in desktop Chromium. Firefox/Safari expose getDisplayMedia without audio,
// and phones cannot share a tab at all, so those users are pointed at "Upload a recording".
export function canCaptureTabAudio(nav = typeof navigator !== 'undefined' ? navigator : {}) {
  const ua = nav.userAgent || ''
  const mobile = /Android|iPhone|iPad|iPod|Mobile/i.test(ua)
  const chromium = /Chrome\/|Edg\//.test(ua)
  return !!nav.mediaDevices?.getDisplayMedia && chromium && !mobile
}

// Mic + tab audio → ONE mono stream, so a single MediaRecorder (and the existing pipeline) handles it.
export function mixStreams(ctx, micStream, tabStream) {
  const dest = ctx.createMediaStreamDestination()
  dest.channelCount = 1
  dest.channelCountMode = 'explicit'
  for (const s of [micStream, tabStream]) {
    const src = ctx.createMediaStreamSource(s)
    const gain = ctx.createGain()
    gain.gain.value = 1
    src.connect(gain)
    gain.connect(dest)
  }
  return dest.stream
}

export function tabMessage(e) {
  if (e?.name === 'NotAllowedError') return 'Sharing the meeting tab was cancelled or blocked. Allow it and choose the meeting tab, or untick "Also capture the online meeting".'
  return 'The meeting audio could not be captured.'
}
```

- [ ] **Step 4: Run** — `npm run test:js` → PASS.

- [ ] **Step 5: Recorder changes (`useMeetingRecorder.js`)**

1. Imports: `import { mixStreams, tabMessage } from './captureMix'`.
2. Module state: `const tabNotice = ref('')`, `let tabStream = null`, `let mixCtx = null`, `let recordStream = null`.
3. In `startTimers()` replace `audioCtx.createMediaStreamSource(stream)` with `audioCtx.createMediaStreamSource(recordStream || stream)` so the meter shows the mix.
4. In `releaseMedia()` add, before the existing lines: `tabStream?.getTracks().forEach((t) => t.stop()); tabStream = null; try { mixCtx?.close() } catch (e) { /* ignore */ } mixCtx = null; recordStream = null`.
5. Rewrite the top of `start()`:

```js
async function start({ deviceId = '', captureMeeting = false, ...details }) {
  errorMessage.value = ''
  tabNotice.value = ''
  justFinishedId.value = null
  if (!isSupported()) { …unchanged… }
  status.value = 'starting'

  // getDisplayMedia needs a fresh user gesture, so it must come BEFORE the (possibly slow) microphone prompt.
  if (captureMeeting) {
    try {
      tabStream = await navigator.mediaDevices.getDisplayMedia({ video: true, audio: true, selfBrowserSurface: 'exclude' })
    } catch (e) {
      fail(tabMessage(e))
      return false
    }
    if (!tabStream.getAudioTracks().length) {
      releaseMedia()
      fail('No audio was shared. Choose the meeting tab and tick "Also share tab audio" in the browser dialog.')
      return false
    }
  }

  try {
    stream = await navigator.mediaDevices.getUserMedia(audioConstraints(deviceId))
  } catch (e) {
    releaseMedia()
    fail(micMessage(e))
    return false
  }

  recordStream = stream
  if (captureMeeting) {
    mixCtx = new (window.AudioContext || window.webkitAudioContext)()
    await mixCtx.resume?.()
    recordStream = mixStreams(mixCtx, stream, tabStream)
    // The share ended (user clicked "Stop sharing" / closed the tab): keep recording the microphone.
    tabStream.getAudioTracks().forEach((t) => t.addEventListener('ended', () => {
      tabNotice.value = 'Sharing of the meeting audio stopped. Only your microphone is being recorded now.'
    }))
  }
  …meeting creation (axios.post meetings.store) unchanged…
```

   (Keep the existing `try { axios.post … } catch { releaseMedia(); fail(...) }` — `releaseMedia()` now also stops the tab stream.) Change the recorder construction to `new MediaRecorder(recordStream, { mimeType: MIME, audioBitsPerSecond: captureMeeting ? 48000 : 32000 })`. The existing `stream.getAudioTracks().forEach(... 'ended' → endEarly)` stays on the **microphone** stream only, which is the desired behaviour.
6. Add `tabNotice` to the returned object.

- [ ] **Step 6: Start modal** — import `canCaptureTabAudio` from `captureMix`; add `const captureMeeting = ref(false)` and `const canCapture = canCaptureTabAudio()`; reset `captureMeeting.value = false` in the `show` watcher; include `captureMeeting: captureMeeting.value && canCapture` in the emitted payload. Template, after the Microphone block:

```vue
      <div v-if="canCapture" class="rounded-lg border border-slate-200 bg-slate-50 p-3">
        <label class="flex items-start gap-3">
          <input v-model="captureMeeting" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
          <span class="text-sm text-slate-700">
            Also capture the online meeting (Google Meet / Zoom in the browser)
            <span class="mt-0.5 block text-xs text-slate-500">You will pick the meeting tab and must tick “Also share tab audio”. Use headphones, or your microphone will re-record the other participants from your speakers.</span>
          </span>
        </label>
      </div>
      <p v-else class="text-xs text-slate-500">To record an online meeting, use Chrome or Edge on a computer, or upload the recording afterwards with “Upload a recording” on the Meetings page.</p>
```

- [ ] **Step 7: Widget** — inside the active-recording card (the block shown while `active`), add under the timer/level UI: `<p v-if="r.tabNotice.value" class="mt-2 rounded-lg bg-amber-50 px-2.5 py-1.5 text-xs text-amber-800">{{ r.tabNotice.value }}</p>`.

- [ ] **Step 8: Verify** — `npm run test:js` → PASS; `npx vite build` → succeeds. Manual browser checks the owner must do (state these honestly in the report as NOT verified by automation): (a) share a Meet tab with audio → both voices in the recording; (b) share without the audio box → clear message, nothing created; (c) click "Stop sharing" mid-meeting → notice appears, recording continues; (d) 10-minute recording with the MIS tab in the background → no dropped chunks (the Show page "audio segments lost" banner must be absent).

- [ ] **Step 9: Commit**

```bash
git add resources/js/Composables/meetings/captureMix.js resources/js/Composables/meetings/useMeetingRecorder.js resources/js/Components/Meetings/MeetingStartModal.vue resources/js/Components/Meetings/MeetingRecorderWidget.vue tests/js/meetingCaptureMix.test.mjs
git commit -m "feat(meetings): capture the online meeting tab audio mixed with the microphone (desktop Chrome/Edge)"
```

---

### Task 10: Whole-branch verification and hand-off

**Files:** none (memory note optional after owner sign-off).

- [ ] **Step 1: Full checks**

Run: `ARTISAN_TEST tests/Feature/Meetings` → all PASS (note skipped ffmpeg tests, if any, honestly); `npm run test:js` → all PASS; `npx vite build` → success; `git status --short` → clean apart from untracked `vendor`/`.env`/`node_modules`/`public/build` (never commit those).

- [ ] **Step 2: Real-file smoke (needs ffmpeg in the dev container)**

With Task 0 Step 3 done, create two tones and run them through the real pipeline in tinker inside the container: build `AudioNormalizer`, `normalize` a wav and an mp3 to m4a, `concat`, then `ffprobe` the result and confirm the duration equals the sum. Report the output.

- [ ] **Step 3: Report to the owner** — list what was verified by automation vs. what needs a human (iPhone playback of a NEW recording and of meeting #2 after `artisan meetings:normalize-audio 2` on prod; the four browser checks in Task 9; a real multi-file Zoom upload; real Taglish quality). State the deploy prerequisites: image rebuild (ffmpeg), pre-deploy migration `2026_10_01_090000_…`, and that `docker compose build php` is needed for the dev image. **Do not merge, push or deploy** until the owner says so; a same-day deploy must not bump the app version (a bump re-emails 157 employees) unless the owner asks for a release.

---

## Self-Review Notes

- **Spec coverage:** §2.1 (normalise, fallback, streamer headers, player, command, images) → Tasks 2–4; §2.2 capture → Task 9; §2.3 upload incl. multi-file ordering, limits, transport, guards, Show parts, order warning → Tasks 5–8; §2.4 schema → Task 1; §3 tests → each task; §4 risks → Task 9/10 manual checks; ffprobe duration for uploads → Task 6; out-of-scope items untouched.
- **Type consistency:** `audio_format` values `m4a|webm|null` (Tasks 1,3,4,8); `upload_files` entry keys `index,name,size,recorded_at,start_ms,duration_ms,creation_time` (Tasks 1,5,6,8); `MeetingRecordingException` reasons match the controller `match` (Task 5); JS `planParts` parts `{fileIndex,seq,start,end}` consumed by the modal (Tasks 7,8); `uploadParts` option names identical in tests and modal.
- **Known dependency on the real environment:** Task 2's real-ffmpeg tests and Task 10's smoke run need ffmpeg in the dev container; the plan says so and the tests skip (not fail) without it.
