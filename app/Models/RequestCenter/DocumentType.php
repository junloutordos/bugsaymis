<?php

namespace App\Models\RequestCenter;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Model;

class DocumentType extends Model
{
    protected $table = 'rc_document_types';

    protected $guarded = ['id'];

    protected $casts = [
        'audiences' => 'array', 'requirements' => 'array', 'defaults' => 'array', 'is_active' => 'boolean',
        'fee' => 'decimal:2', 'processing_days' => 'integer',
    ];

    public const CLASS_LIMITS = ['simple' => 3, 'complex' => 7, 'highly_technical' => 20];

    public function steps(): HasMany
    {
        return $this->hasMany(WorkflowStep::class)->orderBy('position');
    }
}
