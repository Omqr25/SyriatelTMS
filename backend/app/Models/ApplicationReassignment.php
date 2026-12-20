<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApplicationReassignment extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    public function recognizedInterview(): BelongsTo
    {
        return $this->belongsTo(Interview::class, 'recognized_interview_id');
    }

    public function trainingSupervisor(): BelongsTo
    {
        return $this->belongsTo(Trainer::class, 'training_supervisor_id');
    }
}
