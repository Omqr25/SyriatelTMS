<?php

namespace App\Models;

use App\Enums\EvaluationRequestStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Model;

class Evaluation extends Model
{
    use HasFactory;

    protected $fillable = [
        'score',
        'description',
        'trainee_id',
        'trainer_id',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'decimal:2',
        ];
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
        return $this->hasMany(Criteria::class);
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
