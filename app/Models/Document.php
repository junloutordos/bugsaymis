<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Document extends Model
{
    use HasFactory;

    protected $fillable = [
        'tracking_no',
        'document_type_id',
        'subject',
        'description',
        'is_confidential',
        'is_personal',
        'personal_recipient_id',
        'urgency',
        'origin_type',
        'source_office',
        'sender_name',
        'date_of_document',
        'date_received',
        'document_number',
        'priority',
        'deadline_at',
        'completed_at',
        'created_by',
        'current_holder_id',
        'overall_status',
        'calendar_activity_id',
        'calendar_proposal_id',
    ];

    protected $casts = [
        'is_confidential'  => 'boolean',
        'is_personal'      => 'boolean',
        'date_of_document' => 'date:Y-m-d',
        'date_received'    => 'date:Y-m-d',
        'deadline_at'      => 'datetime',
        'completed_at'     => 'datetime',
    ];

    protected static function booted(): void
    {
        // Internal documents get DOC-YYYY-NNNNN after creation; external ones are numbered up front by DocumentNumberService
        static::created(function (Document $document) {
            if ($document->tracking_no !== 'TEMP') {
                return;
            }

            $document->tracking_no = 'DOC-' . now()->year . '-' . str_pad($document->id, 5, '0', STR_PAD_LEFT);
            $document->saveQuietly();
        });
    }

    public function coProponents()
    {
        return $this->belongsToMany(User::class, 'document_co_proponents')->withTimestamps();
    }

    public function isCoProponent(User $user): bool
    {
        return $this->coProponents()->where('users.id', $user->id)->exists();
    }

    public function documentType()
    {
        return $this->belongsTo(DocumentType::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function currentHolder()
    {
        return $this->belongsTo(User::class, 'current_holder_id');
    }

    public function attachments()
    {
        return $this->hasMany(DocumentAttachment::class);
    }

    public function routings()
    {
        return $this->hasMany(DocumentRouting::class)->orderBy('sequence');
    }

    public function officeDispatches()
    {
        return $this->hasMany(DocumentOfficeDispatch::class)->orderBy('id');
    }

    public function routingSlips()
    {
        return $this->hasMany(DocumentRoutingSlip::class)->orderBy('id');
    }

    public function latestRouting()
    {
        return $this->hasOne(DocumentRouting::class)->latestOfMany();
    }
}
