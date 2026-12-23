<?php

namespace App\Models;

class PositionDefinition extends PositionProfile
{
    protected $attributes = ['min_seats' => 0, 'revision' => 1];

    protected function casts(): array
    {
        return [...parent::casts(), 'archived_at' => 'datetime'];
    }

    public static function forWrite(int $id, int $revision): self
    {
        $definition = self::lockForUpdate()->findOrFail($id);
        abort_if($definition->archived_at, 409, __('matching_positions.retired'));
        $definition->checkRevision($revision);

        return $definition;
    }
}
