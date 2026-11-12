<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One email of a dispatched document to an office mailbox (offices have no login, so no routing step). */
class DocumentOfficeDispatch extends Model
{
    protected $fillable = ['document_id', 'office_id', 'office_name', 'email', 'sent_by', 'sent_at', 'email_status', 'emailed_at', 'email_error'];

    protected $casts = ['sent_at' => 'datetime', 'emailed_at' => 'datetime'];

    public function document()
    {
        return $this->belongsTo(Document::class);
    }

    public function office()
    {
        return $this->belongsTo(Office::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
