<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

abstract class PositionProfile extends Model
{
    public const EMBEDDING_REQUIREMENTS = [
        'department_id', 'title', 'description', 'responsibilities', 'required_skills',
        'preferred_skills', 'target_majors', 'academic_level', 'experience_level', 'constraints',
    ];

    protected $fillable = [
        ...self::EMBEDDING_REQUIREMENTS,
        'min_seats',
        'max_seats',
    ];

    protected function casts(): array
    {
        return [
            'department_id' => 'integer',
            'revision' => 'integer',
            'required_skills' => 'array',
            'preferred_skills' => 'array',
            'target_majors' => 'array',
            'constraints' => 'array',
            'min_seats' => 'integer',
            'max_seats' => 'integer',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function matchingConstraints(): array
    {
        $constraints = $this->constraints ?? [];

        return [
            'allowed_cities' => $constraints['allowed_cities'] ?? [],
            'min_gpa' => isset($constraints['min_gpa']) ? (float) $constraints['min_gpa'] : null,
            'min_year_of_study' => isset($constraints['min_year_of_study']) ? (int) $constraints['min_year_of_study'] : null,
            'requires_full_time_commitment' => (bool) ($constraints['requires_full_time_commitment'] ?? false),
            'required_majors' => $constraints['required_majors'] ?? [],
            'must_have_keywords' => $constraints['must_have_keywords'] ?? [],
        ];
    }

    public function snapshot(): array
    {
        return [
            ...$this->only($this->fillable),
            'constraints' => $this->matchingConstraints(),
            'required_skills' => $this->required_skills ?? [],
            'preferred_skills' => $this->preferred_skills ?? [],
            'target_majors' => $this->target_majors ?? [],
        ];
    }

    public function applyFields(array $data): void
    {
        if (isset($data['constraints'])) {
            $data['constraints'] = array_replace($this->constraints ?? [], $data['constraints']);
        }
        $this->fill(array_intersect_key($data, array_flip($this->fillable)));
        $this->validateRequirements();
    }

    public function validateRequirements(): void
    {
        if (blank($this->description) && blank($this->responsibilities)
            && blank($this->academic_level) && blank($this->experience_level)
            && blank($this->required_skills) && blank($this->preferred_skills)
            && blank($this->target_majors)) {
            throw ValidationException::withMessages(['description' => __('matching_positions.details_required')]);
        }
        if ($this->min_seats > $this->max_seats) {
            throw ValidationException::withMessages(['min_seats' => __('matching_positions.seat_bounds')]);
        }
    }

    public function checkRevision(int $revision): void
    {
        abort_if($revision !== $this->revision, 409, __('matching_positions.stale'));
    }
}
