<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentRoutingSlip extends Model
{
    protected $fillable = ['document_id', 'recorded_by', 'actions', 'instructions', 'due_date'];

    protected $casts = [
        'actions'  => 'array',
        'due_date' => 'date:Y-m-d',
    ];

    public function document()
    {
        return $this->belongsTo(Document::class);
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function attachments()
    {
        return $this->hasMany(DocumentAttachment::class, 'routing_slip_id');
    }
}
