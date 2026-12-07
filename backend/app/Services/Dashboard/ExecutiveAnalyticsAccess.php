<?php

namespace App\Services\Dashboard;

use App\Enums\UserStatus;
use App\Models\TrainingProgram;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class ExecutiveAnalyticsAccess
{
    public function grants(User $user): array|string|null
    {
        $grants = config('executive-analytics.grants');
        $scope = is_array($grants) ? ($grants[$user->id] ?? null) : null;
        if ($user->status !== UserStatus::ACTIVE) {
            return null;
        }
        if ($scope === 'all') {
            return $scope;
        }
        if (! is_array($scope) || ! array_is_list($scope) || ! $scope) {
            return null;
        }
        foreach ($scope as $id) {
            if (! is_int($id) || $id < 1) {
                return null;
            }
        }

        return $scope;
    }

    public function programs(User $user): Builder
    {
        $scope = $this->grants($user);
        abort_if($scope === null, 403);

        return TrainingProgram::whereNull('drafted_at')->when(is_array($scope), fn ($query) => $query->whereKey($scope));
    }
}
