<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Criteria extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'score',
        'evaluation_id',
        'catalog_criterion_id',
        'criterion_snapshot',
        'notice'
    ];

    protected function casts(): array
    {
        return [
            'score' => 'decimal:2',
            'criterion_snapshot' => 'array',
        ];
    }

    public function evaluation()
    {
        return $this->belongsTo(Evaluation::class);
    }
}
