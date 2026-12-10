<?php

namespace App\Models\Policy;

use Illuminate\Database\Eloquent\Model;

class PolicyDocument extends Model
{
    protected $fillable = ['key', 'title', 'draft_body', 'updated_by'];

    public function versions()
    {
        return $this->hasMany(PolicyVersion::class, 'document_key', 'key')->orderByDesc('version');
    }

    public function getRouteKeyName(): string
    {
        return 'key';
    }
}
