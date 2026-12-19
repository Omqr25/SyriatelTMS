<?php

namespace App\Http\Resources\Training;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AllApplicationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'=>$this->id,
            'full_name'=>$this->full_name,
            'email'=>$this->email,
            'status'=>$this->status,
            'gpa'=>$this->gpa,
            'english_test_score' => $this->english_test_score,
            'missing_questions_count' => $this->whenHas('missing_questions_count'),
            'source_program' => $this->whenLoaded('trainingProgram', fn () => $this->trainingProgram->name),
        ];
    }
}
