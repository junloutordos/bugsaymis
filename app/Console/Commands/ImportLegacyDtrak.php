<?php

namespace App\Console\Commands;

use App\Models\DocumentType;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class ImportLegacyDtrak extends Command
{
    protected $signature = 'dts:import-legacy
        {--database=dtrak_legacy : Schema on the default MySQL server that holds the legacy dump}
        {--apply : Write to the database (default is a dry run)}
        {--check-drive : Probe every legacy Google Drive link (public / restricted / gone)}
        {--limit=0 : Only process the first N routes}';

    protected $description = 'Import the legacy DTRAK external-communications database as completed external documents';

    private array $stats = [
        'routes' => 0, 'imported' => 0, 'skipped_existing' => 0,
        'routings' => 0, 'dup_receivers' => 0, 'unmatched_receivers' => 0,
        'drive_links' => 0, 'file_tokens' => 0, 'no_file' => 0, 'bad_dates' => 0, 'orphan_receivers' => 0,
    ];
    private array $unmatched = [];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'APPLY mode — writing to the database.' : 'DRY RUN — nothing will be written.');

        Config::set('database.connections.legacy_dtrak', array_merge(
            Config::get('database.connections.' . Config::get('database.default')),
            ['database' => $this->option('database'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci']
        ));
        $legacy = DB::connection('legacy_dtrak');

        $type    = DocumentType::where('name', 'Letter/Correspondence')->firstOrFail();
        $records = User::where('email', 'records@crc.pshs.edu.ph')->first()
            ?? User::havingRole('Records')->where('status', '<>', 'inactive')->firstOrFail();

        // email -> MIS user id (active accounts win over inactive ones)
        $users = User::orderByRaw("status = 'inactive' desc")->get(['id', 'email'])
            ->filter(fn ($u) => $u->email)->keyBy(fn ($u) => strtolower(trim($u->email)));
        // The shared OCD mailbox has no MIS account of its own — it stands for whoever holds the OCD role
        $ocdIds = User::havingRole('OCD')->where('status', '<>', 'inactive')->pluck('id')->all();
        $names = $legacy->table('employees')->pluck('fullname', 'email')->mapWithKeys(fn ($n, $e) => [strtolower(trim($e)) => trim(preg_replace('/\s+/', ' ', $n))]);

        $receivers = $legacy->table('receivers')->orderBy('id')->get()->groupBy('route_id');
        $routeIds  = $legacy->table('routes')->pluck('route_id')->flip();
        $this->stats['orphan_receivers'] = $receivers->keys()->reject(fn ($k) => $routeIds->has($k))->count();

        $existing = DB::table('documents')->whereNotNull('legacy_route_id')->pluck('legacy_route_id')->flip();
        $driveIds = [];

        $query = $legacy->table('routes')->orderBy('id');
        if ((int) $this->option('limit') > 0) {
            $query->limit((int) $this->option('limit'));
        }

        foreach ($query->get() as $r) {
            $this->stats['routes']++;
            if ($existing->has($r->route_id)) {
                $this->stats['skipped_existing']++;
                continue;
            }

            $createdAt = $this->dt($r->date_created, $r->time_created) ?? $this->dt($r->date_uploaded, $r->time_uploaded)
                ?? $this->dt($r->date_receivedocd, $r->time_receivedocd);
            $sentAt    = $this->dt($r->date_transmitted, $r->time_transmitted) ?? $createdAt;
            if ($createdAt && $sentAt && $createdAt->gt($sentAt)) {
                $createdAt = $sentAt->copy();
            }
            $ocdAt     = $this->dt($r->date_receivedocd, $r->time_receivedocd);

            // Receivers: collapse duplicates, split into MIS accounts vs. people we cannot link
            $linked = [];
            $loose  = [];
            foreach ($receivers->get($r->route_id, collect()) as $rc) {
                $email = strtolower(trim($rc->emp_id));
                $uids  = $email === 'ocd@crc.pshs.edu.ph' && $ocdIds
                    ? $ocdIds
                    : array_filter([$users->get($email)?->id]);
                if ($uids) {
                    foreach ($uids as $uid) {
                        isset($linked[$uid]) ? $this->stats['dup_receivers']++ : $linked[$uid] = $email;
                    }
                } elseif (! isset($loose[$email])) {
                    $loose[$email] = $names->get($email) ?: $email;
                    $this->stats['unmatched_receivers']++;
                    $this->unmatched[$email] = ($this->unmatched[$email] ?? 0) + 1;
                } else {
                    $this->stats['dup_receivers']++;
                }
            }

            // Attachment: only a Google Drive link survives; a bare token is the old upload key
            $sender = trim($r->sender);
            $driveId = null;
            if (preg_match('#^https://drive\.google\.com/file/d/([\w-]+)#', $sender, $m)) {
                $driveId = $m[1];
                $driveIds[$r->route_id] = $m[1];
                $this->stats['drive_links']++;
            } elseif ($sender !== '') {
                $this->stats['file_tokens']++;
            } else {
                $this->stats['no_file']++;
            }

            $notes = [];
            if ($ocdAt) {
                $notes[] = 'Received by OCD: ' . $ocdAt->format('M j, Y g:i A') . '.';
            }
            if ($loose) {
                $notes[] = 'Also sent to (no MIS account): ' . implode('; ', array_values($loose)) . '.';
            }
            if ($sender !== '' && ! $driveId) {
                $notes[] = 'Original file was not migrated from the legacy system.';
            }

            if (! $apply) {
                $this->stats['imported']++;
                $this->stats['routings'] += count($linked);
                continue;
            }

            DB::transaction(function () use ($r, $type, $records, $createdAt, $sentAt, $linked, $driveId, $sender, $notes) {
                $now = now();
                $docId = DB::table('documents')->insertGetId([
                    'tracking_no'        => $r->route_id,
                    'document_type_id'   => $type->id,
                    'subject'            => trim($r->subject) ?: '(no subject)',
                    'description'        => $notes ? implode("\n", $notes) : null,
                    'is_confidential'    => false,
                    'urgency'            => 'Normal',
                    'priority'           => 'Normal',
                    'origin_type'        => 'external',
                    'date_received'      => $createdAt?->toDateString(),
                    'completed_at'       => $sentAt,
                    'created_by'         => $records->id,
                    'current_holder_id'  => null,
                    'overall_status'     => 'Completed',
                    'legacy_route_id'    => $r->route_id,
                    'legacy_imported_at' => $now,
                    'legacy_file_token'  => ($sender !== '' && ! $driveId) ? substr($sender, 0, 100) : null,
                    'created_at'         => $createdAt ?? $now,
                    'updated_at'         => $sentAt ?? $now,
                ]);

                foreach (array_keys($linked) as $uid) {
                    DB::table('document_routings')->insert([
                        'document_id'  => $docId,
                        'sequence'     => 1,
                        'sender_id'    => $records->id,
                        'receiver_id'  => $uid,
                        'status'       => 'Forwarded',
                        'forwarded_at' => $sentAt,
                        'remarks'      => 'Imported from legacy DTRAK',
                        'is_terminal'  => false,
                        'created_at'   => $createdAt ?? $now,
                        'updated_at'   => $sentAt ?? $now,
                    ]);
                }

                if ($driveId) {
                    DB::table('document_attachments')->insert([
                        'document_id'    => $docId,
                        'file_name'      => 'Legacy scan (Google Drive)',
                        'file_path'      => null,
                        'gdrive_file_id' => $driveId,
                        'gdrive_link'    => "https://drive.google.com/file/d/{$driveId}/view",
                        'kind'           => 'scan',
                        'uploaded_by'    => $records->id,
                        'created_at'     => $createdAt ?? $now,
                        'updated_at'     => $createdAt ?? $now,
                    ]);
                }
            });
            $this->stats['imported']++;
            $this->stats['routings'] += count($linked);
        }

        $this->table(['Metric', 'Count'], collect($this->stats)->map(fn ($v, $k) => [$k, $v])->values()->all());

        arsort($this->unmatched);
        $this->line('Unmatched receivers: ' . count($this->unmatched) . ' distinct addresses. Top 15:');
        foreach (array_slice($this->unmatched, 0, 15, true) as $e => $n) {
            $this->line("  {$e}  ×{$n}");
        }

        if ($this->option('check-drive')) {
            $this->checkDrive($driveIds);
        }

        return self::SUCCESS;
    }

    /** Probe the public view URL without following redirects: 200 = open link, 302/303 = sign-in wall, 404 = gone. */
    private function checkDrive(array $driveIds): void
    {
        $this->info('Probing ' . count($driveIds) . ' Drive links…');
        $tally = [];
        $bad   = [];
        foreach (array_chunk($driveIds, 10, true) as $chunk) {
            $responses = Http::pool(fn ($pool) => collect($chunk)->map(
                fn ($id, $route) => $pool->as($route)->withOptions(['allow_redirects' => false])->timeout(20)->get("https://drive.google.com/file/d/{$id}/view")
            )->all());
            foreach ($responses as $route => $resp) {
                $code = $resp instanceof \Throwable ? 'error' : $resp->status();
                if ($resp instanceof \Throwable && ! isset($tally['error'])) {
                    $this->warn('First error: ' . $resp->getMessage());
                }
                $tally[$code] = ($tally[$code] ?? 0) + 1;
                if ($code !== 200) {
                    $bad[] = "{$route}  {$code}  {$chunk[$route]}";
                }
            }
        }
        ksort($tally);
        foreach ($tally as $code => $n) {
            $this->line("  HTTP {$code}: {$n}");
        }
        $path = sys_get_temp_dir() . '/dtrak_drive_unreachable.txt';
        file_put_contents($path, implode("\n", $bad) . "\n");
        $this->line('Non-200 list written to ' . $path);
    }

    private function dt(?string $date, ?string $time): ?Carbon
    {
        $date = trim((string) $date);
        if ($date === '') {
            return null;
        }
        try {
            $slashed = preg_match('#^\d{1,2}/\d{1,2}/\d{4}$#', $date);
            $day = $slashed ? Carbon::createFromFormat('m/d/Y', $date) : Carbon::parse($date);
            // A future date typed as dd/mm instead of mm/dd (e.g. 12/08 for 12 Aug)
            if ($slashed && $day->isFuture()) {
                $day = Carbon::createFromFormat('d/m/Y', $date);
            }
        } catch (\Throwable) {
            $this->stats['bad_dates']++;
            return null;
        }
        // Typos such as year 0206 in the source — treat as unknown and let the caller fall back
        if ($day->year < 2023 || $day->gt(now()->addDay())) {
            $this->stats['bad_dates']++;
            return null;
        }
        $time = trim((string) $time);
        return $day->setTimeFromTimeString($time !== '' ? $time : '00:00:00');
    }
}
