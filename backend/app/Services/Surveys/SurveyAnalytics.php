<?php

namespace App\Services\Surveys;

use App\Enums\FormQuestionType;
use App\Enums\SurveyParticipationStatus;
use App\Enums\SurveyResponseStatus;
use App\Models\Survey;
use App\Models\SurveyAnswer;
use App\Models\SurveyQuestion;
use App\Models\SurveyQuestionOption;
use App\Models\SurveyResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SurveyAnalytics
{
    public static function withCounts(Builder $query): Builder
    {
        return $query->withCount(self::countRelations());
    }

    public static function counts(Survey $survey): array
    {
        if (! array_key_exists('pending_count', $survey->getAttributes())) {
            $survey->loadCount(self::countRelations());
        }

        $counts = [];
        foreach (SurveyParticipationStatus::cases() as $status) {
            $counts[$status->value] = (int) $survey->getAttribute($status->value.'_count');
        }
        $counts['total'] = array_sum($counts);
        $counts['eligible'] = $counts['total'] - $counts['excluded'];
        $counts['response_rate'] = $counts['eligible'] > 0
            ? round(100 * $counts['submitted'] / $counts['eligible'], 1)
            : 0;

        return $counts;
    }

    public function summary(Survey $survey, ?int $department = null): array
    {
        abort_if($department !== null && $survey->is_anonymous, 422);
        $survey->loadMissing('questions.options');
        $submittedAnswers = DB::table('survey_answers as answers')
            ->join('survey_responses as responses', 'responses.id', '=', 'answers.survey_response_id')
            ->where('responses.survey_id', $survey->id)
            ->where('responses.status', SurveyResponseStatus::SUBMITTED->value);
        if ($department !== null) {
            $submittedAnswers->whereIn('responses.trainee_id', $survey->recipients()
                ->where('department_snapshot_id', $department)->select('trainee_id'));
        }
        $stats = (clone $submittedAnswers)
            ->groupBy('answers.survey_question_id')
            ->select('answers.survey_question_id')
            ->selectRaw('COUNT(*) AS answered, AVG(answers.numeric_value) AS average, MIN(answers.numeric_value) AS minimum, MAX(answers.numeric_value) AS maximum')
            ->get()
            ->keyBy('survey_question_id');
        $options = $submittedAnswers
            ->join('survey_answer_options as selected', 'selected.survey_answer_id', '=', 'answers.id')
            ->groupBy('selected.survey_question_option_id')
            ->select('selected.survey_question_option_id')
            ->selectRaw('COUNT(*) AS selected_count')
            ->pluck('selected_count', 'survey_question_option_id');

        $questions = $survey->questions->map(function (SurveyQuestion $question) use ($stats, $options) {
            $stat = $stats->get($question->id);
            $data = [
                'id' => $question->id,
                'prompt' => $question->prompt,
                'type' => $question->type->value,
                'answered' => (int) ($stat->answered ?? 0),
            ];
            if ($question->type->isChoice()) {
                $data['options'] = $question->options->map(fn (SurveyQuestionOption $option) => [
                    'id' => $option->id,
                    'label' => $option->label,
                    'count' => (int) $options->get($option->id, 0),
                ])->all();
            }
            if ($question->type === FormQuestionType::Number) {
                $data['average'] = isset($stat->average) ? round((float) $stat->average, 4) : null;
                $data['min'] = isset($stat->minimum) ? (float) $stat->minimum : null;
                $data['max'] = isset($stat->maximum) ? (float) $stat->maximum : null;
            }

            return $data;
        })->all();

        $counts = $department === null ? self::counts($survey) : $this->departmentCounts($survey, $department);

        return $counts + [
            'questions' => $questions,
            'departments' => $survey->is_anonymous ? [] : $survey->recipients()->whereNotNull('department_snapshot_id')
                ->distinct()->orderBy('department_snapshot_name')->get(['department_snapshot_id', 'department_snapshot_name']),
        ];
    }

    private function departmentCounts(Survey $survey, int $department): array
    {
        $counts = $survey->recipients()->where('department_snapshot_id', $department)
            ->selectRaw('participation_status, count(*) as total')->groupBy('participation_status')
            ->toBase()->get()->pluck('total', 'participation_status');
        $totals = [];
        foreach (SurveyParticipationStatus::cases() as $status) {
            $totals[$status->value] = (int) $counts->get($status->value, 0);
        }
        $totals['total'] = array_sum($totals);
        $totals['eligible'] = $totals['total'] - $totals['excluded'];
        $totals['response_rate'] = $totals['eligible'] ? round(100 * $totals['submitted'] / $totals['eligible'], 1) : 0;

        return $totals;
    }

    public function responses(Survey $survey, int $perPage = 25, ?int $department = null): LengthAwarePaginator
    {
        return $this->responseQuery($survey, $department)->paginate($perPage)->withQueryString()
            ->through(fn (SurveyResponse $response) => [
                'id' => $survey->is_anonymous ? null : $response->id,
                'trainee_id' => $survey->is_anonymous ? null : $response->trainee_id,
                'trainee_name' => $survey->is_anonymous ? null : $response->trainee?->user?->name,
                'trainee_email' => $survey->is_anonymous ? null : $response->trainee?->user?->email,
                'submitted_at' => $survey->is_anonymous ? null : $response->submitted_at?->toIso8601String(),
                'answers' => $response->answers->sortBy('question.display_order')->values()->map(fn (SurveyAnswer $answer) => [
                    'question_id' => $answer->survey_question_id,
                    'prompt' => $answer->question->prompt,
                    'text_value' => $answer->text_value,
                    'numeric_value' => $answer->numeric_value,
                    'option_ids' => $answer->options->modelKeys(),
                    'option_labels' => $answer->options->pluck('label')->all(),
                ])->all(),
            ]);
    }

    public function export(Survey $survey, string $format = 'xlsx', ?int $department = null): StreamedResponse
    {
        abort_unless(in_array($format, ['csv', 'xlsx'], true), 422);
        abort_if($department !== null && $survey->is_anonymous, 422);
        $xlsx = $format === 'xlsx';
        $survey->loadMissing('questions.options');

        return response()->streamDownload(function () use ($survey, $xlsx, $department) {
            DB::transaction(function () use ($survey, $xlsx, $department) {
                if ($xlsx) {
                    $this->writeWorkbook($survey, $department);

                    return;
                }

                $output = fopen('php://output', 'wb');
                try {
                    fwrite($output, "\xEF\xBB\xBF");
                    foreach ($this->exportRows($survey, $department) as $row) {
                        fputcsv($output, array_map(fn ($value) => $this->safeCsvValue($value), $row), escape: '');
                    }
                } finally {
                    fclose($output);
                }
            });
        }, "survey-{$survey->id}.$format", [
            'Content-Type' => $xlsx ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function countRelations(): array
    {
        $relations = [];
        foreach (SurveyParticipationStatus::cases() as $status) {
            $relations['recipients as '.$status->value.'_count'] = fn (Builder $query) => $query->where('participation_status', $status->value);
        }

        return $relations;
    }

    private function responseQuery(Survey $survey, ?int $department): Builder
    {
        abort_if($department !== null && $survey->is_anonymous, 422);
        $query = SurveyResponse::query()
            ->where('survey_id', $survey->id)
            ->where('status', SurveyResponseStatus::SUBMITTED->value)
            ->with(['answers.options', 'answers.question']);

        if ($survey->is_anonymous) {
            return $query->orderBy('anonymous_key')->orderBy('id');
        }

        if ($department !== null) {
            $query->whereIn('trainee_id', $survey->recipients()
                ->where('department_snapshot_id', $department)->select('trainee_id'));
        }

        return $query->with('trainee.user')->orderByDesc('submitted_at')->orderByDesc('id');
    }

    private function exportRows(Survey $survey, ?int $department): iterable
    {
        $headers = $survey->is_anonymous ? [] : [
            __('survey_responses.trainee_name'),
            __('survey_responses.trainee_email'),
            __('survey_responses.submitted_at'),
        ];
        yield array_merge($headers, $survey->questions->pluck('prompt')->all());

        foreach ($this->responseQuery($survey, $department)->lazy(100) as $response) {
            $row = $survey->is_anonymous ? [] : [
                $response->trainee?->user?->name,
                $response->trainee?->user?->email,
                $response->submitted_at?->toIso8601String(),
            ];
            $answers = $response->answers->keyBy('survey_question_id');
            foreach ($survey->questions as $question) {
                $answer = $answers->get($question->id);
                $row[] = match (true) {
                    $answer === null => null,
                    $question->type === FormQuestionType::Number => (float) $answer->numeric_value,
                    $question->type->isChoice() => $answer->options->pluck('label')->implode(', '),
                    default => $answer->text_value,
                };
            }

            yield $row;
        }
    }

    private function safeCsvValue(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/\A(?:[\t\r\n]|[\p{Z}\p{C}]*[=+\-@＝＋－＠])/u', $value)) {
            return "'".$value;
        }

        return $value;
    }

    private function writeWorkbook(Survey $survey, ?int $department): void
    {
        $book = new Spreadsheet;
        try {
            $responses = $book->getActiveSheet();
            $responses->setTitle(__('survey_responses.responses'));
            $responses->setRightToLeft(app()->isLocale('ar'));
            $responses->freezePane('A2');
            foreach ($this->exportRows($survey, $department) as $line => $row) {
                $this->writeRow($responses, $line + 1, $row);
            }

            $summary = $book->createSheet();
            $summary->setTitle(__('survey_responses.analytics'));
            $summary->setRightToLeft(app()->isLocale('ar'));
            $this->writeSummary($summary, $survey, $department);
            (new Xlsx($book))->save('php://output');
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function writeSummary(Worksheet $sheet, Survey $survey, ?int $department): void
    {
        $summary = $this->summary($survey, $department);
        $line = 1;
        foreach (['total', 'eligible', 'pending', 'draft', 'submitted', 'excluded', 'response_rate'] as $stat) {
            $this->writeRow($sheet, $line++, [__("survey_responses.$stat"), $summary[$stat]]);
        }

        $line++;
        $this->writeRow($sheet, $line++, array_map(fn ($field) => __("survey_responses.$field"), [
            'question', 'answered', 'average', 'min', 'max', 'option', 'selected',
        ]));
        foreach ($summary['questions'] as $question) {
            $this->writeRow($sheet, $line++, [
                $question['prompt'],
                $question['answered'],
                $question['average'] ?? null,
                $question['min'] ?? null,
                $question['max'] ?? null,
            ]);
            foreach ($question['options'] ?? [] as $option) {
                $this->writeRow($sheet, $line++, [null, null, null, null, null, $option['label'], $option['count']]);
            }
        }
    }

    private function writeRow(Worksheet $sheet, int $line, array $values): void
    {
        foreach ($values as $index => $value) {
            if ($value !== null) {
                $sheet->setCellValueExplicit([$index + 1, $line], $value, is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
            }
        }
    }
}
