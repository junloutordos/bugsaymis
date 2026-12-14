<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    protected $table = 'rc_tickets';

    protected $guarded = ['id'];

    protected $casts = ['priority' => 'boolean', 'called_at' => 'datetime', 'done_at' => 'datetime'];

    protected $appends = ['code'];

    public function getCodeAttribute(): string
    {
        return sprintf('%s-%03d', $this->prefix, $this->seq);
    }

    public function window()
    {
        return $this->belongsTo(Window::class);
    }

    public function request()
    {
        return $this->belongsTo(RecordRequest::class, 'request_id');
    }
}
