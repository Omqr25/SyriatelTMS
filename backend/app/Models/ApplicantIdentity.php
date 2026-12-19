<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ApplicantIdentity extends Model
{
    public const PROFILE = [
        'national_id_number', 'full_name', 'email', 'phone_number', 'birth_date', 'city', 'home_address',
        'university', 'field_of_study', 'academic_major', 'year_of_study', 'gpa', 'technical_skills',
        'academic_qualification', 'cv', 'national_id', 'personal_photo',
    ];

    protected $fillable = self::PROFILE;

    protected $visible = ['id'];

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function snapshot(): array
    {
        return $this->only($this->fillable);
    }
}
