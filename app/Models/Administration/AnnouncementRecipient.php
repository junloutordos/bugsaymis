<?php

namespace App\Models\Administration;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnnouncementRecipient extends Model
{
    protected $table = 'announcement_recipients';

    protected $fillable = [
        'announcement_id', 'recipient_type', 'user_id', 'student_id', 'parent_contact_id',
        'name', 'email', 'email_status', 'emailed_at', 'email_error',
    ];

    protected $casts = [
        'emailed_at' => 'datetime',
    ];

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }
}
