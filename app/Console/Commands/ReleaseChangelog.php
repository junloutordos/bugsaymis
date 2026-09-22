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
        {--improvement=* : A shipped improvement bullet (repeatable)}';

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

        $computed = $versions->nextVersion($major, $changes);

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
