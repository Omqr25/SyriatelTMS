<?php

namespace App\Services\Organization;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\ErrorException;
use App\Jobs\SendAccountCreatedEmailJob;
use App\Services\Audit\SecurityAudit;
use App\Services\Auth\PasswordLink;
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
        return Trainer::with(['user', 'department','user.roles'])->get();



    }

    public function find(int $id)
    {
        $trainer=Trainer::find($id);

        if (!$trainer) {
            throw new ErrorException(__('trainer.not_found'));
        }
        return $trainer;
    }

    public function update(int $trainer_id, array $data)
    {

        return DB::transaction(function () use ($trainer_id, $data) {
            $trainer = Trainer::lockForUpdate()->find($trainer_id);
            if (! $trainer) {
                throw new ErrorException(__('trainer.not_found'));
            }
            $previous = $trainer->department_id;

            if (isset($data['name']) || isset($data['email']) || isset($data['phone_number'])) {
                $trainer->user->update([
                    'name' => $data['name'] ?? $trainer->user->name,
                    'email' => $data['email'] ?? $trainer->user->email,
                    'phone_number' => $data['phone_number'] ?? $trainer->user->phone_number,
                ]);
            }

            if (isset($data['department_id'])) {
                $trainer->update([
                    'department_id' => $data['department_id'],
                ]);
            }

            if ($trainer->wasChanged('department_id')) {
                $this->audit($trainer, 'supervisor_transferred', $previous);
            }
            if ($trainer->user->wasChanged(['name', 'email', 'phone_number'])) {
                $this->audit($trainer, 'supervisor_updated');
            }

            return $trainer->load(['user', 'department']);
        });
    }

    public function delete(trainer $trainer): void
    {
        DB::transaction(function () use ($trainer) {

            $trainer = Trainer::lockForUpdate()->findOrFail($trainer->id);
            $user = $trainer->user;

            $trainer->delete();

            $user->delete();
            $this->audit($trainer, 'supervisor_deleted');
        });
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
