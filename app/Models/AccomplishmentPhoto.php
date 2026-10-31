<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccomplishmentPhoto extends Model
{
    protected $fillable = [
        'accomplishment_id',
        'google_drive_file_id',
        'google_drive_link',
        'file_name',
        'local_path',
    ];

    protected $appends = ['url'];

    /**
     * Where a viewer opens the proof: uploaded files stream through an authorized route (the S3 bucket is private);
     * legacy Google Drive proofs keep their Drive link.
     */
    public function getUrlAttribute(): ?string
    {
        return $this->local_path
            ? route('my-accomplishments.photos.file', $this->id)
            : $this->google_drive_link;
    }

    public function accomplishment()
    {
        return $this->belongsTo(Accomplishment::class);
    }
}
