<?php

namespace App\Services\Atlas\Dyna;

use Illuminate\Support\Facades\Schema;

/**
 * What the data explorer may touch. Tables and columns are read from the live schema, so new modules appear without code;
 * secrets are removed by name, whatever the table. Nothing here ever reaches the model except allowed names.
 */
class DynaDataCatalog
{
    /** Tables that are never readable: credentials, sessions, queues, caches, private conversations and messages. */
    private const DENIED_TABLES = '/^(sessions|jobs|job_batches|failed_jobs|cache|cache_locks|migrations|password_resets?|password_reset_tokens|personal_access_tokens|notifications|messages|chat_[a-z_]+|dyna_[a-z_]+|oauth_[a-z_]+|telescope_[a-z_]+|pulse_[a-z_]+|two_factor[a-z_]*|[a-z_]*token[a-z_]*|[a-z_]*secret[a-z_]*|[a-z_]*mobile_link[a-z_]*)$/i';

    /** Columns that are never readable. */
    private const DENIED_COLUMNS = '/(password|passwd|remember|token|secret|api_?key|private_?key|(^|_)pin($|_)|otp|two_?factor|credential|cipher|encrypted|(^|_)salt($|_)|signature|session)/i';

    /** Tables about students (and their health, guidance, discipline and dorm life). */
    private const STUDENT_TABLES = '/(student|enroll|learner|guidance|medical|clinic|discipline|dorm|^rh_|^egcu)/i';

    /** In those tables, columns that identify or reach a person. */
    private const PRIVATE_COLUMNS = '/(name|lrn|birth|address|contact|email|phone|mobile|(^|_)cp($|_)|mother|father|guardian|parent|barangay|municipal|province|houseno|religion|citizen|ethnic|nickname|remarks|diagnos|complaint|treatment|medication)/i';

    /** @var array<string,list<string>> */
    private array $columnCache = [];

    private ?array $tableCache = null;

    public function tableAllowed(string $table): bool
    {
        return preg_match('/^[a-z0-9_]+$/i', $table) === 1
            && preg_match(self::DENIED_TABLES, $table) !== 1
            && in_array($table, $this->tables(), true);
    }

    /** @return list<string> */
    public function tables(): array
    {
        return $this->tableCache ??= array_values(array_filter(Schema::getTableListing(null, false), fn ($t) => preg_match(self::DENIED_TABLES, $t) !== 1));
    }

    /** @return list<string> the columns of a table that may be read */
    public function columns(string $table): array
    {
        return $this->columnCache[$table] ??= array_values(array_filter(
            Schema::hasTable($table) ? Schema::getColumnListing($table) : [],
            fn ($c) => preg_match(self::DENIED_COLUMNS, $c) !== 1,
        ));
    }

    public function isPrivateColumn(string $table, string $column): bool
    {
        return preg_match(self::STUDENT_TABLES, $table) === 1 && preg_match(self::PRIVATE_COLUMNS, $column) === 1;
    }

    /**
     * Tables that match a topic by name or by a column name, best matches first.
     *
     * @return list<array{table:string,columns:list<string>,private_columns:list<string>}>
     */
    public function search(string $topic, int $limit = 8): array
    {
        $words = array_values(array_filter(preg_split('/[^a-z0-9]+/i', mb_strtolower($topic)), fn ($w) => mb_strlen($w) >= 3));
        if ($words === []) {
            return [];
        }

        $scored = [];
        foreach ($this->tables() as $table) {
            $name = mb_strtolower($table);
            $score = 0;
            foreach ($words as $w) {
                $score += $name === $w ? 10 : (str_contains($name, $w) ? 5 : 0);
            }
            if ($score === 0) {
                $cols = implode(' ', array_map('mb_strtolower', $this->columns($table)));
                foreach ($words as $w) {
                    $score += str_contains($cols, $w) ? 1 : 0;
                }
            }
            if ($score > 0) {
                $scored[$table] = $score;
            }
        }
        arsort($scored);

        return array_map(fn ($table) => [
            'table' => $table,
            'columns' => $this->columns($table),
            'private_columns' => array_values(array_filter($this->columns($table), fn ($c) => $this->isPrivateColumn($table, $c))),
        ], array_slice(array_keys($scored), 0, $limit));
    }
}
