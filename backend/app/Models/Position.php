<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Position extends PositionProfile
{
    protected $attributes = ['revision' => 1, 'enabled' => true, 'min_seats' => 0, 'embedding_status' => 'pending'];

    protected $hidden = ['embeddings', 'embedding_revision'];

    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'training_program_id' => 'integer',
            'enabled' => 'boolean',
            'embeddings' => 'array',
        ];
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(PositionDefinition::class, 'position_definition_id');
    }

    public function trainingProgram(): BelongsTo
    {
        return $this->belongsTo(TrainingProgram::class);
    }

    public function copyDefinition(PositionDefinition $definition): void
    {
        $this->fill($definition->snapshot());
        $this->position_definition_id = $definition->id;
        $this->definition_revision = $definition->revision;
        $this->inherited_min_seats = $definition->min_seats;
        $this->inherited_max_seats = $definition->max_seats;
    }

    public function requirementsChanged(): bool
    {
        $original = (new self)->setRawAttributes($this->getRawOriginal());
        $fields = array_flip(self::EMBEDDING_REQUIREMENTS);

        return array_intersect_key($this->snapshot(), $fields) !== array_intersect_key($original->snapshot(), $fields);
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
}
