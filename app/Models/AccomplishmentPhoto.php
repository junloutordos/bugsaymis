<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AccomplishmentPhoto extends Model
{
    protected static function booted(): void
    {
        $reset = function (self $photo) {
            $entry = Accomplishment::find($photo->accomplishment_id);
            if ($entry) {
                \App\Services\IPCRV2\Rating\EvidenceChange::on([$entry->ipcr_v2_core_item_id], [$entry->ipcr_v2_support_item_id]);
            }
        };
        static::created($reset);
        static::deleted($reset);
    }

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
