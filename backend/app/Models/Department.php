<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Department extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'location',
        'description',
    ];

    public function trainers()
    {
        return $this->hasMany(Trainer::class);
    }

    public function trainees()
    {
        return $this->hasMany(Trainee::class);
    }

    public function programs()
    {
        return $this->hasMany(Program::class);
    }

    public function positionDefinitions(): HasMany
    {
        return $this->hasMany(PositionDefinition::class);
    }

    public function positions(): HasMany
    {
        return $this->hasMany(Position::class);
    }
}
