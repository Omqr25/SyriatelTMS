<?php

namespace App\Services\Organization;

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\ApplicationReassignment;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\ErrorException;
use App\Jobs\SendAccountCreatedEmailJob;
use App\Services\Audit\SecurityAudit;
use App\Services\Auth\PasswordLink;
use App\Services\Auth\AccountLifecycle;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TrainerService
{
    /**
     * Create a new class instance.
     */
    public function __construct()
    {
        //
    }
    public function create(array $data): Trainer
    {

        return DB::transaction(function () use ($data) {

            PasswordLink::ensureDeliveryConfigured();
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone_number' => $data['phone_number'],
                'must_change_password' => true,
                'status' => UserStatus::ACTIVE,
            ]);

            $role = Role::where('role', UserRole::TRAINER->value)->firstOrFail();

            $user->roles()->attach($role->id);

            $trainer = Trainer::create([
                'user_id' => $user->id,
                'department_id' => $data['department_id'],
            ]);

            $this->audit($trainer, 'supervisor_created');
            SendAccountCreatedEmailJob::dispatch($user)->afterCommit();
            return $trainer->load(['user', 'department']);


        });
    }

    public function findAll(Request $request)
    {
        return Trainer::current()->with(['user', 'department', 'user.roles'])->get();
    }

    public function trainees(int $trainerId): array
    {
        $trainer = Trainer::current()->findOrFail($trainerId);
        $page = $trainer->trainees()
            ->with(['user:id,name', 'application:id,training_program_id', 'application.trainingProgram:id,name'])
            ->orderByDesc('id')
            ->paginate(10);

        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'trainees' => $page->getCollection()->map(fn ($trainee) => [
                'id' => $trainee->id,
                'name' => $trainee->user?->name,
                'program' => $trainee->application?->trainingProgram?->name,
                'status' => $trainee->status,
            ]),
        ];
    }

    public function find(int $id)
    {
        $trainer = Trainer::where('current_profile', true)->find($id);

        if (!$trainer) {
            throw new ErrorException(__('trainer.not_found'), 404);
        }
        return $trainer;
    }

    public function update(int $trainer_id, array $data): Trainer
    {
        return DB::transaction(function () use ($trainer_id, $data) {
            $trainer = Trainer::current()->lockForUpdate()->findOrFail($trainer_id);
            $user = $this->lockSupervisor($trainer);
            $previous = $trainer->department_id;
            $department = (int) ($data['department_id'] ?? $previous);
            $transfer = $department !== (int) $previous;
            $user->fill(array_intersect_key($data, array_flip(['name', 'email', 'phone_number'])));
            $edited = $user->isDirty();
            if ($transfer || $edited) {
                $this->rememberIdentity($trainer, $user);
            }

            if ($transfer || $user->isDirty('email')) {
                AccountLifecycle::revoke($user);
                if ($user->isDirty('email') || $user->password === null) {
                    PasswordLink::ensureDeliveryConfigured();
                    AccountLifecycle::rememberPassword($user);
                    $user->password = null;
                    $user->email_verified_at = null;
                    $user->must_change_password = true;
                    SendAccountCreatedEmailJob::dispatch($user)->afterCommit();
                }
            }
            $user->saveOrFail();

            if ($transfer) {
                $this->releaseScreening($trainer);
                // Historical foreign keys must never grant access in the new department.
                if ($trainer->assigns()->exists() || $trainer->trainees()->exists()
                    || ApplicationReassignment::where('training_supervisor_id', $trainer->id)->exists()
                    || $trainer->programs()->exists() || $trainer->interviews()->exists()
                    || $trainer->evaluations()->exists() || $trainer->feedbacks()->exists()
                    || $trainer->absences()->exists() || $trainer->vacationRequests()->exists()
                    || $trainer->reevaluationRequests()->exists()) {
                    $trainer->current_profile = null;
                    $trainer->saveOrFail();
                    $trainer = Trainer::create(['user_id' => $user->id, 'department_id' => $department]);
                } else {
                    $trainer->update(['department_id' => $department]);
                }
                $this->audit($trainer, 'supervisor_transferred', $previous);
            }
            if ($edited) {
                $this->audit($trainer, 'supervisor_updated');
            }
            return $trainer->load(['user', 'department']);
        }, 3);
    }

    public function delete(Trainer $trainer): void
    {
        DB::transaction(function () use ($trainer) {
            $trainer = Trainer::where('current_profile', true)->lockForUpdate()->findOrFail($trainer->id);
            $user = $this->lockSupervisor($trainer);
            $this->rememberIdentity($trainer, $user);
            AccountLifecycle::revoke($user);
            $this->releaseScreening($trainer);
            $user->roles()->detach();
            $user->status = UserStatus::INACTIVE;
            $user->dormant_at = null;
            $user->password = null;
            $user->saveOrFail();
            $trainer->current_profile = null;
            $trainer->saveOrFail();
            $this->audit($trainer, 'supervisor_deleted');
        }, 3);
    }

    private function releaseScreening(Trainer $trainer): void
    {
        // Only outstanding screening goes back to HR. Preserve prior decisions and assignments.
        $pending = Application::assignedTo($trainer)
            ->whereHas('trainingProgram', fn ($query) => $query->operational())
            ->lockForUpdate()->get();
        foreach ($pending as $application) {
            $application->update(['status' => ApplicationStatus::PENDING]);
            app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, 'screening_released',
                'application', $application->id, $application->training_program_id, ['supervisor_id' => $trainer->id]);
        }
    }

    private function lockSupervisor(Trainer $trainer): User
    {
        $user = $trainer->user()->lockForUpdate()->firstOrFail();
        // HR's supervisor workflow must not change credentials for another role.
        abort_if($user->roles()->where('role', '!=', UserRole::TRAINER->value)->exists()
            || $user->training_program_admin || $user->id === auth('api')->id(), 403);
        return $user;
    }

    private function rememberIdentity(Trainer $trainer, User $user): void
    {
        DB::table('supervisor_identity_history')->insert([
            'trainer_id' => $trainer->id, 'user_id' => $user->id,
            'changed_by' => auth('api')->id(), 'department_id' => $trainer->department_id,
            'encrypted_identity' => encrypt(array_intersect_key($user->getOriginal(), array_flip(['name', 'email', 'phone_number']))),
            'changed_at' => now(),
        ]);
    }

    private function audit(Trainer $trainer, string $action, ?int $previous = null): void
    {
        app(SecurityAudit::class)->mutation(UserRole::TRAINING_TEAM, $action, 'account', $trainer->user_id, metadata: [
            'supervisor_id' => $trainer->id,
            'department_id' => (int) $trainer->department_id,
            'previous_department_id' => $previous,
        ]);
    }

    public function assignDepartment(
        trainer $trainer,
        int $departmentId
    ): trainer
    {

        return $this->update($trainer->id, ['department_id' => $departmentId]);
    }
}
