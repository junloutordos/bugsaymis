<?php

namespace App\Console\Commands;

use App\Services\VersionComputationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ReleaseChangelog extends Command
{
    protected $signature = 'changelog:release
        {major : Epoch major version, e.g. 2}
        {remarks : One-line summary of this release}
        {--feature=* : A shipped feature bullet (repeatable)}
        {--fix=* : A shipped fix bullet (repeatable)}
        {--improvement=* : A shipped improvement bullet (repeatable)}
        {--preview-title= : Marks the release as a Preview/pilot module and names it (requires --preview-note)}
        {--preview-note= : One-sentence pilot-testing notice shown with the release}
        {--preview-detail=* : A detail bullet about the preview module (repeatable; not counted in the version)}';

    protected $description = 'Curate a new changelog entry and mechanically derive its 2.xx.yyy version number.';

    public function handle(VersionComputationService $versions): int
    {
        $major = (int) $this->argument('major');
        $changes = [
            'features' => $this->option('feature'),
            'fixes' => $this->option('fix'),
            'improvements' => $this->option('improvement'),
        ];

        if (! $changes['features'] && ! $changes['fixes'] && ! $changes['improvements']) {
            $this->error('Provide at least one --feature, --fix, or --improvement.');

            return self::FAILURE;
        }

        $previewTitle = trim((string) $this->option('preview-title'));
        $previewNote = trim((string) $this->option('preview-note'));
        $previewDetails = array_values(array_filter(array_map('trim', $this->option('preview-detail'))));

        if (($previewTitle !== '' || $previewNote !== '' || $previewDetails) && ($previewTitle === '' || $previewNote === '')) {
            $this->error('A preview needs both --preview-title and --preview-note.');

            return self::FAILURE;
        }

        // Counted bullets only (features/fixes/improvements) feed the version number; the preview block is
        // presentation-only and is added after the version is computed.
        $computed = $versions->nextVersion($major, $changes);

        if ($previewTitle !== '') {
            $changes['preview'] = [
                'label' => 'Preview',
                'title' => $previewTitle,
                'note' => $previewNote,
                'details' => $previewDetails,
            ];
        }

        DB::table('app_versions')->update(['is_current' => false]);
        DB::table('app_versions')->insert([
            'version' => $computed['version'],
            'date' => now()->toDateString(),
            'remarks' => $this->argument('remarks'),
            'changes' => json_encode($changes),
            'is_current' => true,
            'is_visible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->writeComposerVersion($computed['version']);

        Cache::forget('app.version');

        $this->info("Released {$computed['version']} — {$this->argument('remarks')}");

        return self::SUCCESS;
    }

    private function writeComposerVersion(string $version): void
    {
        $composerPath = base_path('composer.json');
        $composer = json_decode(file_get_contents($composerPath), true);
        $composer['version'] = $version;

        file_put_contents(
            $composerPath,
            json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL
        );
    }
}
