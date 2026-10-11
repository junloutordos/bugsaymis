<?php

namespace App\Models\ClassRecord;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One subject teacher's E / VG / NI rating of one student on the 7 CIM 4.6 traits for a quarter. */
class ClassRecordCharacterRating extends Model
{
    public const TRAIT_COLUMNS = ['A' => 'trait_a', 'B' => 'trait_b', 'C' => 'trait_c', 'D' => 'trait_d', 'E' => 'trait_e', 'F' => 'trait_f', 'G' => 'trait_g'];

    public const SCALE = ['E', 'VG', 'NI'];

    protected $table = 'class_record_character_ratings';

    protected $fillable = [
        'class_record_quarter_id', 'class_record_student_id', 'rater_id',
        'trait_a', 'trait_b', 'trait_c', 'trait_d', 'trait_e', 'trait_f', 'trait_g',
    ];

    protected $casts = [
        'class_record_quarter_id' => 'integer',
        'class_record_student_id' => 'integer',
        'rater_id' => 'integer',
    ];

    public function quarter(): BelongsTo
    {
        return $this->belongsTo(ClassRecordQuarter::class, 'class_record_quarter_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(ClassRecordStudent::class, 'class_record_student_id');
    }

    /** @return array<string,?string> trait code (A..G) => rating */
    public function traitMap(): array
    {
        $out = [];
        foreach (self::TRAIT_COLUMNS as $code => $col) {
            $out[$code] = $this->{$col};
        }

        return $out;
    }
}
