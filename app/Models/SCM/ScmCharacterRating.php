<?php
// ScmCharacterRating.php
namespace App\Models\SCM;

use Illuminate\Database\Eloquent\Model;

class ScmCharacterRating extends Model
{
    protected $table = 'scm_character_ratings';

    protected $fillable = ['packet_id', 'student_id', 'trait', 'indicator', 'rating'];

    protected $casts = ['student_id' => 'integer', 'indicator' => 'integer'];
}
