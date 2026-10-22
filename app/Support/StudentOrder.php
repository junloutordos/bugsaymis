<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

/**
 * One place that decides how student lists are ordered.
 *
 * Two modes: 'alpha' (last, first, middle) and 'sex' (males, then females, each alphabetical).
 * A user's saved choice (users.student_list_sort) wins on every list; with no saved choice each
 * list keeps its own default, so nothing changes until someone flips the toggle.
 */
class StudentOrder
{
    public const ALPHA = 'alpha';
    public const SEX = 'sex';

    public static function mode(string $default = self::ALPHA): string
    {
        // No app container (plain unit tests, CLI one-offs) or nobody logged in: the list's own default applies.
        try {
            $user = auth()->user();
        } catch (\Throwable) {
            $user = null;
        }
        $saved = $user instanceof User ? $user->student_list_sort : null;

        return in_array($saved, [self::ALPHA, self::SEX], true) ? $saved : $default;
    }

    public static function bySex(string $default = self::ALPHA): bool
    {
        return self::mode($default) === self::SEX;
    }

    /** Legacy rows hold "Male"/"Female", a few hold "M"/"F". */
    public static function sexRank(?string $sex): int
    {
        return strtoupper(substr(trim((string) $sex), 0, 1)) === 'M' ? 0 : 1;
    }

    public static function sexRankSql(string $column): string
    {
        return "CASE WHEN UPPER(LEFT(TRIM(COALESCE({$column}, '')), 1)) = 'M' THEN 0 ELSE 1 END";
    }

    /**
     * For query chains: `->when(StudentOrder::bySex('alpha'), StudentOrder::sexFirst('s.sex'))` placed
     * before the existing last/first-name orderBy lines puts males ahead of females.
     */
    public static function sexFirst(string $column): \Closure
    {
        return fn ($query) => $query->orderByRaw(self::sexRankSql($column));
    }

    /**
     * Order a query by the user's chosen mode. Pass $sex = null when the list has no sex column
     * (it then falls back to alphabetical).
     */
    public static function orderQuery(
        QueryBuilder|EloquentBuilder $query,
        string $default,
        string $last,
        string $first,
        ?string $middle = null,
        ?string $sex = null,
    ): QueryBuilder|EloquentBuilder {
        if ($sex !== null && self::bySex($default)) {
            $query->orderByRaw(self::sexRankSql($sex));
        }
        $query->orderBy($last)->orderBy($first);
        if ($middle !== null) {
            $query->orderBy($middle);
        }

        return $query;
    }

    /**
     * Sort in-memory rows. $get returns [sex, last, first, middle] for a row.
     *
     * @param  iterable<mixed>  $rows
     * @param  callable(mixed):array{0:?string,1:?string,2:?string,3:?string}  $get
     * @return array<int,mixed>
     */
    public static function sortRows(iterable $rows, string $default, callable $get): array
    {
        $bySex = self::bySex($default);
        $rows = is_array($rows) ? $rows : iterator_to_array($rows, false);

        usort($rows, function ($a, $b) use ($get, $bySex) {
            [$sa, $la, $fa, $ma] = $get($a);
            [$sb, $lb, $fb, $mb] = $get($b);

            return ($bySex ? self::sexRank($sa) <=> self::sexRank($sb) : 0)
                ?: strcmp(self::nameKey($la), self::nameKey($lb))
                ?: strcmp(self::nameKey($fa), self::nameKey($fb))
                ?: strcmp(self::nameKey($ma), self::nameKey($mb));
        });

        return array_values($rows);
    }

    /** Trimmed, case-insensitive, accent-blind: a byte compare puts "MARCO" before "Maclang". */
    public static function nameKey(?string $name): string
    {
        $name = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $name)));

        return strtr($name, [
            'ñ' => 'n', 'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
        ]);
    }
}
