<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommitteeDocument extends Model
{
    public const CATEGORIES = [
        'resolution' => 'Resolution',
        'report'     => 'Report',
        'reference'  => 'Reference',
        'minutes'    => 'Minutes',
        'other'      => 'Other',
    ];

    protected $fillable = ['committee_id', 'title', 'category', 'file_path', 'file_name', 'mime', 'size', 'version_note', 'uploaded_by'];

    protected $casts = ['size' => 'integer'];

    public function committee()
    {
        return $this->belongsTo(Committee::class);
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
