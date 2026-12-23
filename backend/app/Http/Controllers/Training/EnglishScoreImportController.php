<?php

namespace App\Http\Controllers\Training;

use App\Services\TableSort;
use App\Services\Audit\AccessDenial;
use App\Services\Audit\SecurityAudit;
use App\Services\Training\ProgramWorkspace;
use App\Services\Training\CurrentProgramRecords;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Training\PreviewEnglishScoreImportRequest;
use App\Http\Resources\Training\EnglishScoreImportResource;
use App\Http\Resources\Training\EnglishScoreImportRowResource;
use App\Models\EnglishScoreImport;
use App\Services\Training\EnglishScoreImportService;
use App\Services\Training\EnglishScoreWorkbook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EnglishScoreImportController extends Controller
{
    use ApiResponse;

    public function __construct(private EnglishScoreImportService $imports) {}

    public function index(Request $request, bool $current = false, ?int $historicalProgramId = null): JsonResponse
    {
        $history = EnglishScoreImport::whereNotNull('confirmed_at')
            ->when($current, fn ($query) => $query->whereIn('training_program_id', CurrentProgramRecords::programs()->select('id')))
            ->when($historicalProgramId, fn ($query, $id) => $query->where('training_program_id', $id))
            ->when($current || $historicalProgramId !== null ? null : ProgramWorkspace::selected(), fn ($query, $program) => $query->where('training_program_id', $program->id));
        $history = TableSort::apply($request, $history, [
            'program_name' => 'program_name', 'file_name' => 'file_name', 'uploader_name' => 'uploader_name',
            'confirmed_at' => 'confirmed_at', 'applied' => 'applied',
        ], 'confirmed_at')->paginate(10);

        return $this->successWithPagination(EnglishScoreImportResource::collection($history));
    }

    public function template(EnglishScoreWorkbook $workbook): StreamedResponse
    {
        return response()->streamDownload(
            fn () => $workbook->writeTemplate('php://output'),
            'english-score-template.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    public function preview(PreviewEnglishScoreImportRequest $request): JsonResponse
    {
        $batch = $this->imports->preview($request->user(), (int) $request->validated('training_program_id'), $request->file('file'));

        return $this->success(EnglishScoreImportResource::make($batch), code: 201);
    }

    public function confirm(Request $request, int $id): JsonResponse
    {
        $request->validate(['replace_existing' => 'required|boolean']);
        $batch = $this->imports->confirm($request->user(), $id, $request->boolean('replace_existing'));

        return $this->success(EnglishScoreImportResource::make($batch));
    }

    public function rows(Request $request, int $id, ?int $historicalProgramId = null): JsonResponse
    {
        $batch = $this->visibleBatch($request, $id, $historicalProgramId);
        $rows = $batch->rows()
            ->when($request->boolean('exceptions'), fn ($query) => $query->whereIn('status', EnglishScoreImportService::EXCEPTIONS));
        $rows = TableSort::apply($request, $rows->getQuery(), [
            'row_number' => 'row_number', 'email' => 'email', 'previous_score' => 'previous_score',
            'score' => 'score', 'status' => 'row_status',
        ], 'row_number')->paginate(25);

        app(SecurityAudit::class)->access('view', 'english_score_import', $batch->id, $batch->training_program_id);

        return $this->successWithPagination(EnglishScoreImportRowResource::collection($rows));
    }

    public function downloadExceptions(Request $request, int $id, EnglishScoreWorkbook $workbook, ?int $historicalProgramId = null): StreamedResponse
    {
        $batch = $this->visibleBatch($request, $id, $historicalProgramId);
        $rows = $batch->rows()->whereIn('status', EnglishScoreImportService::EXCEPTIONS)->orderBy('row_number');
        $locale = app()->getLocale();
        app(SecurityAudit::class)->access('download', 'english_score_import', $batch->id, $batch->training_program_id);

        return response()->streamDownload(
            fn () => $workbook->writeExceptions($rows->cursor(), 'php://output', $locale),
            'english-score-exceptions-'.$batch->id.'.xlsx',
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store',
            ],
        );
    }

    private function visibleBatch(Request $request, int $id, ?int $historicalProgramId): EnglishScoreImport
    {
        if ($historicalProgramId !== null) {
            return AccessDenial::scopedLookup('english_score_import', fn () => EnglishScoreImport::where('training_program_id', $historicalProgramId)
                ->whereNotNull('confirmed_at')->findOrFail($id));
        }

        return AccessDenial::scopedLookup('english_score_import', fn () => EnglishScoreImport::where(fn ($query) => $query->whereNotNull('confirmed_at')
            ->orWhere(fn ($draft) => $draft->where('created_by', $request->user()->id)->where('expires_at', '>', now())))
            ->findOrFail($id));
    }
}
