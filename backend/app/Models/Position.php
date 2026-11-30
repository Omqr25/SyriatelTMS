<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Position extends Model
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

    protected $attributes = ['min_seats' => 0, 'embedding_status' => 'pending'];

    protected $hidden = ['embeddings', 'embedding_revision'];

    protected function casts(): array
    {
        return [
            'department_id' => 'integer',
            'training_program_id' => 'integer',
            'required_skills' => 'array',
            'preferred_skills' => 'array',
            'target_majors' => 'array',
            'constraints' => 'array',
            'min_seats' => 'integer',
            'max_seats' => 'integer',
            'embeddings' => 'array',
        ];
    }

    public function trainingProgram(): BelongsTo
    {
        return $this->belongsTo(TrainingProgram::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function resetEmbedding(): void
    {
        $this->embedding_revision = (string) Str::uuid();
        $this->embedding_status = 'pending';
        $this->embedding_error = null;
        $this->embedding_model_version = null;
        $this->embeddings = null;
    }

    public function embeddingPayload(): array
    {
        return [
            'position_id' => (string) $this->id,
            'title' => $this->title,
            'department' => $this->department?->name,
            'description' => $this->description ?? '',
            'responsibilities' => $this->responsibilities ?? '',
            'required_skills' => $this->required_skills ?? [],
            'preferred_skills' => $this->preferred_skills ?? [],
            'target_majors' => $this->target_majors ?? [],
            'academic_level' => $this->academic_level ?? '',
            'experience_level' => $this->experience_level ?? '',
        ];
    }

    public function allocationPayload(): array
    {
        $responsibilities = $this->responsibilities ?? '';

        return [
            'position_id' => (string) $this->id,
            'title' => $this->title,
            'required_skills' => $this->required_skills ?? [],
            'preferred_skills' => $this->preferred_skills ?? [],
            'responsibilities' => trim($responsibilities) === '' ? ($this->description ?? '') : $responsibilities,
            'min_seats' => $this->min_seats,
            'max_seats' => $this->max_seats,
            'constraints' => $this->matchingConstraints(),
            'vectors' => $this->embeddings,
        ];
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
}
