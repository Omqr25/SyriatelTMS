<?php

namespace Tests\Feature;

use App\Enums\FormQuestionType;
use App\Enums\SurveyParticipationStatus;
use App\Enums\SurveyStatus;
use App\Models\Application;
use App\Models\Department;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyQuestion;
use App\Models\Trainee;
use App\Models\Trainer;
use App\Models\TrainingProgram;
use App\Models\User;
use App\Services\Surveys\SurveyAnalytics;
use App\Services\Surveys\SurveyResponseService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class SurveyResponsesTest extends TestCase
{
    use RefreshDatabase;

    public function test_response_validation_preserves_the_draft_after_a_failed_final_submission(): void
    {
        $survey = $this->survey();
        $text = $this->question($survey, FormQuestionType::Text, ['max_length' => 5]);
        $number = $this->question($survey, FormQuestionType::Number, ['min_value' => '-1.0000', 'max_value' => '1.0000']);
        $choice = $this->question($survey, FormQuestionType::SingleChoice);
        $option = $choice->options()->create(['label' => 'Yes', 'display_order' => 1]);
        $otherOption = $this->question($survey, FormQuestionType::MultipleChoice)
            ->options()->create(['label' => 'Other', 'display_order' => 1]);
        $trainee = $this->enroll($survey);
        $responses = app(SurveyResponseService::class);

        $draft = $responses->store($survey->id, $trainee->user, ['answers' => [
            ['question_id' => $number->id, 'numeric_value' => '-0.0001'],
        ], 'expected_revision' => 0], final: false);
        $this->assertSame('draft', $draft['participation_status']);
        $this->assertSame('-0.0001', $draft['response']['answers'][0]['numeric_value']);
        $this->assertSame([$survey->id], array_column($responses->list($trainee->user), 'id'));

        try {
            $responses->store($survey->id, $trainee->user, ['expected_revision' => 1, 'answers' => [
                ['question_id' => $text->id, 'text_value' => ' over limit '],
                ['question_id' => $number->id, 'numeric_value' => '0.00001'],
                ['question_id' => $choice->id, 'option_ids' => [$otherOption->id]],
                ['question_id' => $choice->id, 'option_ids' => [$option->id]],
            ]], final: true);
            $this->fail('Expected response validation to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('answers.0.text_value', $e->errors());
            $this->assertArrayHasKey('answers.1.numeric_value', $e->errors());
            $this->assertArrayHasKey('answers.2.option_ids', $e->errors());
            $this->assertArrayHasKey('answers.3.question_id', $e->errors());
            $this->assertArrayHasKey('questions.'.$text->id, $e->errors());
        }

        $this->assertSame($draft['response'], $responses->show($survey->id, $trainee->user)['response']);
        $this->assertSame(1, $survey->responses()->sole()->revision);
    }

    public function test_analytics_excludes_drafts_and_anonymous_downloads_remove_identity_and_formula_cells(): void
    {
        $survey = $this->survey(['is_anonymous' => true]);
        $text = $this->question($survey, FormQuestionType::Text, ['prompt' => '=Heading']);
        $number = $this->question($survey, FormQuestionType::Number);
        $choice = $this->question($survey, FormQuestionType::MultipleChoice);
        $first = $choice->options()->create(['label' => 'First', 'display_order' => 1]);
        $second = $choice->options()->create(['label' => 'Second', 'display_order' => 2]);
        $submitted = $this->enroll($survey);
        $draft = $this->enroll($survey);
        $excluded = $this->enroll($survey);
        $survey->recipients()->where('trainee_id', $excluded->id)->update([
            'participation_status' => SurveyParticipationStatus::EXCLUDED,
            'excluded_at' => now(),
        ]);

        $responses = app(SurveyResponseService::class);
        $responses->store($survey->id, $submitted->user, ['answers' => [
            ['question_id' => $text->id, 'text_value' => ' =2+2 '],
            ['question_id' => $number->id, 'numeric_value' => '-2.75'],
            ['question_id' => $choice->id, 'option_ids' => [$first->id, $second->id]],
        ]], final: true);
        $responses->store($survey->id, $draft->user, ['answers' => [
            ['question_id' => $text->id, 'text_value' => 'unsubmitted note'],
            ['question_id' => $number->id, 'numeric_value' => '1000'],
            ['question_id' => $choice->id, 'option_ids' => [$first->id]],
        ]], final: false);

        $analytics = app(SurveyAnalytics::class);
        $summary = $analytics->summary($survey);
        $this->assertSame(3, $summary['total']);
        $this->assertSame(2, $summary['eligible']);
        $this->assertSame(50.0, $summary['response_rate']);
        $this->assertSame(1, $summary['questions'][0]['answered']);
        $this->assertSame(-2.75, $summary['questions'][1]['average']);
        $this->assertSame([1, 1], array_column($summary['questions'][2]['options'], 'count'));
        $this->assertSame($summary['submitted'], SurveyAnalytics::counts(SurveyAnalytics::withCounts(Survey::query())->findOrFail($survey->id))['submitted']);

        $anonymous = $survey->responses()->whereNotNull('anonymous_key')->sole();
        foreach (['trainee_id', 'created_at', 'updated_at', 'last_saved_at', 'submitted_at'] as $field) {
            $this->assertNull($anonymous->$field);
        }
        $selected = $anonymous->answers()->where('survey_question_id', $choice->id)->sole();
        $this->assertNull($selected->created_at);
        $this->assertNull($selected->options()->firstOrFail()->pivot->created_at);

        $records = $analytics->responses($survey);
        $this->assertSame(1, $records->total());
        $response = $records->items()[0];
        foreach (['id', 'trainee_id', 'trainee_name', 'trainee_email', 'submitted_at'] as $field) {
            $this->assertNull($response[$field]);
        }

        $csv = $this->streamed($analytics->export($survey, 'csv'));
        $this->assertStringContainsString("'=Heading", $csv);
        $this->assertStringContainsString("'=2+2", $csv);
        $this->assertStringNotContainsString($submitted->user->email, $csv);
        $this->assertStringNotContainsString('unsubmitted note', $csv);

        $path = tempnam(sys_get_temp_dir(), 'survey-export');
        try {
            file_put_contents($path, $this->streamed($analytics->export($survey)));
            $book = (new Xlsx)->load($path);
            $this->assertSame(['Responses', 'Analytics'], $book->getSheetNames());
            $this->assertSame('=2+2', $book->getSheet(0)->getCell('A2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $book->getSheet(0)->getCell('A2')->getDataType());
            $this->assertSame(-2.75, $book->getSheet(0)->getCell('B2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_department_filter_applies_to_response_list_and_both_exports(): void
    {
        $survey = $this->survey();
        $text = $this->question($survey, FormQuestionType::Text);
        $first = $this->enroll($survey);
        $second = $this->enroll($survey);
        foreach ([$first, $second] as $trainee) {
            $survey->recipients()->where('trainee_id', $trainee->id)->update([
                'department_snapshot_id' => $trainee->department_id,
                'department_snapshot_name' => $trainee->department->name,
            ]);
            app(SurveyResponseService::class)->store($survey->id, $trainee->user, ['answers' => [
                ['question_id' => $text->id, 'text_value' => 'Feedback'],
            ]], final: true);
        }

        $analytics = app(SurveyAnalytics::class);
        $department = $first->department_id;
        $this->assertSame([$first->id], array_column($analytics->responses($survey, department: $department)->items(), 'trainee_id'));
        $csv = $this->streamed($analytics->export($survey, 'csv', $department));
        $this->assertStringContainsString($first->user->email, $csv);
        $this->assertStringNotContainsString($second->user->email, $csv);

        $path = tempnam(sys_get_temp_dir(), 'department-export');
        try {
            file_put_contents($path, $this->streamed($analytics->export($survey, department: $department)));
            $book = (new Xlsx)->load($path);
            $this->assertSame($first->user->email, $book->getSheet(0)->getCell('B2')->getValue());
            $this->assertSame(2, $book->getSheet(0)->getHighestDataRow());
            $this->assertSame(1, $book->getSheet(1)->getCell('B1')->getValue());
        } finally {
            unlink($path);
        }
    }

    public function test_database_rejects_answers_to_questions_from_another_survey(): void
    {
        $survey = $this->survey();
        $foreignQuestion = $this->question($this->survey(), FormQuestionType::Text);
        $trainee = $this->enroll($survey);
        $response = $survey->responses()->create(['trainee_id' => $trainee->id]);

        $this->expectException(QueryException::class);
        $response->answers()->create([
            'survey_id' => $survey->id,
            'survey_question_id' => $foreignQuestion->id,
            'text_value' => 'Invalid',
        ]);
    }

    public function test_database_rejects_options_owned_by_another_question(): void
    {
        $survey = $this->survey();
        $question = $this->question($survey, FormQuestionType::SingleChoice);
        $option = $this->question($survey, FormQuestionType::SingleChoice)
            ->options()->create(['label' => 'Other question', 'display_order' => 1]);
        $trainee = $this->enroll($survey);
        $response = $survey->responses()->create(['trainee_id' => $trainee->id]);
        $answer = SurveyAnswer::create([
            'survey_response_id' => $response->id,
            'survey_id' => $survey->id,
            'survey_question_id' => $question->id,
        ]);

        $this->expectException(QueryException::class);
        $answer->options()->attach($option->id, ['survey_question_id' => $question->id]);
    }

    private function survey(array $attributes = []): Survey
    {
        $program = TrainingProgram::factory()->create([
            'application_start_date' => today()->subDays(12),
            'application_end_date' => today()->subDays(10),
            'start_date' => today()->subWeek(),
            'end_date' => today()->addWeek(),
        ]);

        return Survey::create($attributes + [
            'training_program_id' => $program->id,
            'created_by' => User::factory()->create()->id,
            'title' => 'Cohort feedback',
            'status' => SurveyStatus::OPEN,
            'opens_at' => now()->subHour(),
            'closes_at' => now()->addHour(),
        ]);
    }

    private function question(Survey $survey, FormQuestionType $type, array $attributes = []): SurveyQuestion
    {
        return $survey->questions()->create($attributes + [
            'prompt' => 'A survey question',
            'type' => $type,
            'required' => true,
            'display_order' => $survey->questions()->count() + 1,
        ]);
    }

    private function enroll(Survey $survey): Trainee
    {
        $department = Department::factory()->create();
        $trainer = Trainer::factory()->forDepartment($department)->forUser(User::factory()->create())->create();
        $trainee = Trainee::factory()->create([
            'application_id' => Application::factory()->accepted()->forProgram($survey->trainingProgram)->create()->id,
            'department_id' => $department->id,
            'trainer_id' => $trainer->id,
            'user_id' => User::factory()->create()->id,
        ]);
        $survey->recipients()->create([
            'trainee_id' => $trainee->id,
            'user_id' => $trainee->user_id,
            'enrolled_at' => now(),
        ]);

        return $trainee;
    }

    private function streamed(StreamedResponse $response): string
    {
        ob_start();
        try {
            $response->sendContent();

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
