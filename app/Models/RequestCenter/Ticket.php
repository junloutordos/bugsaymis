<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    protected $table = 'rc_tickets';

    protected $guarded = ['id'];

    protected $casts = ['priority' => 'boolean', 'priority_requested' => 'boolean', 'notified_near' => 'boolean', 'called_at' => 'datetime', 'acknowledged_at' => 'datetime', 'done_at' => 'datetime', 'push_subscription' => 'array', 'day' => 'date'];

    protected $hidden = ['token', 'push_subscription'];

    protected $appends = ['code'];

    public function getCodeAttribute(): string
    {
        return sprintf('%s-%03d', $this->prefix, $this->seq);
    }

    public function line()
    {
        return $this->belongsTo(Line::class);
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
