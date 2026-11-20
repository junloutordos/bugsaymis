<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DigitalSignature extends Model
{
    protected $fillable = [
        'signable_type',
        'signable_id',
        'signer_id',
        'signer_type',
        'document_hash',
        'signature',
        'signature_type',
        'verification_token',
        'document_title',
        'metadata',
        'signed_at',
    ];

    protected $casts = [
        'metadata'  => 'array',
        'signed_at' => 'datetime',
    ];

    /**
     * The EMPLOYEE signer. Only valid when signer_type is User: student ids and user ids overlap, so never
     * call this for a student-signed row — use signerModel().
     */
    public function signer()
    {
        return $this->belongsTo(User::class, 'signer_id');
    }

    public function isStudentSigned(): bool
    {
        return $this->signer_type === Student::class;
    }

    /** The real signer: a Student for student-signed rows, otherwise the User. */
    public function signerModel(): User|Student|null
    {
        return $this->isStudentSigned() ? Student::find($this->signer_id) : User::find($this->signer_id);
    }

    public function scopeSignedByStudents($query)
    {
        return $query->where('signer_type', Student::class);
    }

    public function scopeSignedByUsers($query)
    {
        return $query->where(fn ($q) => $q->whereNull('signer_type')->orWhere('signer_type', User::class));
    }

    public function signable()
    {
        return $this->morphTo();
    }
}
