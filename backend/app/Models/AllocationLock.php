<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AllocationLock extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['review_check' => 'array'];

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }
}
