<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StudentSignatureCredential extends Model
{
    protected $table = 'student_signature_credentials';

    protected $fillable = ['student_id', 'pin_hash', 'signature_image_id', 'locked_at', 'credentials_changed_at'];

    protected $hidden = ['pin_hash'];

    protected $casts = ['locked_at' => 'datetime', 'credentials_changed_at' => 'datetime'];
}
