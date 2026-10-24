<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** "Was this helpful?" answers from the in-page guide panel. */
class HelpFeedback extends Model
{
    protected $table = 'help_feedback';

    protected $fillable = ['article_slug', 'rating', 'comment', 'route_name', 'user_id', 'context'];
}
