<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who rates each IPCR row, what is not applicable, and which rating rules a record follows. Additive only. */
return new class extends Migration
{
    private const ITEM_TABLES = ['ipcr_v2_core_items', 'ipcr_v2_support_items'];

    private function columns(): array
    {
        return [
            'work_distribution_plan_id' => fn (Blueprint $t) => $t->unsignedBigInteger('work_distribution_plan_id')->nullable(),
            'rater_id' => fn (Blueprint $t) => $t->unsignedBigInteger('rater_id')->nullable()->index(),
            'rater_reason' => fn (Blueprint $t) => $t->string('rater_reason')->nullable(),
            'rated_by_id' => fn (Blueprint $t) => $t->unsignedBigInteger('rated_by_id')->nullable(),
            'rated_at' => fn (Blueprint $t) => $t->timestamp('rated_at')->nullable(),
            'plan_na_columns' => fn (Blueprint $t) => $t->json('plan_na_columns')->nullable(),
            'na_columns' => fn (Blueprint $t) => $t->json('na_columns')->nullable(),
            'na_columns_by_id' => fn (Blueprint $t) => $t->unsignedBigInteger('na_columns_by_id')->nullable(),
            'na_reason' => fn (Blueprint $t) => $t->string('na_reason', 1000)->nullable(),
            'na_requested_by' => fn (Blueprint $t) => $t->unsignedBigInteger('na_requested_by')->nullable(),
            'na_confirmed_by' => fn (Blueprint $t) => $t->unsignedBigInteger('na_confirmed_by')->nullable(),
            'na_confirmed_at' => fn (Blueprint $t) => $t->timestamp('na_confirmed_at')->nullable(),
        ];
    }

    public function up(): void
    {
        foreach (self::ITEM_TABLES as $table) {
            foreach ($this->columns() as $column => $add) {
                if (! Schema::hasColumn($table, $column)) {
                    Schema::table($table, $add);
                }
            }
        }

        if (! Schema::hasColumn('ipcr_v2_records', 'rating_rules_version')) {
            // 1 = one supervisor rates (today's rules); 2 = row raters with not-applicable.
            Schema::table('ipcr_v2_records', fn (Blueprint $t) => $t->unsignedTinyInteger('rating_rules_version')->default(1));
        }
    }

    public function down(): void
    {
        foreach (self::ITEM_TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(array_keys($this->columns())));
        }
        Schema::table('ipcr_v2_records', fn (Blueprint $t) => $t->dropColumn('rating_rules_version'));
    }
};
