<?php

namespace App\Http\Controllers\Training;

use App\Enums\UserRole;
use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Training\MatchingPositionRequest;
use App\Models\PositionDefinition;
use App\Services\Audit\SecurityAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PositionDefinitionController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['department_id' => ['sometimes', 'integer', 'exists:departments,id']]);

        return $this->success(PositionDefinition::query()
            ->when(isset($filters['department_id']),
                fn ($q) => $q->where('department_id', $filters['department_id']),
                fn ($q) => $q->whereNull('archived_at'))
            ->orderBy('title')->orderBy('id')->get());
    }

    public function save(MatchingPositionRequest $request, ?int $definition = null): JsonResponse
    {
        $data = $request->validated();
        $row = DB::transaction(function () use ($definition, $data) {
            $row = $definition
                ? PositionDefinition::forWrite($definition, $data['expected_revision'])
                : new PositionDefinition;
            $department = $row->department_id;
            $row->applyFields($data);
            abort_if($definition && $row->department_id !== $department, 409, __('matching_positions.department_fixed'));
            if ($definition) {
                $row->revision++;
            } else {
                $row->created_by = auth('api')->id();
            }
            $row->updated_by = auth('api')->id();
            $row->save();
            app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, $definition ? 'update' : 'create', 'position_definition', $row->id,
                metadata: ['revision' => $row->revision]);

            return $row;
        });

        return $this->success($row, __('matching_positions.saved'), $definition ? 200 : 201);
    }

    public function archive(Request $request, int $definition): JsonResponse
    {
        $data = $request->validate(['expected_revision' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($definition, $data) {
            $row = PositionDefinition::forWrite($definition, $data['expected_revision']);
            $row->archived_at = now();
            $row->revision++;
            $row->updated_by = auth('api')->id();
            $row->save();
            app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, 'update', 'position_definition', $row->id,
                metadata: ['revision' => $row->revision]);
        });

        return $this->success(message: __('matching_positions.saved'));
    }
}
