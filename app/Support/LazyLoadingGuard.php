<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Reports N+1 queries (a relation loaded one row at a time) without changing behaviour: the relation still loads.
 * Each model and relation is logged once a day, with the line that triggered it.
 */
class LazyLoadingGuard
{
    /** @var array<string,true> already handled in this process, so a long loop costs one cache call */
    private static array $seen = [];

    public static function register(): void
    {
        Model::preventLazyLoading();
        Model::handleLazyLoadingViolationUsing(fn (Model $model, string $relation) => self::report($model, $relation));
    }

    public static function forget(): void
    {
        self::$seen = [];
    }

    public static function report(Model $model, string $relation): void
    {
        $key = $model::class.'.'.$relation;
        if (isset(self::$seen[$key])) {
            return;
        }
        self::$seen[$key] = true;

        // Reporting must never break the page that triggered it.
        rescue(function () use ($model, $relation, $key) {
            if (Cache::add('nplus1:'.$key, true, now()->addDay())) {
                Log::warning('Lazy loading (N+1)', ['model' => $model::class, 'relation' => $relation, 'where' => self::caller()]);
            }
        }, null, false);
    }

    /** First line outside vendor/ and this class, relative to the project. */
    private static function caller(): ?string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60) as $frame) {
            $file = $frame['file'] ?? '';
            if ($file !== '' && $file !== __FILE__ && ! str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)) {
                return ltrim(str_replace(base_path(), '', $file), '/').':'.($frame['line'] ?? 0);
            }
        }

        return null;
    }
}
