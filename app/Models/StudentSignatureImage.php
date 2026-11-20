<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentSignatureImage extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'student_signature_images';

    protected $fillable = ['student_id', 's3_key', 'source', 'sha256', 'superseded_at'];

    protected $casts = ['superseded_at' => 'datetime'];
}
