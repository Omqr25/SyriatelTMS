<?php

namespace Tests\Feature;

use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Surveys\SurveyBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SurveyStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_answer_cannot_reference_a_question_from_another_survey(): void
    {
        [$survey, $otherSurvey] = $this->surveys();
        $response = $survey->responses()->create();

        $this->expectException(QueryException::class);
        $response->answers()->create([
            'survey_id' => $survey->id,
            'survey_question_id' => $otherSurvey->questions()->firstOrFail()->id,
        ]);
    }

    public function test_an_answer_cannot_select_an_option_from_another_question(): void
    {
        [$survey] = $this->surveys();
        [$first, $second] = $survey->questions()->with('options')->get();
        $response = $survey->responses()->create();
        $answer = $response->answers()->create([
            'survey_id' => $survey->id,
            'survey_question_id' => $first->id,
        ]);

        $this->expectException(QueryException::class);
        $answer->options()->attach($second->options->first()->id, ['survey_question_id' => $first->id]);
    }

    private function surveys(): array
    {
        $program = TrainingProgram::factory()->create(['application_start_date' => today()->subDays(20), 'application_end_date' => today()->subDays(5), 'start_date' => today()->subDay(), 'end_date' => today()->addMonth()]);
        $author = User::factory()->create();
        $builder = app(SurveyBuilder::class);
        $data = [
            'training_program_id' => $program->id,
            'title' => 'Workshop survey',
            'questions' => [
                [
                    'prompt' => 'Which sessions did you attend?',
                    'type' => 'multiple_choice',
                    'required' => true,
                    'options' => [['label' => 'Getting started']],
                ],
                [
                    'prompt' => 'What would you like to revisit?',
                    'type' => 'multiple_choice',
                    'required' => false,
                    'options' => [['label' => 'Collaboration']],
                ],
            ],
        ];

        return [$builder->create($author->id, $data), $builder->create($author->id, $data)];
    }
}
