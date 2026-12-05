<?php

namespace App\Models;

use App\Enums\SurveyResponseStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SurveyResponse extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['status' => 'draft', 'revision' => 1];

    protected function casts(): array
    {
        return [
            'status' => SurveyResponseStatus::class,
            'revision' => 'integer',
            'last_saved_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
        ];
    }

    public function trainee(): BelongsTo
    {
        return $this->belongsTo(Trainee::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(SurveyAnswer::class);
    }
}
