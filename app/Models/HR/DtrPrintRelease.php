<?php

namespace App\Models\HR;

use Illuminate\Database\Eloquent\Model;

/** HR let a DTR print although these gate passes are still unreturned. */
class DtrPrintRelease extends Model
{
    protected $table = 'dtr_print_releases';

    protected $fillable = ['user_id', 'gatepass_ids', 'reason', 'released_by'];

    protected $casts = ['gatepass_ids' => 'array'];
}
