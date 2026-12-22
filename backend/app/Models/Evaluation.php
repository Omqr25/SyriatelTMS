<?php

namespace App\Models;

use App\Enums\EvaluationRequestStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Model;

class Evaluation extends Model
{
    use HasFactory;

    protected $fillable = [
        'score',
        'overall_rating',
        'potential_for_hiring',
        'evaluation_profile',
        'description',
        'trainee_id',
        'trainer_id',
    ];

    protected $hidden = ['potential_for_hiring'];

    protected function casts(): array
    {
        return [
            'score' => 'decimal:2',
            'overall_rating' => 'decimal:2',
            'potential_for_hiring' => 'boolean',
            'evaluation_profile' => 'array',
        ];
    }

    public function scopeEmployability(Builder $query, ?string $value): Builder
    {
        return match ($value) {
            'yes', 'no' => $query->where('potential_for_hiring', $value === 'yes'),
            'unspecified' => $query->whereNull('potential_for_hiring'),
            default => $query,
        };
    }

    public function trainee()
    {
        return $this->belongsTo(Trainee::class);
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class);
    }

    public function criteria()
    {
        return $this->hasMany(Criteria::class)->orderBy('id');
    }

    // The decision timestamp is independent of whether the overall score changed.
    public function latestAcceptedReevaluation(): HasOne
    {
        return $this->hasOne(ReevaluationRequest::class, 'evaluation_id')
            ->ofMany(['updated_at' => 'max', 'id' => 'max'], function ($query) {
                $query->where('status', EvaluationRequestStatus::ACCEPTED->value);
            });
    }

    public function reevaluationRequests()
    {
        return $this->hasMany(ReevaluationRequest::class, 'evaluation_id');
    }
}
